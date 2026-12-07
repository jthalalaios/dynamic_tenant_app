<?php

use App\Authorization\PermissionSynchronizer;
use App\Currency\Currency;
use App\Currency\ExchangeRateRepository;
use App\Currency\RatesSnapshot;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\TenantType;
use App\Models\Appointment;
use App\Models\Order;
use App\Models\Patient;
use App\Models\Payment;
use App\Models\PaymentWebhookEvent;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Role;
use App\Payments\PaymentManager;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

const WEBHOOK_SECRET = 'whsec_test';

beforeEach(function () {
    config([
        'payments.default' => 'stripe',
        'payments.enabled' => ['stripe'],
        'payments.providers.stripe.secret' => 'sk_test_123',
        'payments.providers.stripe.webhook_secret' => WEBHOOK_SECRET,
        'payments.providers.stripe.api_base' => 'https://stripe.test',
    ]);

    Http::fake([
        'stripe.test/v1/checkout/sessions' => fn () => Http::response([
            'id' => 'cs_'.Str::random(12),
            'url' => 'https://checkout.stripe.test/pay/'.Str::random(8),
            'expires_at' => now()->addMinutes(30)->getTimestamp(),
        ]),
        'stripe.test/v1/checkout/sessions/*/expire' => Http::response(['status' => 'expired']),
    ]);

    $this->shop = $this->createTenant(TenantType::Marketplace);
    $this->sales = $this->createUser($this->shop, 'sales');
    $this->manager = $this->createUser($this->shop, 'manager');
    $product = Product::factory()->for($this->shop)->create(['price_cents' => 2500, 'currency' => 'EUR', 'stock' => 10]);

    $this->orderId = $this->actingAsUser($this->sales)->postJson('/api/v1/marketplace/orders', [
        'customer_name' => 'Jane', 'customer_email' => 'jane@example.com',
        'items' => [['product_id' => $product->id, 'quantity' => 2]],
    ])->assertCreated()->json('data.id');
});

/**
 * Deliver a Stripe event signed like Stripe does.
 */
function stripeWebhook(array $object, string $type = 'checkout.session.completed', ?string $eventId = null, ?string $secret = null)
{
    $payload = json_encode(['id' => $eventId ?? 'evt_'.Str::random(10), 'type' => $type, 'data' => ['object' => $object]]);
    $timestamp = time();
    $signature = hash_hmac('sha256', "{$timestamp}.{$payload}", $secret ?? WEBHOOK_SECRET);

    return test()->call('POST', '/api/v1/payments/webhooks/stripe', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => "t={$timestamp},v1={$signature}",
    ], $payload);
}

function completedSession(Payment $payment, array $overrides = []): array
{
    return [
        'id' => $payment->provider_reference,
        'object' => 'checkout.session',
        'client_reference_id' => $payment->uuid,
        'payment_intent' => 'pi_'.Str::random(10),
        'payment_status' => 'paid',
        'amount_total' => $payment->amount_cents,
        'currency' => strtolower($payment->currency),
        ...$overrides,
    ];
}

describe('checkout', function () {
    it('creates a Stripe checkout session for a pending order', function () {
        $response = $this->actingAsUser($this->sales)->postJson("/api/v1/marketplace/orders/{$this->orderId}/payments")
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.provider', 'stripe')
            ->assertJsonPath('data.amount_cents', 5000)
            ->assertJsonPath('data.currency', 'EUR')
            ->assertJsonPath('data.base_amount_cents', 5000);

        expect($response->json('data.checkout_url'))->toStartWith('https://checkout.stripe.test/');

        $payment = Payment::query()->firstOrFail();

        Http::assertSent(fn (HttpRequest $request) => $request->url() === 'https://stripe.test/v1/checkout/sessions'
            && $request->hasHeader('Authorization', 'Bearer sk_test_123')
            && $request->hasHeader('Idempotency-Key', 'checkout-'.$payment->uuid)
            && $request['mode'] === 'payment'
            && $request['client_reference_id'] === $payment->uuid
            && $request['customer_email'] === 'jane@example.com'
            && $request['line_items'][0]['price_data']['currency'] === 'eur'
            && (int) $request['line_items'][0]['price_data']['unit_amount'] === 5000
            && str_contains($request['success_url'], "payment={$payment->uuid}")
            && str_starts_with($request['success_url'], config('app.frontend_url').'/market/orders'));
    });

    it('sends the customer back to the same open checkout', function () {
        $first = $this->actingAsUser($this->sales)->postJson("/api/v1/marketplace/orders/{$this->orderId}/payments")->assertCreated();
        $second = $this->actingAsUser($this->sales)->postJson("/api/v1/marketplace/orders/{$this->orderId}/payments")->assertOk();

        expect($second->json('data.id'))->toBe($first->json('data.id'))
            ->and(Payment::query()->count())->toBe(1);
    });

    it('charges in another currency at the current rate and supersedes the older checkout', function () {
        app(ExchangeRateRepository::class)->store(new RatesSnapshot('EUR', [...array_fill_keys(Currency::codes(), '1'), 'USD' => '1.0821', 'KWD' => '0.3329'], now()->toImmutable(), null), 'test');

        $eur = $this->actingAsUser($this->sales)->postJson("/api/v1/marketplace/orders/{$this->orderId}/payments")->json('data.id');

        $this->actingAsUser($this->sales)->postJson("/api/v1/marketplace/orders/{$this->orderId}/payments", ['currency' => 'USD'])
            ->assertCreated()
            ->assertJsonPath('data.amount_cents', 5411)
            ->assertJsonPath('data.currency', 'USD')
            ->assertJsonPath('data.base_amount_cents', 5000)
            ->assertJsonPath('data.exchange_rate', '1.0821');

        expect(Payment::query()->where('uuid', $eur)->value('status'))->toBe(PaymentStatus::Cancelled);
        Http::assertSent(fn (HttpRequest $request) => str_ends_with($request->url(), '/expire'));

        // Three-decimal currencies are charged in multiples of 10 (Stripe rule): 50 EUR = 16.645 KWD
        $this->actingAsUser($this->sales)->postJson("/api/v1/marketplace/orders/{$this->orderId}/payments", ['currency' => 'KWD'])
            ->assertCreated()
            ->assertJsonPath('data.amount_cents', 16650);
    });

    it('is refused without credentials, permission, or for orders that cannot be paid', function () {
        config(['payments.providers.stripe.secret' => null]);
        $this->actingAsUser($this->sales)->postJson("/api/v1/marketplace/orders/{$this->orderId}/payments")
            ->assertStatus(503)->assertJsonPath('code', 'payments_unavailable');
        config(['payments.providers.stripe.secret' => 'sk_test_123']);
        // Gateways are built once per process from config
        app(PaymentManager::class)->forgetDrivers();

        $member = $this->createUser($this->shop, 'member');
        $this->actingAsUser($member)->postJson("/api/v1/marketplace/orders/{$this->orderId}/payments")->assertForbidden();

        $this->actingAsUser($this->manager)->patchJson("/api/v1/marketplace/orders/{$this->orderId}/status", ['status' => 'paid'])->assertOk();
        $this->actingAsUser($this->sales)->postJson("/api/v1/marketplace/orders/{$this->orderId}/payments")
            ->assertStatus(409)->assertJsonPath('code', 'payment_not_allowed');
    });

    it('reports a provider failure without leaving a pending payment', function () {
        Http::swap(new Factory);
        Http::fake(['stripe.test/*' => Http::response(['error' => ['message' => 'Amount too small', 'code' => 'amount_too_small']], 400)]);

        $this->actingAsUser($this->sales)->postJson("/api/v1/marketplace/orders/{$this->orderId}/payments")
            ->assertStatus(502)->assertJsonPath('code', 'payment_gateway_error');

        expect(Payment::query()->firstOrFail())
            ->status->toBe(PaymentStatus::Failed)
            ->failure_code->toBe('amount_too_small');
    });

    it('cannot read or pay for another workspace', function () {
        $other = $this->createTenant(TenantType::Marketplace);
        $stranger = $this->createUser($other, 'manager');

        $this->actingAsUser($stranger)->postJson("/api/v1/marketplace/orders/{$this->orderId}/payments")->assertNotFound();

        $uuid = $this->actingAsUser($this->sales)->postJson("/api/v1/marketplace/orders/{$this->orderId}/payments")->json('data.id');
        $this->actingAsUser($stranger)->getJson("/api/v1/payments/{$uuid}")->assertNotFound();
        $this->actingAsUser($this->sales)->getJson("/api/v1/payments/{$uuid}")->assertOk()->assertJsonPath('data.id', $uuid);
        $this->actingAsUser($this->sales)->getJson('/api/v1/payments/not-a-uuid')->assertNotFound();
    });
});

describe('webhooks', function () {
    beforeEach(function () {
        $this->actingAsUser($this->sales)->postJson("/api/v1/marketplace/orders/{$this->orderId}/payments")->assertCreated();
        $this->payment = Payment::query()->firstOrFail();
    });

    it('marks the payment succeeded and the order paid', function () {
        stripeWebhook(completedSession($this->payment, ['payment_intent' => 'pi_123']))->assertOk();

        expect($this->payment->fresh())
            ->status->toBe(PaymentStatus::Succeeded)
            ->provider_payment_id->toBe('pi_123')
            ->paid_at->not->toBeNull()
            ->and(Order::query()->find($this->orderId))
            ->status->toBe(OrderStatus::Paid)
            ->paid_at->not->toBeNull();

        $this->actingAsUser($this->sales)->getJson("/api/v1/marketplace/orders/{$this->orderId}")
            ->assertJsonPath('data.payment.status', 'succeeded')
            ->assertJsonPath('data.payment.checkout_url', null);
    });

    it('applies each event once', function () {
        stripeWebhook(completedSession($this->payment), eventId: 'evt_same')->assertOk();
        $this->payment->fresh()->update(['status' => PaymentStatus::Pending]);

        stripeWebhook(completedSession($this->payment), eventId: 'evt_same')->assertOk();

        expect($this->payment->fresh()->status)->toBe(PaymentStatus::Pending)
            ->and(PaymentWebhookEvent::query()->count())->toBe(1);
    });

    it('rejects bad, missing and replayed signatures', function () {
        stripeWebhook(completedSession($this->payment), secret: 'whsec_wrong')->assertStatus(400);

        $this->postJson('/api/v1/payments/webhooks/stripe', ['id' => 'evt_1'])->assertStatus(400);

        $this->travel(10)->minutes();
        $payload = json_encode(['id' => 'evt_old', 'type' => 'checkout.session.completed', 'data' => ['object' => completedSession($this->payment)]]);
        $old = time() - 3600;
        $this->call('POST', '/api/v1/payments/webhooks/stripe', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => "t={$old},v1=".hash_hmac('sha256', "{$old}.{$payload}", WEBHOOK_SECRET),
        ], $payload)->assertStatus(400);

        $this->postJson('/api/v1/payments/webhooks/paypal', [])->assertNotFound();

        expect($this->payment->fresh()->status)->toBe(PaymentStatus::Pending);
    });

    it('waits for delayed payment methods', function () {
        stripeWebhook(completedSession($this->payment, ['payment_status' => 'unpaid']))->assertOk();
        expect($this->payment->fresh()->status)->toBe(PaymentStatus::Pending);

        stripeWebhook(completedSession($this->payment), 'checkout.session.async_payment_failed')->assertOk();
        expect($this->payment->fresh()->status)->toBe(PaymentStatus::Failed);
    });

    it('flags captured money for refund when the amount differs or the order was cancelled', function () {
        stripeWebhook(completedSession($this->payment, ['amount_total' => 1]))->assertOk();
        expect($this->payment->fresh())->status->toBe(PaymentStatus::NeedsRefund)->failure_code->toBe('amount_mismatch')
            ->and(Order::query()->find($this->orderId)->status)->toBe(OrderStatus::Pending);

        $this->payment->refresh()->update(['status' => PaymentStatus::Pending, 'failure_code' => null]);
        $this->actingAsUser($this->manager)->patchJson("/api/v1/marketplace/orders/{$this->orderId}/status", ['status' => 'cancelled'])->assertOk();
        expect($this->payment->fresh()->status)->toBe(PaymentStatus::Cancelled);

        // The customer completed the checkout before it was closed: money wins over our state
        stripeWebhook(completedSession($this->payment))->assertOk();
        expect($this->payment->fresh()->status)->toBe(PaymentStatus::NeedsRefund);
    });

    it('marks expired and refunded payments', function () {
        stripeWebhook(completedSession($this->payment), 'checkout.session.expired')->assertOk();
        expect($this->payment->fresh()->status)->toBe(PaymentStatus::Expired);

        $this->payment->update(['status' => PaymentStatus::Succeeded, 'provider_payment_id' => 'pi_refund']);
        stripeWebhook(['id' => 'ch_1', 'object' => 'charge', 'payment_intent' => 'pi_refund', 'refunded' => true, 'amount' => 5000, 'currency' => 'eur'], 'charge.refunded')->assertOk();
        expect($this->payment->fresh()->status)->toBe(PaymentStatus::Refunded);
    });

    it('acknowledges events it does not use', function () {
        stripeWebhook(['id' => 'pi_1', 'object' => 'payment_intent'], 'payment_intent.created')->assertOk();

        expect(PaymentWebhookEvent::query()->count())->toBe(0);
    });
});

describe('visit fees', function () {
    beforeEach(function () {
        $this->clinic = $this->createTenant(TenantType::Doctor);
        $this->reception = $this->createUser($this->clinic, 'receptionist');
        $this->patient = Patient::factory()->for($this->clinic)->create(['email' => 'pat@example.com']);
    });

    it('books a visit with a fee and collects it online', function () {
        $id = $this->actingAsUser($this->reception)->postJson('/api/v1/doctor/appointments', [
            'patient_id' => $this->patient->id, 'scheduled_at' => now()->addDay()->format('Y-m-d H:i:s'),
            'reason' => 'consultation', 'fee_cents' => 6000,
        ])->assertCreated()
            ->assertJsonPath('data.fee_cents', 6000)
            ->assertJsonPath('data.currency', 'EUR')
            ->assertJsonPath('data.can_pay', true)
            ->json('data.id');

        $this->actingAsUser($this->reception)->postJson("/api/v1/doctor/appointments/{$id}/payments")
            ->assertCreated()
            ->assertJsonPath('data.amount_cents', 6000);

        Http::assertSent(fn (HttpRequest $request) => str_contains((string) $request['success_url'], '/clinic/appointments')
            && $request['customer_email'] === 'pat@example.com');

        stripeWebhook(completedSession(Payment::query()->where('payable_type', 'appointment')->firstOrFail()))->assertOk();

        $this->actingAsUser($this->reception)->getJson("/api/v1/doctor/appointments/{$id}")
            ->assertJsonPath('data.can_pay', false)
            ->assertJsonPath('data.payment.status', 'succeeded');

        expect(Appointment::query()->find($id)->paid_at)->not->toBeNull();

        // A paid fee is frozen
        $this->actingAsUser($this->reception)->patchJson("/api/v1/doctor/appointments/{$id}", ['fee_cents' => 100])
            ->assertStatus(409)->assertJsonPath('code', 'fee_locked');

        $doctor = $this->createUser($this->clinic, 'doctor');
        $this->actingAsUser($doctor)->getJson('/api/v1/doctor/reports/summary')
            ->assertJsonPath('data.revenue_cents', 6000)
            ->assertJsonPath('data.revenue_currency', 'EUR');
    });

    it('does not bill free or cancelled visits', function () {
        $free = Appointment::factory()->for($this->clinic)->create(['patient_id' => $this->patient->id]);
        $this->actingAsUser($this->reception)->postJson("/api/v1/doctor/appointments/{$free->id}/payments")
            ->assertStatus(409)->assertJsonPath('code', 'payment_not_allowed');

        $cancelled = Appointment::factory()->for($this->clinic)->withFee()->create(['patient_id' => $this->patient->id]);
        $this->actingAsUser($this->reception)->patchJson("/api/v1/doctor/appointments/{$cancelled->id}/status", ['status' => 'cancelled'])->assertOk();
        $this->actingAsUser($this->reception)->postJson("/api/v1/doctor/appointments/{$cancelled->id}/payments")->assertStatus(409);
    });
});

it('grants permissions added by a release to the existing system roles', function () {
    $role = Role::query()->withoutGlobalScopes()->where('tenant_id', $this->shop->id)->where('slug', 'sales')->firstOrFail();
    $custom = Role::query()->withoutGlobalScopes()->create(['tenant_id' => $this->shop->id, 'slug' => 'custom', 'name' => 'Custom']);

    // As before this release: the permission did not exist yet
    Permission::query()->where('name', 'orders.pay')->delete();
    expect($role->permissions()->where('name', 'orders.pay')->exists())->toBeFalse();

    app(PermissionSynchronizer::class)->syncPermissions();

    expect($role->permissions()->where('name', 'orders.pay')->exists())->toBeTrue()
        ->and($custom->permissions()->count())->toBe(0);
});
