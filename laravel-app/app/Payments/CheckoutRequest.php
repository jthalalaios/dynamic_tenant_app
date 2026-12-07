<?php

namespace App\Payments;

use App\Currency\Currency;
use Carbon\CarbonImmutable;

final readonly class CheckoutRequest
{
    /**
     * @param  array<string, string>  $metadata
     */
    public function __construct(
        // Our payment's UUID: idempotency key and the reference the provider echoes back
        public string $paymentId,
        public int $amount,
        public Currency $currency,
        public string $description,
        public ?string $customerEmail,
        public string $successUrl,
        public string $cancelUrl,
        public CarbonImmutable $expiresAt,
        public array $metadata = [],
    ) {}
}
