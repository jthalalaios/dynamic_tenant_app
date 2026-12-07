<?php

namespace App\Payments\Contracts;

use App\Currency\Currency;
use App\Payments\CheckoutRequest;
use App\Payments\CheckoutSession;
use App\Payments\Exceptions\InvalidWebhookSignature;
use App\Payments\Exceptions\PaymentGatewayException;
use App\Payments\WebhookEvent;
use Illuminate\Http\Request;

/**
 * A hosted-checkout payment provider. Resolved per workspace by App\Payments\PaymentManager.
 */
interface PaymentGateway
{
    /** Driver name, stored on every payment (e.g. "stripe") */
    public function name(): string;

    /** Credentials present: checkouts can be created */
    public function isConfigured(): bool;

    /**
     * The amount the provider will actually charge for $amount minor units (some providers
     * round certain currencies, e.g. Stripe charges three-decimal currencies in multiples of 10).
     */
    public function chargeableAmount(int $amount, Currency $currency): int;

    /**
     * @throws PaymentGatewayException
     */
    public function createCheckout(CheckoutRequest $request): CheckoutSession;

    /**
     * Close a checkout so it can no longer be paid.
     *
     * @throws PaymentGatewayException
     */
    public function expireCheckout(string $reference): void;

    /**
     * Verify and decode a webhook delivery. Null for event types the app does not use.
     *
     * @throws InvalidWebhookSignature
     */
    public function parseWebhook(Request $request): ?WebhookEvent;
}
