<?php

namespace App\Models;

use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Model;

/**
 * Platform-wide (not tenant scoped): rates are the same for every workspace.
 * Read through App\Currency\ExchangeRateRepository, which caches them.
 */
class ExchangeRate extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'rate_updated_at' => 'datetime',
            'fetched_at' => 'datetime',
        ];
    }

    /**
     * The stored decimal without trailing zeros ("1.082100000000" => "1.0821").
     */
    public function normalizedRate(): string
    {
        return (string) BigDecimal::of((string) $this->getRawOriginal('rate'))->strippedOfTrailingZeros();
    }
}
