<?php

namespace App\Currency;

use App\Models\ExchangeRate;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Latest known exchange rates ("last known good").
 *
 * The `exchange_rates` table is the source of truth: it only changes when a fetch succeeds,
 * so a failed fetch never removes or replaces the previous rates. Reads go through three
 * layers, so a conversion normally needs no query and survives either store being down:
 *
 *   1. this instance (scoped: once per request / queued job),
 *   2. the shared cache (Redis in every deployed environment) with a TTL, so a missed
 *      invalidation heals itself,
 *   3. the database, with a copy of the last non-empty snapshot kept in the cache without
 *      expiry, served when the database cannot be read.
 *
 * Cache failures are logged and bypassed: they never break a checkout.
 */
class ExchangeRateRepository
{
    private ?RatesSnapshot $memo = null;

    public function __construct(private readonly Cache $cache) {}

    public function latest(): RatesSnapshot
    {
        return $this->memo ??= $this->read();
    }

    /**
     * Replace the stored rates of the snapshot's base in one transaction, then write the
     * new snapshot through to the cache. Returns the snapshot stamped with the fetch time.
     */
    public function store(RatesSnapshot $snapshot, string $provider): RatesSnapshot
    {
        $now = CarbonImmutable::now();
        $rows = [];

        foreach ($snapshot->rates as $quote => $rate) {
            $rows[] = [
                'base_currency' => $snapshot->base,
                'quote_currency' => $quote,
                'rate' => $rate,
                'provider' => $provider,
                'rate_updated_at' => $snapshot->asOf,
                'fetched_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        DB::transaction(function () use ($rows, $snapshot) {
            foreach (array_chunk($rows, 100) as $chunk) {
                ExchangeRate::query()->upsert(
                    $chunk,
                    ['base_currency', 'quote_currency'],
                    ['rate', 'provider', 'rate_updated_at', 'fetched_at', 'updated_at'],
                );
            }

            // Currencies the provider no longer quotes must not linger with an old rate
            ExchangeRate::query()
                ->where('base_currency', $snapshot->base)
                ->whereNotIn('quote_currency', array_keys($snapshot->rates))
                ->delete();
        });

        $stored = new RatesSnapshot($snapshot->base, $snapshot->rates, $snapshot->asOf, $now);

        // Only after the commit: readers must never see rates that could still roll back
        $this->memo = $stored;
        $this->remember($stored);

        return $stored;
    }

    /**
     * Drop the cached copies (the database keeps the rates).
     */
    public function forget(): void
    {
        $this->memo = null;

        $this->guard('forget', function () {
            $this->cache->forget($this->cacheKey());
            $this->cache->forget($this->lastKnownKey());
        });
    }

    private function read(): RatesSnapshot
    {
        $cached = $this->guard('read', fn () => $this->cache->get($this->cacheKey()));

        if (is_array($cached)) {
            return RatesSnapshot::fromArray($cached);
        }

        try {
            $snapshot = $this->load(Currency::base()->code);
        } catch (Throwable $e) {
            // Database unreachable: serve the last snapshot the cache saw, if any
            $lastKnown = $this->guard('read', fn () => $this->cache->get($this->lastKnownKey()));

            if (! is_array($lastKnown)) {
                throw $e;
            }

            Log::warning('Exchange rates served from the cache: the database could not be read.', ['error' => $e->getMessage()]);

            return RatesSnapshot::fromArray($lastKnown);
        }

        $this->remember($snapshot);

        return $snapshot;
    }

    private function remember(RatesSnapshot $snapshot): void
    {
        $this->guard('write', function () use ($snapshot) {
            // An empty table is cached briefly so the first successful fetch shows up quickly
            // even if its write-through is lost
            $ttl = $snapshot->isEmpty() ? 60 : max(60, (int) config('currency.exchange_rates.cache_ttl_minutes', 120) * 60);

            $this->cache->put($this->cacheKey(), $snapshot->toArray(), $ttl);

            if (! $snapshot->isEmpty()) {
                $this->cache->forever($this->lastKnownKey(), $snapshot->toArray());
            }
        });
    }

    private function load(string $base): RatesSnapshot
    {
        $rows = ExchangeRate::query()
            ->where('base_currency', $base)
            ->get(['quote_currency', 'rate', 'rate_updated_at', 'fetched_at']);

        if ($rows->isEmpty()) {
            return RatesSnapshot::empty($base);
        }

        $rates = $rows->mapWithKeys(fn (ExchangeRate $row) => [$row->quote_currency => $row->normalizedRate()])->sortKeys()->all();

        return new RatesSnapshot(
            $base,
            $rates,
            $rows->max('rate_updated_at')?->toImmutable(),
            // Every fetch rewrites all rows; the oldest one decides how fresh the snapshot is
            $rows->min('fetched_at')?->toImmutable(),
        );
    }

    /**
     * Run a cache operation; on failure log it and carry on without the cache.
     *
     * @template T
     *
     * @param  callable(): T  $operation
     * @return T|null
     */
    private function guard(string $action, callable $operation): mixed
    {
        try {
            return $operation();
        } catch (Throwable $e) {
            Log::warning("Exchange rate cache {$action} failed; using the database.", ['error' => $e->getMessage()]);

            return null;
        }
    }

    private function cacheKey(): string
    {
        return config('currency.exchange_rates.cache_key').':'.Currency::base()->code;
    }

    private function lastKnownKey(): string
    {
        return $this->cacheKey().':last-known';
    }
}
