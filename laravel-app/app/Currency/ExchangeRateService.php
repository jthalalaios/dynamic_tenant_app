<?php

namespace App\Currency;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;

/**
 * Refreshes the stored rates from the configured provider.
 */
class ExchangeRateService
{
    public function __construct(
        private readonly ExchangeRateProvider $provider,
        private readonly ExchangeRateRepository $repository,
    ) {}

    /**
     * @throws ExchangeRateFetchFailed
     */
    public function refresh(): RatesSnapshot
    {
        $base = Currency::base()->code;
        $snapshot = $this->repository->store($this->provider->latest($base), $this->provider->name());

        Log::info('Exchange rates refreshed.', [
            'provider' => $this->provider->name(),
            'base' => $base,
            'currencies' => count($snapshot->rates),
            'as_of' => $snapshot->asOf?->toIso8601String(),
        ]);

        return $snapshot;
    }

    /**
     * True when the rates were fetched within the last $minutes.
     */
    public function isFresh(int $minutes): bool
    {
        $fetchedAt = $this->repository->latest()->fetchedAt;

        return $fetchedAt !== null && $fetchedAt->gt(now()->subMinutes($minutes));
    }

    /**
     * True when the last known rates are older than currency.exchange_rates.stale_after_hours
     * (they are still used for conversions).
     */
    public function isStale(): bool
    {
        $snapshot = $this->repository->latest();

        return $snapshot->isEmpty() || $snapshot->isStale((int) config('currency.exchange_rates.stale_after_hours', 48));
    }

    public function lastFetchedAt(): ?CarbonImmutable
    {
        return $this->repository->latest()->fetchedAt;
    }

    public function hasRates(): bool
    {
        return ! $this->repository->latest()->isEmpty();
    }
}
