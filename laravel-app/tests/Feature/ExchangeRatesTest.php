<?php

use App\Currency\Currency;
use App\Currency\CurrencyConverter;
use App\Currency\ExchangeRateFetchFailed;
use App\Currency\ExchangeRateRepository;
use App\Currency\ExchangeRateService;
use App\Jobs\FetchExchangeRates;
use App\Models\ExchangeRate;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;

const TEST_RATE_KEY = 'test-key-123';

beforeEach(function () {
    config([
        'currency.exchange_rates.key' => TEST_RATE_KEY,
        'currency.exchange_rates.url' => 'https://rates.test/v6',
    ]);
});

function providerPayload(array $overrides = []): array
{
    $rates = ['EUR' => 1, 'USD' => 1.0821, 'GBP' => 0.8432, 'JPY' => 163.27, 'KWD' => 0.3329, 'AED' => 3.974];
    foreach (Currency::codes() as $code) {
        $rates[$code] ??= 1.5;
    }

    return [
        'result' => 'success',
        'base_code' => 'EUR',
        'time_last_update_unix' => 1796601601,
        'conversion_rates' => $rates,
        ...$overrides,
    ];
}

it('fetches rates against the base currency and stores them exactly', function () {
    Http::fake(['rates.test/*' => Http::response(providerPayload())]);

    $this->artisan('exchange-rates:fetch')->assertSuccessful();

    Http::assertSent(fn ($request) => $request->url() === 'https://rates.test/v6/'.TEST_RATE_KEY.'/latest/EUR');

    expect(ExchangeRate::query()->where('quote_currency', 'USD')->first()->normalizedRate())->toBe('1.0821')
        ->and(ExchangeRate::query()->where('quote_currency', 'AED')->exists())->toBeTrue()
        ->and(app(ExchangeRateRepository::class)->latest()->rates['JPY'])->toBe('163.27')
        ->and(app(ExchangeRateRepository::class)->latest()->asOf?->getTimestamp())->toBe(1796601601);
});

it('replaces the cached snapshot after every refresh', function () {
    Http::fakeSequence('rates.test/*')
        ->push(providerPayload())
        ->push(providerPayload(['conversion_rates' => [...providerPayload()['conversion_rates'], 'USD' => 1.2]]));

    $service = app(ExchangeRateService::class);
    $service->refresh();
    expect(app(ExchangeRateRepository::class)->latest()->rates['USD'])->toBe('1.0821');

    $service->refresh();
    expect(app(ExchangeRateRepository::class)->latest()->rates['USD'])->toBe('1.2');
});

it('fails on provider errors without storing anything', function (Closure $response) {
    $response = $response();
    Http::fake(['rates.test/*' => is_int($response) ? Http::response('oops', $response) : Http::response($response)]);

    expect(fn () => app(ExchangeRateService::class)->refresh())->toThrow(ExchangeRateFetchFailed::class)
        ->and(ExchangeRate::query()->count())->toBe(0);
})->with([
    // Closures: the payloads read config, which only exists once the app has booted
    'invalid key' => [fn () => ['result' => 'error', 'error-type' => 'invalid-key']],
    'server error' => [fn () => 503],
    'wrong base' => [fn () => providerPayload(['base_code' => 'USD'])],
    'missing supported currency' => [fn () => providerPayload(['conversion_rates' => ['EUR' => 1, 'USD' => 1.1]])],
]);

it('never leaks the API key in errors', function () {
    Http::fake(fn () => throw new ConnectionException('cURL error 28: timed out for https://rates.test/v6/'.TEST_RATE_KEY.'/latest/EUR'));

    try {
        app(ExchangeRateService::class)->refresh();
        $this->fail('Expected the fetch to fail.');
    } catch (ExchangeRateFetchFailed $e) {
        expect($e->getMessage())->not->toContain(TEST_RATE_KEY)->toContain('***');
    }
});

describe('scheduled job', function () {
    it('runs hourly on one server', function () {
        $event = collect(app(Schedule::class)->events())->first(fn ($e) => $e->description === 'exchange-rates:fetch');

        expect($event)->not->toBeNull()
            ->and($event->expression)->toBe('0 * * * *')
            ->and($event->onOneServer)->toBeTrue();
    });

    it('retries after 1 minute, 1 hour, 2 hours, then daily', function () {
        $job = new FetchExchangeRates;

        expect($job->backoff())->toBe([60, 3600, 7200, 86400])
            ->and($job->tries())->toBe(7)
            ->and($job)->toBeInstanceOf(ShouldBeUnique::class);
    });

    it('rethrows failures so the queue schedules the next retry', function () {
        Http::fake(['rates.test/*' => Http::response('down', 500)]);

        $job = (new FetchExchangeRates)->withFakeQueueInteractions();

        expect(fn () => $job->handle(app(ExchangeRateService::class)))->toThrow(ExchangeRateFetchFailed::class);
    });

    it('lets a pending retry stop once another run refreshed the rates', function () {
        Http::fake(['rates.test/*' => Http::response(providerPayload())]);
        app(ExchangeRateService::class)->refresh();
        Http::fake(['rates.test/*' => Http::response('down', 500)]);

        $job = (new FetchExchangeRates)->withFakeQueueInteractions();
        $job->job->attempts = 3;
        $job->handle(app(ExchangeRateService::class));

        Http::assertNothingSent();
    });

    it('queues a fetch on first boot only', function () {
        Queue::fake();

        $this->artisan('exchange-rates:fetch', ['--queue' => true, '--if-missing' => true])->assertSuccessful();
        Queue::assertPushed(FetchExchangeRates::class, 1);

        Http::fake(['rates.test/*' => Http::response(providerPayload())]);
        app(ExchangeRateService::class)->refresh();

        $this->artisan('exchange-rates:fetch', ['--queue' => true, '--if-missing' => true])->assertSuccessful();
        Queue::assertPushed(FetchExchangeRates::class, 1);
    });
});

describe('last known rates', function () {
    beforeEach(function () {
        // The first fetch succeeds, every later one fails
        Http::fakeSequence('rates.test/*')->push(providerPayload())->whenEmpty(Http::response('down', 500));
        app(ExchangeRateService::class)->refresh();
    });

    it('keeps the previous rates in use when a fetch fails', function () {
        $this->travel(2)->hours();

        expect(fn () => app(ExchangeRateService::class)->refresh())->toThrow(ExchangeRateFetchFailed::class);

        // A later request (fresh scoped repository) still converts with the stored rates
        app()->forgetScopedInstances();

        expect(ExchangeRate::query()->count())->toBeGreaterThan(0)
            ->and(app(CurrencyConverter::class)->convert(10000, 'EUR', 'USD')->amount)->toBe(10821);

        $this->getJson('/api/v1/exchange-rates')->assertOk()->assertJsonPath('rates.USD', '1.0821')->assertJsonPath('stale', false);
    });

    it('serves old rates flagged as stale instead of dropping them', function () {
        $this->travel(config('currency.exchange_rates.stale_after_hours') + 1)->hours();
        app()->forgetScopedInstances();

        expect(app(ExchangeRateService::class)->isStale())->toBeTrue()
            ->and(app(CurrencyConverter::class)->convert(10000, 'EUR', 'USD')->amount)->toBe(10821);

        $this->getJson('/api/v1/exchange-rates')->assertOk()->assertJsonPath('rates.USD', '1.0821')->assertJsonPath('stale', true);
    });

    it('reads from the database when the cache is down', function () {
        $cache = Mockery::mock(CacheRepository::class);
        $cache->shouldReceive('get', 'put', 'forever', 'forget')->andThrow(new RuntimeException('Connection refused [tcp://redis:6379]'));

        $repository = new ExchangeRateRepository($cache);

        expect($repository->latest()->rates['USD'])->toBe('1.0821');
    });

    it('serves the last known snapshot from the cache when the database is down', function () {
        $store = app('cache')->store();
        $store->forget(config('currency.exchange_rates.cache_key').':EUR');
        Schema::drop('exchange_rates');

        expect((new ExchangeRateRepository($store))->latest()->rates['USD'])->toBe('1.0821');
    });

    it('fails loudly when neither the database nor a cached copy has rates', function () {
        app('cache')->store()->flush();
        Schema::drop('exchange_rates');

        expect(fn () => (new ExchangeRateRepository(app('cache')->store()))->latest())->toThrow(QueryException::class);
    });

    it('lets a lost cache update heal after the cache TTL', function () {
        // A rate changed behind the cache's back (e.g. its write-through was lost)
        ExchangeRate::query()->where('quote_currency', 'USD')->update(['rate' => '1.5']);
        $fresh = fn () => (new ExchangeRateRepository(app('cache')->store()))->latest()->rates['USD'];

        expect($fresh())->toBe('1.0821');

        $this->travel(config('currency.exchange_rates.cache_ttl_minutes') + 1)->minutes();

        expect($fresh())->toBe('1.5');
    });
});
