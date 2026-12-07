<?php

namespace App\Payments;

/**
 * A provider webhook, verified and reduced to what the app acts on.
 */
final readonly class WebhookEvent
{
    public function __construct(
        public string $id,
        public string $type,
        public WebhookOutcome $outcome,
        // Our payment UUID echoed back by the provider, when the event carries it
        public ?string $paymentId = null,
        // Checkout session id
        public ?string $reference = null,
        // Provider payment id (Stripe PaymentIntent)
        public ?string $providerPaymentId = null,
        // Amount / currency the provider says it captured, to cross-check
        public ?int $amount = null,
        public ?string $currency = null,
        public ?string $failureCode = null,
        public ?string $failureMessage = null,
    ) {}
}
