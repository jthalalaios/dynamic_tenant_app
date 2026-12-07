<?php

namespace App\Jobs;

use App\Currency\ExchangeRateService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Fetches the latest exchange rates. Scheduled hourly (routes/console.php).
 *
 * A failed attempt throws, so the queue retries it after 1 minute, 1 hour, 2 hours and
 * then once a day (currency.exchange_rates.backoff / tries). Job-level `tries()` and
 * `backoff()` take precedence over the worker's --tries / --backoff flags.
 *
 * Unique for 55 minutes: a manual dispatch and the hourly one never run side by side, while
 * the next hourly run can still start during a long retry wait. Whichever run succeeds
 * first wins; pending retries then find fresh rates and stop without calling the API.
 */
class FetchExchangeRates implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /** Seconds one attempt may take (HTTP timeout is 10s) */
    public int $timeout = 30;

    /** Seconds the uniqueness lock is held at most */
    public int $uniqueFor = 3300;

    public function tries(): int
    {
        return max(1, (int) config('currency.exchange_rates.tries', 7));
    }

    /**
     * Delay before retry N (the last value repeats for later attempts).
     *
     * @return list<int>
     */
    public function backoff(): array
    {
        return array_values(config('currency.exchange_rates.backoff', [60, 3600, 7200, 86400]));
    }

    public function handle(ExchangeRateService $rates): void
    {
        // A retry that another run already made redundant
        if ($this->attempts() > 1 && $rates->isFresh((int) config('currency.exchange_rates.fresh_minutes', 50))) {
            return;
        }

        try {
            $rates->refresh();
        } catch (Throwable $e) {
            $next = $this->attempts() < $this->tries() ? $this->nextDelay() : null;

            Log::warning('Exchange rate fetch failed; the last known rates stay in use.', [
                'attempt' => $this->attempts(),
                'max_attempts' => $this->tries(),
                'retry_in_seconds' => $next,
                'last_fetched_at' => $this->lastFetchedAt($rates),
                'error' => $e->getMessage(),
            ]);

            // Rethrow: the queue schedules the retry with backoff()
            throw $e;
        }
    }

    /**
     * Every attempt failed: conversions keep using the last known rates (stored in the
     * database, cached in Redis). The next hourly run starts over.
     */
    public function failed(?Throwable $e): void
    {
        Log::error('Exchange rate fetch gave up after every retry; the last known rates stay in use.', [
            'attempts' => $this->tries(),
            'last_fetched_at' => $this->lastFetchedAt(app(ExchangeRateService::class)),
            'error' => $e?->getMessage(),
        ]);
    }

    private function lastFetchedAt(ExchangeRateService $rates): ?string
    {
        // Logging must never mask the original failure
        return rescue(fn () => $rates->lastFetchedAt()?->toIso8601String(), null, false);
    }

    private function nextDelay(): int
    {
        $backoff = $this->backoff();

        return $backoff[min($this->attempts() - 1, count($backoff) - 1)] ?? 0;
    }
}
