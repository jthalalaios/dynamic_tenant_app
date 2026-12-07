<?php

namespace App\Currency;

use Brick\Math\BigDecimal;

/**
 * Result of converting an amount: the converted minor units and the exact rate used
 * (units of `to` per one unit of `from`), kept as an audit snapshot on orders / payments.
 */
final readonly class Conversion
{
    public function __construct(
        public int $amount,
        public Currency $from,
        public Currency $to,
        public BigDecimal $rate,
    ) {}
}
