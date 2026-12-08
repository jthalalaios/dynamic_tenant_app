<?php

use App\Authorization\PermissionSynchronizer;
use App\Currency\Currency;
use App\Currency\CurrencyConverter;
use App\Currency\ExchangeRateRepository;
use App\Currency\ExchangeRateUnavailable;
use App\Currency\RatesSnapshot;
use App\Currency\UnsupportedCurrency;
use App\Enums\TenantType;
use Carbon\CarbonImmutable;

function storeRates(array $rates = [], ?CarbonImmutable $asOf = null): RatesSnapshot
{
    $defaults = ['USD' => '1.0821', 'GBP' => '0.8432', 'JPY' => '163.27', 'KWD' => '0.3329', 'CHF' => '0.9227'];
    $all = array_fill_keys(Currency::codes(), '1');

    return app(ExchangeRateRepository::class)->store(
        new RatesSnapshot('EUR', ['EUR' => '1', ...$all, ...$defaults, ...$rates], $asOf ?? now()->toImmutable(), null),
        'test',
    );
}

describe('currency registry', function () {
    it('knows the minor units of every supported currency', function () {
        expect(Currency::of('EUR')->decimals)->toBe(2)
            ->and(Currency::of('jpy')->decimals)->toBe(0)
            ->and(Currency::of('KWD')->decimals)->toBe(3)
            ->and(Currency::base()->code)->toBe('EUR');
    });

    it('converts between minor and major units exactly', function () {
        expect((string) Currency::of('EUR')->toMajor(1250))->toBe('12.50')
            ->and((string) Currency::of('JPY')->toMajor(1500))->toBe('1500')
            ->and((string) Currency::of('KWD')->toMajor(1250))->toBe('1.250')
            ->and(Currency::of('EUR')->toMinor('12.345'))->toBe(1235)
            ->and(Currency::of('JPY')->toMinor('99.5'))->toBe(100);
    });

    it('refuses unknown currencies', function () {
        Currency::of('XYZ');
    })->throws(UnsupportedCurrency::class);
});

describe('converter', function () {
    it('needs no rates for same-currency amounts', function () {
        $conversion = app(CurrencyConverter::class)->convert(1999, 'USD', 'USD');

        expect($conversion->amount)->toBe(1999)->and((string) $conversion->rate)->toBe('1');
    });

    it('converts through the base currency with a single half-up rounding', function () {
        storeRates();
        $converter = app(CurrencyConverter::class);

        // 100.00 EUR => 108.21 USD
        expect($converter->convert(10000, 'EUR', 'USD')->amount)->toBe(10821)
            // 108.21 USD => 100.00 EUR
            ->and($converter->convert(10821, 'USD', 'EUR')->amount)->toBe(10000)
            // 10.00 USD => 10 / 1.0821 * 163.27 = 1508.82 JPY => 1509 (0 decimals)
            ->and($converter->convert(1000, 'USD', 'JPY')->amount)->toBe(1509)
            // 50.00 EUR => 16.645 KWD (3 decimals)
            ->and($converter->convert(5000, 'EUR', 'KWD')->amount)->toBe(16645)
            ->and((string) $converter->rate('EUR', 'USD'))->toBe('1.082100000000');
    });

    it('refuses to convert when no rate was ever fetched', function () {
        expect(fn () => app(CurrencyConverter::class)->convert(100, 'EUR', 'USD'))->toThrow(ExchangeRateUnavailable::class)
            ->and(app(CurrencyConverter::class)->available())->toBeFalse();
    });

    it('keeps converting with the last known rates however old they are', function () {
        storeRates();
        $this->travel(30)->days();

        expect(app(CurrencyConverter::class)->convert(10000, 'EUR', 'USD')->amount)->toBe(10821)
            ->and(app(CurrencyConverter::class)->available())->toBeTrue();
    });

    it('refuses rates past the optional hard age limit', function () {
        config(['currency.exchange_rates.max_age_hours' => 24]);
        storeRates();
        $this->travel(25)->hours();

        expect(fn () => app(CurrencyConverter::class)->convert(100, 'EUR', 'USD'))->toThrow(ExchangeRateUnavailable::class)
            ->and(app(CurrencyConverter::class)->available())->toBeFalse();
    });
});

describe('public endpoints', function () {
    it('publishes the supported currencies with their decimals', function () {
        $this->getJson('/api/v1/app')
            ->assertOk()
            ->assertJsonPath('currency.base', 'EUR')
            ->assertJsonFragment(['code' => 'JPY', 'decimals' => 0])
            ->assertJsonFragment(['code' => 'KWD', 'decimals' => 3]);
    });

    it('serves the latest rates of supported currencies only', function () {
        storeRates(['AED' => '3.974']);

        $this->getJson('/api/v1/exchange-rates')
            ->assertOk()
            ->assertJsonPath('base', 'EUR')
            ->assertJsonPath('rates.USD', '1.0821')
            ->assertJsonPath('stale', false)
            ->assertJsonMissingPath('rates.AED');
    });

    it('reports missing rates as stale', function () {
        $this->getJson('/api/v1/exchange-rates')->assertOk()->assertJsonPath('stale', true)->assertJsonPath('rates', []);
    });
});

describe('preferred currency', function () {
    beforeEach(function () {
        $this->shop = $this->createTenant(TenantType::Marketplace, ['currency' => 'GBP']);
        $this->user = $this->createUser($this->shop, 'sales');
    });

    it('follows the workspace until the user picks one', function () {
        $this->actingAsUser($this->user)->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.user.currency', null)
            ->assertJsonPath('data.tenant.currency', 'GBP')
            ->assertJsonPath('data.preferences.currency', 'GBP');

        $this->actingAsUser($this->user)->patchJson('/api/v1/auth/profile', ['currency' => 'JPY'])
            ->assertOk()
            ->assertJsonPath('data.user.currency', 'JPY')
            ->assertJsonPath('data.preferences.currency', 'JPY');

        $this->actingAsUser($this->user)->patchJson('/api/v1/auth/profile', ['currency' => null])
            ->assertOk()
            ->assertJsonPath('data.preferences.currency', 'GBP');
    });

    it('rejects unsupported currencies', function () {
        $this->actingAsUser($this->user)->patchJson('/api/v1/auth/profile', ['currency' => 'XYZ'])
            ->assertJsonValidationErrors('currency');
    });

    it('keeps the currency chosen before signing up', function () {
        $this->enableTokenIssuing();
        app(PermissionSynchronizer::class)->syncPermissions();

        $this->postJson('/api/v1/auth/register', [
            'type' => 'marketplace', 'name' => 'Guest', 'email' => 'guest@example.com', 'password' => 'Str0ng-Passw0rd!', 'password_confirmation' => 'Str0ng-Passw0rd!', 'currency' => 'CHF',
        ])->assertCreated()->assertJsonPath('session.preferences.currency', 'CHF');
    });
});
