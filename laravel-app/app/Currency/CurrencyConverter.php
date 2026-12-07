<?php

namespace App\Currency;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Converts minor-unit amounts between supported currencies with exact decimal math.
 *
 * Rates are stored against the base currency (EUR): rate[X] = units of X per 1 EUR, so
 * from → to is rate[to] / rate[from]. Each conversion is rounded once (half up), at the end.
 */
class CurrencyConverter
{
    /** Scale of stored conversion rates (exchange_rate columns are decimal(24, 12)) */
    public const RATE_SCALE = 12;

    public function __construct(private readonly ExchangeRateRepository $rates) {}

    /**
     * @throws UnsupportedCurrency
     * @throws ExchangeRateUnavailable
     */
    public function convert(int $amount, Currency|string $from, Currency|string $to): Conversion
    {
        $from = $from instanceof Currency ? $from : Currency::of($from);
        $to = $to instanceof Currency ? $to : Currency::of($to);

        if ($from->is($to)) {
            return new Conversion($amount, $from, $to, BigDecimal::one());
        }

        [$fromRate, $toRate] = $this->pair($from, $to);

        // amount / 10^dFrom * (toRate / fromRate) * 10^dTo, as one division
        $converted = BigDecimal::of($amount)
            ->multipliedBy($toRate)
            ->multipliedBy($to->minorFactor())
            ->dividedBy($fromRate->multipliedBy($from->minorFactor()), 0, RoundingMode::HalfUp)
            ->toInt();

        return new Conversion($converted, $from, $to, $toRate->dividedBy($fromRate, self::RATE_SCALE, RoundingMode::HalfUp));
    }

    /**
     * Units of $to per one unit of $from.
     */
    public function rate(Currency|string $from, Currency|string $to): BigDecimal
    {
        return $this->convert(0, $from, $to)->rate;
    }

    /**
     * Rates are usable when some were ever fetched (and, only when a hard limit is
     * configured, are not older than it).
     */
    public function available(): bool
    {
        return $this->usable($this->rates->latest());
    }

    /**
     * @return array{BigDecimal, BigDecimal}
     */
    private function pair(Currency $from, Currency $to): array
    {
        $snapshot = $this->rates->latest();

        if (! $this->usable($snapshot)) {
            throw new ExchangeRateUnavailable($from->code, $to->code);
        }

        $fromRate = $snapshot->rate($from->code);
        $toRate = $snapshot->rate($to->code);

        if ($fromRate === null || $toRate === null || $fromRate->isZero()) {
            throw new ExchangeRateUnavailable($from->code, $to->code);
        }

        return [$fromRate, $toRate];
    }

    /**
     * Last known rates are used however old they are, unless an operator set a hard limit.
     */
    private function usable(RatesSnapshot $snapshot): bool
    {
        if ($snapshot->isEmpty()) {
            return false;
        }

        $maxAge = config('currency.exchange_rates.max_age_hours');

        return ! $maxAge || ! $snapshot->isStale((int) $maxAge);
    }
}
