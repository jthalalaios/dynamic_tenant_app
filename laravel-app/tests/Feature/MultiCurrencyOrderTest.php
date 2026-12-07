<?php

use App\Currency\Currency;
use App\Currency\ExchangeRateRepository;
use App\Currency\RatesSnapshot;
use App\Enums\TenantType;
use App\Models\Order;
use App\Models\Product;
use Brick\Math\BigDecimal;

beforeEach(function () {
    $this->shop = $this->createTenant(TenantType::Marketplace);
    $this->sales = $this->createUser($this->shop, 'sales');
    $this->eur = Product::factory()->for($this->shop)->create(['price_cents' => 10000, 'currency' => 'EUR', 'stock' => 10]);
    $this->usd = Product::factory()->for($this->shop)->create(['price_cents' => 2499, 'currency' => 'USD', 'stock' => 10]);
});

function seedRates(): void
{
    app(ExchangeRateRepository::class)->store(new RatesSnapshot('EUR', [
        ...array_fill_keys(Currency::codes(), '1'),
        'EUR' => '1', 'USD' => '1.0821', 'JPY' => '163.27',
    ], now()->toImmutable(), null), 'test');
}

it('places an order in the workspace currency without needing rates', function () {
    $this->actingAsUser($this->sales)->postJson('/api/v1/marketplace/orders', [
        'customer_name' => 'Jane',
        'items' => [['product_id' => $this->eur->id, 'quantity' => 2]],
    ])->assertCreated()
        ->assertJsonPath('data.currency', 'EUR')
        ->assertJsonPath('data.total_cents', 20000)
        ->assertJsonPath('data.base_total_cents', 20000)
        ->assertJsonPath('data.can_pay', true);
});

it('converts products of other currencies into the order currency and snapshots the rate', function () {
    seedRates();

    $id = $this->actingAsUser($this->sales)->postJson('/api/v1/marketplace/orders', [
        'customer_name' => 'Jane',
        'currency' => 'USD',
        'items' => [
            ['product_id' => $this->eur->id, 'quantity' => 1],
            ['product_id' => $this->usd->id, 'quantity' => 2],
        ],
    ])->assertCreated()
        // 100.00 EUR = 108.21 USD; 2 × 24.99 USD = 49.98 USD
        ->assertJsonPath('data.currency', 'USD')
        ->assertJsonPath('data.total_cents', 10821 + 4998)
        // 158.19 USD / 1.0821 = 146.19 EUR
        ->assertJsonPath('data.base_total_cents', 14619)
        ->assertJsonPath('data.base_currency', 'EUR')
        ->json('data.id');

    $order = Order::query()->with('items')->findOrFail($id);
    $line = $order->items->firstWhere('product_id', $this->eur->id);

    expect((string) BigDecimal::of((string) $order->exchange_rate)->strippedOfTrailingZeros())->toBe('1.0821')
        ->and($line->source_currency)->toBe('EUR')
        ->and($line->source_unit_price_cents)->toBe(10000)
        ->and($line->unit_price_cents)->toBe(10821)
        ->and($line->base_line_total_cents)->toBe(10000);
});

it('respects zero-decimal currencies', function () {
    seedRates();

    $this->actingAsUser($this->sales)->postJson('/api/v1/marketplace/orders', [
        'customer_name' => 'Jane',
        'currency' => 'JPY',
        'items' => [['product_id' => $this->eur->id, 'quantity' => 1]],
    ])->assertCreated()
        // 100.00 EUR × 163.27 = 16327 JPY (no minor units)
        ->assertJsonPath('data.total_cents', 16327);
});

it('refuses conversions without rates and keeps the stock', function () {
    $this->actingAsUser($this->sales)->postJson('/api/v1/marketplace/orders', [
        'customer_name' => 'Jane',
        'items' => [['product_id' => $this->usd->id, 'quantity' => 1]],
    ])->assertStatus(503)->assertJsonPath('code', 'exchange_rate_unavailable');

    expect($this->usd->fresh()->stock)->toBe(10)->and(Order::query()->count())->toBe(0);
});

it('rejects unsupported order currencies', function () {
    $this->actingAsUser($this->sales)->postJson('/api/v1/marketplace/orders', [
        'customer_name' => 'Jane',
        'currency' => 'XYZ',
        'items' => [['product_id' => $this->eur->id, 'quantity' => 1]],
    ])->assertJsonValidationErrors('currency');
});

it('reports revenue in the base currency across order currencies', function () {
    seedRates();
    $manager = $this->createUser($this->shop, 'manager');

    foreach (['EUR', 'USD'] as $currency) {
        $id = $this->actingAsUser($this->sales)->postJson('/api/v1/marketplace/orders', [
            'customer_name' => 'Jane', 'currency' => $currency,
            'items' => [['product_id' => $this->eur->id, 'quantity' => 1]],
        ])->json('data.id');

        $this->actingAsUser($manager)->patchJson("/api/v1/marketplace/orders/{$id}/status", ['status' => 'paid'])
            ->assertOk()
            ->assertJsonPath('data.can_pay', false);
    }

    $this->actingAsUser($manager)->getJson('/api/v1/marketplace/dashboard')
        ->assertOk()
        ->assertJsonPath('data.stats.revenue_cents', 20000)
        ->assertJsonPath('data.stats.revenue_currency', 'EUR');

    $this->actingAsUser($manager)->getJson('/api/v1/marketplace/insights/top-products')
        ->assertOk()
        ->assertJsonPath('data.0.revenue_cents', 20000)
        ->assertJsonPath('data.0.currency', 'EUR');
});

it('prices new products in the workspace currency by default', function () {
    $this->shop->update(['currency' => 'CHF']);
    $manager = $this->createUser($this->shop, 'manager');

    $this->actingAsUser($manager)->postJson('/api/v1/marketplace/products', ['sku' => 'NEW-1', 'name' => 'New', 'price_cents' => 500])
        ->assertCreated()
        ->assertJsonPath('data.currency', 'CHF');

    $this->actingAsUser($manager)->postJson('/api/v1/marketplace/products', ['sku' => 'NEW-2', 'name' => 'New', 'price_cents' => 500, 'currency' => 'ABC'])
        ->assertJsonValidationErrors('currency');
});
