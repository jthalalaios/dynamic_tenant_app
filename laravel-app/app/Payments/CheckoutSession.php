<?php

namespace App\Payments;

use Carbon\CarbonImmutable;

final readonly class CheckoutSession
{
    public function __construct(
        public string $reference,
        public string $url,
        public ?CarbonImmutable $expiresAt,
    ) {}
}
