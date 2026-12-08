<?php

namespace App\Payments;

use App\Currency\Currency;
use App\Currency\CurrencyConverter;
use App\Enums\PaymentStatus;
use App\Exceptions\BusinessRuleException;
use App\Models\Payment;
use App\Models\PaymentWebhookEvent;
use App\Models\User;
use App\Payments\Contracts\Payable;
use App\Payments\Exceptions\PaymentGatewayException;
use App\Tenancy\TenantContext;
use App\Tenancy\TenantScope;
use App\Tenancy\Themes;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Hosted checkout for payables (orders, visit fees) and the webhook state machine:
 *
 *   pending ──► succeeded ──► refunded
 *      │  └──► failed / expired / cancelled
 *      └─ captured but the payable cannot take it (already paid, cancelled,
 *         amount mismatch) ──► needs_refund
 *
 * The provider's word on captured money always wins: a "succeeded" event is applied even to a
 * payment the app had already voided, so no capture is ever silently ignored.
 */
class PaymentService
{
    public function __construct(
        private readonly PaymentManager $gateways,
        private readonly CurrencyConverter $converter,
        private readonly Themes $themes,
        private readonly TenantContext $tenants,
    ) {}

    /**
     * Start (or resume) a hosted checkout. $currency lets the customer pay in another
     * supported currency; the amount is converted at the current rate and frozen.
     * $returnPath is the frontend page the provider sends the payer back to (default: the
     * payable's own, e.g. the staff order list; customers paying their own order pass theirs).
     *
     * @param  Model&Payable  $payable
     */
    public function checkout(Model $payable, User $actor, ?string $currency = null, ?string $returnPath = null): Payment
    {
        $gateway = $this->gateways->forTenant($payable->tenant);

        if (! $gateway->isConfigured()) {
            throw new BusinessRuleException(__('messages.payments_unavailable'), 'payments_unavailable', 503);
        }

        $payment = DB::transaction(function () use ($payable, $actor, $currency, $gateway) {
            /** @var Model&Payable $locked */
            $locked = $payable->newQuery()->lockForUpdate()->findOrFail($payable->getKey());

            if (! $locked->canAcceptPayment()) {
                throw new BusinessRuleException(__('messages.payment_not_allowed'), 'payment_not_allowed', 409);
            }

            $source = Currency::of($locked->paymentCurrency());
            $charge = Currency::of($currency ?? $source->code);
            $conversion = $this->converter->convert($locked->paymentAmount(), $source, $charge);
            $amount = $gateway->chargeableAmount($conversion->amount, $charge);
            $base = $this->converter->convert($amount, $charge, Currency::base());

            $pending = $locked->payments()->where('status', PaymentStatus::Pending)->where('provider', $gateway->name())->latest('id')->get();

            foreach ($pending as $open) {
                // Same terms and enough time left: send the customer back to the same checkout
                if ($open->isOpen() && $open->currency === $charge->code && $open->amount_cents === $amount
                    && $open->expires_at?->gt(now()->addMinutes(5))) {
                    return $open;
                }

                // Another request is creating a checkout right now
                if ($open->checkout_url === null && $open->created_at->gt(now()->subMinute())) {
                    throw new BusinessRuleException(__('messages.payment_in_progress'), 'payment_in_progress', 409);
                }
            }

            return $locked->payments()->create([
                'uuid' => (string) Str::uuid(),
                'tenant_id' => $locked->getAttribute('tenant_id'),
                'provider' => $gateway->name(),
                'status' => PaymentStatus::Pending,
                'amount_cents' => $amount,
                'currency' => $charge->code,
                'base_amount_cents' => $base->amount,
                'base_currency' => $base->to->code,
                'exchange_rate' => (string) $conversion->rate,
                'initiated_by' => $actor->getKey(),
            ]);
        });

        if ($payment->checkout_url !== null) {
            return $payment;
        }

        // Only one checkout per payable can be completed: close the older ones first
        $this->voidOpenCheckouts($payable, except: $payment);

        $returnTo = $this->themes->frontendUrl($payable->tenant->type).($returnPath ?? $payable->paymentReturnPath());

        try {
            $session = $gateway->createCheckout(new CheckoutRequest(
                paymentId: $payment->uuid,
                amount: $payment->amount_cents,
                currency: Currency::of($payment->currency),
                description: $payable->paymentDescription(),
                customerEmail: $payable->paymentCustomerEmail(),
                successUrl: $returnTo.'?'.http_build_query(['payment' => $payment->uuid, 'checkout' => 'success']),
                cancelUrl: $returnTo.'?'.http_build_query(['payment' => $payment->uuid, 'checkout' => 'cancelled']),
                expiresAt: CarbonImmutable::now()->addMinutes((int) config("payments.providers.{$gateway->name()}.checkout_ttl_minutes", 30)),
                metadata: ['tenant_id' => (string) $payment->tenant_id, 'payable' => $payment->payable_type.':'.$payment->payable_id],
            ));
        } catch (PaymentGatewayException $e) {
            $payment->update(['status' => PaymentStatus::Failed, 'failure_code' => $e->providerCode ?? 'gateway_error', 'failure_message' => Str::limit($e->getMessage(), 250)]);
            Log::warning('Checkout creation failed.', ['payment' => $payment->uuid, 'provider' => $gateway->name(), 'error' => $e->getMessage()]);

            throw new BusinessRuleException(__('messages.payment_gateway_error'), 'payment_gateway_error', 502);
        }

        $payment->update([
            'provider_reference' => $session->reference,
            'checkout_url' => $session->url,
            'expires_at' => $session->expiresAt,
        ]);

        return $payment;
    }

    /**
     * The payable was cancelled: close its open checkouts and flag captured money for refund.
     *
     * @param  Model&Payable  $payable
     */
    public function payableCancelled(Model $payable): void
    {
        $this->voidOpenCheckouts($payable);

        $payable->payments()->where('status', PaymentStatus::Succeeded)->get()->each(function (Payment $payment) {
            $payment->update(['status' => PaymentStatus::NeedsRefund, 'failure_code' => 'payable_cancelled']);
            Log::warning('Paid item cancelled: refund the payment in the provider dashboard.', ['payment' => $payment->uuid, 'provider' => $payment->provider]);
        });
    }

    /**
     * @param  Model&Payable  $payable
     */
    public function voidOpenCheckouts(Model $payable, ?Payment $except = null): void
    {
        $open = $payable->payments()
            ->where('status', PaymentStatus::Pending)
            ->when($except, fn ($q) => $q->whereKeyNot($except->getKey()))
            ->get();

        foreach ($open as $payment) {
            if ($payment->provider_reference !== null) {
                try {
                    $this->gateways->gateway($payment->provider)->expireCheckout($payment->provider_reference);
                } catch (Throwable $e) {
                    // Already completed or expired at the provider: its webhook settles it either way
                    Log::info('Could not expire checkout.', ['payment' => $payment->uuid, 'error' => $e->getMessage()]);
                }
            }

            $payment->update(['status' => PaymentStatus::Cancelled]);
        }
    }

    /**
     * Apply a verified provider webhook. Idempotent: an event id is applied at most once,
     * in the same transaction as its effects, so a failed apply is retried by the provider.
     */
    public function handleWebhook(string $provider, Request $request): void
    {
        $event = $this->gateways->gateway($provider)->parseWebhook($request);

        if ($event === null) {
            return;
        }

        DB::transaction(function () use ($provider, $event) {
            $payment = $this->findForEvent($provider, $event);

            $recorded = PaymentWebhookEvent::query()->insertOrIgnore([
                'provider' => $provider,
                'event_id' => $event->id,
                'type' => $event->type,
                'payment_id' => $payment?->getKey(),
                'processed_at' => now(),
            ]);

            if ($recorded === 0) {
                return;
            }

            if ($payment === null) {
                Log::warning('Payment webhook for an unknown payment.', ['provider' => $provider, 'event' => $event->id, 'type' => $event->type]);

                return;
            }

            $this->tenants->runAs($payment->tenant, fn () => $this->apply($payment, $event));
        });
    }

    private function apply(Payment $payment, WebhookEvent $event): void
    {
        if ($event->providerPaymentId !== null && $payment->provider_payment_id === null) {
            $payment->provider_payment_id = $event->providerPaymentId;
        }

        match ($event->outcome) {
            WebhookOutcome::Succeeded => $this->settle($payment, $event),
            WebhookOutcome::Failed => $payment->status === PaymentStatus::Pending
                ? $payment->fill(['status' => PaymentStatus::Failed, 'failure_code' => $event->failureCode, 'failure_message' => $event->failureMessage])
                : null,
            WebhookOutcome::Expired => in_array($payment->status, [PaymentStatus::Pending, PaymentStatus::Cancelled], true)
                ? $payment->fill(['status' => PaymentStatus::Expired, 'checkout_url' => null])
                : null,
            WebhookOutcome::Refunded => in_array($payment->status, [PaymentStatus::Succeeded, PaymentStatus::NeedsRefund], true)
                ? $payment->fill(['status' => PaymentStatus::Refunded])
                : null,
        };

        $payment->save();
    }

    private function settle(Payment $payment, WebhookEvent $event): void
    {
        if (in_array($payment->status, [PaymentStatus::Succeeded, PaymentStatus::NeedsRefund, PaymentStatus::Refunded], true)) {
            return;
        }

        $payment->fill(['paid_at' => now(), 'checkout_url' => null]);

        if (($event->amount !== null && $event->amount !== $payment->amount_cents)
            || ($event->currency !== null && $event->currency !== $payment->currency)) {
            $payment->fill(['status' => PaymentStatus::NeedsRefund, 'failure_code' => 'amount_mismatch']);
            Log::critical('Captured amount differs from the checkout.', [
                'payment' => $payment->uuid, 'expected' => "{$payment->amount_cents} {$payment->currency}", 'captured' => "{$event->amount} {$event->currency}",
            ]);

            return;
        }

        $class = Relation::getMorphedModel($payment->payable_type) ?? $payment->payable_type;
        /** @var (Model&Payable)|null $payable */
        $payable = $class::query()->lockForUpdate()->find($payment->payable_id);

        $paidElsewhere = Payment::query()
            ->where('payable_type', $payment->payable_type)
            ->where('payable_id', $payment->payable_id)
            ->where('status', PaymentStatus::Succeeded)
            ->whereKeyNot($payment->getKey())
            ->exists();

        if ($payable === null || $paidElsewhere || ! $payable->markPaid($payment)) {
            $payment->fill(['status' => PaymentStatus::NeedsRefund, 'failure_code' => $paidElsewhere ? 'duplicate_payment' : 'payable_unavailable']);
            Log::warning('Payment captured for an item that cannot take it: refund it.', ['payment' => $payment->uuid, 'provider' => $payment->provider]);

            return;
        }

        $payment->fill(['status' => PaymentStatus::Succeeded, 'failure_code' => null, 'failure_message' => null]);
    }

    private function findForEvent(string $provider, WebhookEvent $event): ?Payment
    {
        // No tenant context in a webhook: look across workspaces, then act as the payment's
        $query = fn () => Payment::query()->withoutGlobalScope(TenantScope::class)->where('provider', $provider)->lockForUpdate();

        if ($event->paymentId !== null && Str::isUuid($event->paymentId)) {
            $payment = $query()->where('uuid', $event->paymentId)->first();
        }

        if (! isset($payment) && $event->reference !== null) {
            $payment = $query()->where('provider_reference', $event->reference)->first();
        }

        if (! isset($payment) && $event->providerPaymentId !== null) {
            $payment = $query()->where('provider_payment_id', $event->providerPaymentId)->first();
        }

        return $payment ?? null;
    }
}
