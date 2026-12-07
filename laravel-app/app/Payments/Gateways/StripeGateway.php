<?php

namespace App\Payments\Gateways;

use App\Currency\Currency;
use App\Payments\CheckoutRequest;
use App\Payments\CheckoutSession;
use App\Payments\Contracts\PaymentGateway;
use App\Payments\Exceptions\InvalidWebhookSignature;
use App\Payments\Exceptions\PaymentGatewayException;
use App\Payments\WebhookEvent;
use App\Payments\WebhookOutcome;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;

/**
 * Stripe Checkout over the REST API (form-encoded, https://docs.stripe.com/api).
 *
 * Amounts are Stripe's "smallest currency unit", which equals the app's minor units for every
 * supported currency; three-decimal currencies must end in 0, see chargeableAmount().
 * Webhooks are verified with the endpoint's signing secret (Stripe-Signature, HMAC-SHA256).
 */
class StripeGateway implements PaymentGateway
{
    /**
     * @param  array{secret?: ?string, webhook_secret?: ?string, api_base?: string, api_version?: ?string, timeout?: int, webhook_tolerance?: int}  $config
     */
    public function __construct(
        private readonly Http $http,
        private readonly array $config,
    ) {}

    public function name(): string
    {
        return 'stripe';
    }

    public function isConfigured(): bool
    {
        return filled($this->config['secret'] ?? null);
    }

    public function chargeableAmount(int $amount, Currency $currency): int
    {
        // Stripe: amounts in three-decimal currencies (BHD, KWD, ...) must be a multiple of 10
        return $currency->decimals === 3 ? intdiv($amount + 5, 10) * 10 : $amount;
    }

    public function createCheckout(CheckoutRequest $request): CheckoutSession
    {
        $payload = [
            'mode' => 'payment',
            'client_reference_id' => $request->paymentId,
            'success_url' => $request->successUrl,
            'cancel_url' => $request->cancelUrl,
            'expires_at' => $request->expiresAt->getTimestamp(),
            'line_items' => [[
                'quantity' => 1,
                'price_data' => [
                    'currency' => strtolower($request->currency->code),
                    'unit_amount' => $request->amount,
                    'product_data' => ['name' => mb_substr($request->description, 0, 250)],
                ],
            ]],
            'metadata' => ['payment_id' => $request->paymentId, ...$request->metadata],
            'payment_intent_data' => ['metadata' => ['payment_id' => $request->paymentId, ...$request->metadata]],
        ];

        if (filled($request->customerEmail)) {
            $payload['customer_email'] = $request->customerEmail;
        }

        // Same key on a retried request => Stripe returns the session it already created
        $response = $this->send(fn (PendingRequest $http) => $http
            ->withHeaders(['Idempotency-Key' => 'checkout-'.$request->paymentId])
            ->post('/v1/checkout/sessions', $payload));

        $id = $response->json('id');
        $url = $response->json('url');

        if (! is_string($id) || ! is_string($url)) {
            throw new PaymentGatewayException('Stripe returned an incomplete checkout session.');
        }

        $expiresAt = $response->json('expires_at');

        return new CheckoutSession($id, $url, is_numeric($expiresAt) ? CarbonImmutable::createFromTimestampUTC((int) $expiresAt) : $request->expiresAt);
    }

    public function expireCheckout(string $reference): void
    {
        $this->send(fn (PendingRequest $http) => $http->post('/v1/checkout/sessions/'.rawurlencode($reference).'/expire'));
    }

    public function parseWebhook(Request $request): ?WebhookEvent
    {
        $payload = $request->getContent();
        $this->verifySignature($payload, $request->header('Stripe-Signature'));

        $event = json_decode($payload, true);
        $object = is_array($event) ? ($event['data']['object'] ?? null) : null;

        if (! is_array($event) || ! is_string($event['id'] ?? null) || ! is_string($event['type'] ?? null) || ! is_array($object)) {
            throw new InvalidWebhookSignature('Malformed Stripe event.');
        }

        $type = $event['type'];
        $make = fn (WebhookOutcome $outcome, array $extra = []) => new WebhookEvent(...[
            'id' => $event['id'],
            'type' => $type,
            'outcome' => $outcome,
            'paymentId' => $this->string($object['client_reference_id'] ?? $object['metadata']['payment_id'] ?? null),
            'reference' => str_starts_with($type, 'checkout.session.') ? $this->string($object['id'] ?? null) : null,
            'providerPaymentId' => $this->string($object['payment_intent'] ?? null),
            'amount' => is_int($object['amount_total'] ?? null) ? $object['amount_total'] : (is_int($object['amount'] ?? null) ? $object['amount'] : null),
            'currency' => is_string($object['currency'] ?? null) ? strtoupper($object['currency']) : null,
            ...$extra,
        ]);

        return match ($type) {
            // Card payments are paid on completion; delayed methods (SEPA, ...) report later
            'checkout.session.completed' => in_array($object['payment_status'] ?? null, ['paid', 'no_payment_required'], true)
                ? $make(WebhookOutcome::Succeeded)
                : null,
            'checkout.session.async_payment_succeeded' => $make(WebhookOutcome::Succeeded),
            'checkout.session.async_payment_failed' => $make(WebhookOutcome::Failed, [
                'failureCode' => 'async_payment_failed',
                'failureMessage' => 'The payment method was declined after checkout.',
            ]),
            'checkout.session.expired' => $make(WebhookOutcome::Expired),
            // Only full refunds change the payment's status; partial ones stay "succeeded"
            'charge.refunded' => ($object['refunded'] ?? false) === true ? $make(WebhookOutcome::Refunded) : null,
            default => null,
        };
    }

    /**
     * Stripe-Signature: t=<unix>,v1=<hex>[,v1=<hex>...]; signed payload is "<t>.<raw body>".
     */
    private function verifySignature(string $payload, ?string $header): void
    {
        $secret = $this->config['webhook_secret'] ?? null;

        if (blank($secret)) {
            throw new InvalidWebhookSignature('STRIPE_WEBHOOK_SECRET is not configured.');
        }

        $timestamp = null;
        $signatures = [];

        foreach (explode(',', (string) $header) as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, '');

            if ($key === 't' && ctype_digit($value)) {
                $timestamp = (int) $value;
            } elseif ($key === 'v1' && $value !== '') {
                $signatures[] = $value;
            }
        }

        if ($timestamp === null || $signatures === []) {
            throw new InvalidWebhookSignature('Missing Stripe signature.');
        }

        $tolerance = (int) ($this->config['webhook_tolerance'] ?? 300);
        if (abs(time() - $timestamp) > $tolerance) {
            throw new InvalidWebhookSignature('Stripe signature timestamp outside the tolerance window.');
        }

        $expected = hash_hmac('sha256', "{$timestamp}.{$payload}", (string) $secret);

        foreach ($signatures as $signature) {
            if (hash_equals($expected, $signature)) {
                return;
            }
        }

        throw new InvalidWebhookSignature('Stripe signature mismatch.');
    }

    /**
     * @param  callable(PendingRequest): Response  $call
     */
    private function send(callable $call): Response
    {
        if (! $this->isConfigured()) {
            throw new PaymentGatewayException('Stripe is not configured (STRIPE_SECRET).');
        }

        $http = $this->http
            ->baseUrl(rtrim((string) ($this->config['api_base'] ?? 'https://api.stripe.com'), '/'))
            ->withToken((string) $this->config['secret'])
            ->acceptJson()
            ->asForm()
            ->connectTimeout(5)
            ->timeout((int) ($this->config['timeout'] ?? 15));

        if (filled($this->config['api_version'] ?? null)) {
            $http = $http->withHeaders(['Stripe-Version' => (string) $this->config['api_version']]);
        }

        try {
            $response = $call($http);
        } catch (ConnectionException) {
            throw new PaymentGatewayException('Stripe could not be reached.');
        }

        if ($response->failed()) {
            throw new PaymentGatewayException(
                (string) ($response->json('error.message') ?? 'Stripe request failed with HTTP '.$response->status().'.'),
                $this->string($response->json('error.code')),
            );
        }

        return $response;
    }

    private function string(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
