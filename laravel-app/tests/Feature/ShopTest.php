<?php

use App\Enums\OrderStatus;
use App\Enums\TenantType;
use App\Models\CartItem;
use App\Models\ChatRoom;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Services\Marketplace\CartService;
use Database\Seeders\ChatDemoSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;

/*
| Storefront: a public catalogue for guests, a server-side cart per customer (shop.cart: every
| shop role, self-registered members included), checkout into an order of their own.
*/

beforeEach(function () {
    // The shop workspace guests browse (config tenancy.workspaces.marketplace.slug)
    $this->shop = $this->createTenant(TenantType::Marketplace, ['slug' => config('tenancy.workspaces.marketplace.slug'), 'currency' => 'EUR']);
    $this->customer = $this->createUser($this->shop, 'member');
    $this->other = $this->createUser($this->shop, 'member');
    $this->manager = $this->createUser($this->shop, 'manager');

    $this->lamp = Product::factory()->for($this->shop)->create(['name' => 'Lamp', 'sku' => 'LMP-1', 'price_cents' => 1000, 'currency' => 'EUR', 'stock' => 5, 'category' => 'home']);
    $this->mug = Product::factory()->for($this->shop)->create(['name' => 'Mug', 'sku' => 'MUG-1', 'price_cents' => 250, 'currency' => 'EUR', 'stock' => 2, 'category' => 'home']);
    $this->hidden = Product::factory()->for($this->shop)->create(['name' => 'Hidden', 'sku' => 'HID-1', 'price_cents' => 100, 'currency' => 'EUR', 'stock' => 9, 'is_active' => false]);
});

function setLine($test, $user, Product $product, int $quantity)
{
    Passport::actingAs($user, [], 'api');

    return $test->putJson("/api/v1/marketplace/cart/items/{$product->id}", ['quantity' => $quantity]);
}

describe('public catalogue', function () {
    it('lists the shop’s active products to guests, paginated, without back-office fields', function () {
        $this->getJson('/api/v1/shop/products?per_page=1')
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.per_page', 1)
            ->assertJsonPath('data.0.name', 'Lamp')
            ->assertJsonPath('data.0.is_available', true)
            ->assertJsonMissingPath('data.0.is_active')
            ->assertJsonMissingPath('data.0.created_at');
    });

    it('filters by search, category, stock and ids', function () {
        $this->mug->update(['stock' => 0]);

        $this->getJson('/api/v1/shop/products?search=mug')->assertJsonPath('data.*.name', ['Mug']);
        $this->getJson('/api/v1/shop/products?in_stock=1')->assertJsonPath('data.*.name', ['Lamp']);
        $this->getJson('/api/v1/shop/products?category=audio')->assertJsonCount(0, 'data');
        // A guest cart refresh: inactive products are never returned
        $this->getJson("/api/v1/shop/products?ids={$this->mug->id},{$this->hidden->id},abc")->assertJsonPath('data.*.name', ['Mug']);
    });

    it('never shows another workspace’s products', function () {
        Product::factory()->for($this->createTenant(TenantType::Marketplace))->create(['name' => 'Foreign']);

        expect(collect($this->getJson('/api/v1/shop/products')->json('data'))->pluck('name')->all())->not->toContain('Foreign');
    });

    it('is not served to the clinic’s frontend', function () {
        $this->getJson('/api/v1/shop/products', ['X-App-Theme' => 'doctor'])->assertNotFound();
    });
});

describe('cart', function () {
    it('is refused to guests and to roles without shop.cart', function () {
        $this->getJson('/api/v1/marketplace/cart')->assertUnauthorized();

        $clinic = $this->createTenant(TenantType::Doctor);
        $this->actingAsUser($this->createUser($clinic, 'member'))->getJson('/api/v1/marketplace/cart')->assertForbidden();
    });

    it('sets, changes and removes lines, answering with the whole cart', function () {
        setLine($this, $this->customer, $this->lamp, 2)->assertOk()
            ->assertJsonPath('data.count', 2)
            ->assertJsonPath('data.subtotal_cents', 2000)
            ->assertJsonPath('data.currency', 'EUR');

        setLine($this, $this->customer, $this->mug, 1)->assertOk()->assertJsonPath('data.subtotal_cents', 2250);
        setLine($this, $this->customer, $this->lamp, 3)->assertOk()->assertJsonPath('data.count', 4);

        $this->actingAsUser($this->customer)->deleteJson("/api/v1/marketplace/cart/items/{$this->mug->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data.items');

        setLine($this, $this->customer, $this->lamp, 0)->assertOk()->assertJsonCount(0, 'data.items');
    });

    it('refuses products that are off sale, short of stock, or of another workspace', function () {
        setLine($this, $this->customer, $this->hidden, 1)->assertUnprocessable()->assertJsonPath('code', 'product_unavailable');
        setLine($this, $this->customer, $this->mug, 3)->assertUnprocessable()->assertJsonPath('code', 'insufficient_stock');
        setLine($this, $this->customer, $this->lamp, CartService::MAX_QUANTITY + 1)->assertJsonValidationErrors('quantity');

        $foreign = Product::factory()->for($this->createTenant(TenantType::Marketplace))->create(['stock' => 10]);
        setLine($this, $this->customer, $foreign, 1)->assertNotFound();
    });

    it('caps the number of different products', function () {
        $products = Product::factory()->for($this->shop)->count(CartService::MAX_LINES)->create(['stock' => 10, 'is_active' => true]);
        foreach ($products as $product) {
            CartItem::query()->create(['tenant_id' => $this->shop->id, 'user_id' => $this->customer->id, 'product_id' => $product->id, 'quantity' => 1]);
        }

        setLine($this, $this->customer, $this->lamp, 1)->assertUnprocessable()->assertJsonPath('code', 'cart_full');
        // Changing a line already in the cart still works
        setLine($this, $this->customer, $products->first(), 2)->assertOk();
    });

    it('belongs to its customer only', function () {
        setLine($this, $this->customer, $this->lamp, 1);

        $this->actingAsUser($this->other)->getJson('/api/v1/marketplace/cart')->assertOk()->assertJsonCount(0, 'data.items');
    });

    it('flags lines that can no longer be bought and drops deleted products', function () {
        setLine($this, $this->customer, $this->lamp, 2);
        setLine($this, $this->customer, $this->mug, 2);
        $this->lamp->update(['stock' => 1]);
        $this->mug->delete();

        $this->actingAsUser($this->customer)->getJson('/api/v1/marketplace/cart')
            ->assertOk()
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.is_available', false)
            ->assertJsonPath('data.subtotal_cents', 0);

        expect(CartItem::query()->withoutGlobalScopes()->count())->toBe(1);
    });

    it('merges a guest cart, capped by stock and skipping what cannot be bought', function () {
        setLine($this, $this->customer, $this->lamp, 2);

        $this->actingAsUser($this->customer)->postJson('/api/v1/marketplace/cart/merge', ['items' => [
            ['product_id' => $this->lamp->id, 'quantity' => 9],   // 2 + 9, capped at the stock (5)
            ['product_id' => $this->mug->id, 'quantity' => 1],
            ['product_id' => $this->hidden->id, 'quantity' => 1], // off sale: skipped
            ['product_id' => 999999, 'quantity' => 1],            // unknown: skipped
        ]])->assertOk()
            ->assertJsonCount(2, 'data.items')
            ->assertJsonPath('data.count', 6);
    });

    it('prices the subtotal in the requested currency', function () {
        setLine($this, $this->customer, $this->lamp, 1);

        $this->actingAsUser($this->customer)->getJson('/api/v1/marketplace/cart?currency=XXX')->assertJsonValidationErrors('currency');
        $this->actingAsUser($this->customer)->getJson('/api/v1/marketplace/cart?currency=EUR')->assertJsonPath('data.currency', 'EUR');
    });
});

describe('checkout', function () {
    it('places an order for the customer, takes the stock and empties the cart', function () {
        setLine($this, $this->customer, $this->lamp, 2);
        setLine($this, $this->customer, $this->mug, 1);

        $this->actingAsUser($this->customer)->postJson('/api/v1/marketplace/cart/checkout', ['currency' => 'EUR'])
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.total_cents', 2250)
            ->assertJsonPath('data.customer_name', $this->customer->name)
            ->assertJsonPath('data.customer_email', $this->customer->email)
            ->assertJsonCount(2, 'data.items');

        $order = Order::query()->withoutGlobalScopes()->sole();
        expect($order->customer_id)->toBe($this->customer->id)
            ->and($order->placed_by)->toBe($this->customer->id)
            ->and($this->lamp->fresh()->stock)->toBe(3)
            ->and(CartItem::query()->withoutGlobalScopes()->count())->toBe(0);

        // A second checkout (double click) finds the cart empty and places nothing
        $this->actingAsUser($this->customer)->postJson('/api/v1/marketplace/cart/checkout')
            ->assertUnprocessable()
            ->assertJsonPath('code', 'cart_empty');
        expect(Order::query()->withoutGlobalScopes()->count())->toBe(1);
    });

    it('places nothing and keeps the cart when a line ran out of stock', function () {
        setLine($this, $this->customer, $this->lamp, 1);
        setLine($this, $this->customer, $this->mug, 2);
        $this->mug->update(['stock' => 1]);

        $this->actingAsUser($this->customer)->postJson('/api/v1/marketplace/cart/checkout')->assertJsonValidationErrors('items');

        expect(Order::query()->withoutGlobalScopes()->count())->toBe(0)
            ->and($this->lamp->fresh()->stock)->toBe(5)
            ->and(CartItem::query()->withoutGlobalScopes()->count())->toBe(2);
    });
});

describe('my orders', function () {
    beforeEach(function () {
        setLine($this, $this->customer, $this->lamp, 1);
        $this->orderId = $this->actingAsUser($this->customer)->postJson('/api/v1/marketplace/cart/checkout')->json('data.id');
    });

    it('lists the customer’s own orders only, with their lines', function () {
        $this->actingAsUser($this->customer)->getJson('/api/v1/marketplace/my/orders')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $this->orderId)
            ->assertJsonCount(1, 'data.0.items');

        $this->actingAsUser($this->other)->getJson('/api/v1/marketplace/my/orders')->assertJsonPath('meta.total', 0);
        $this->actingAsUser($this->other)->getJson("/api/v1/marketplace/my/orders/{$this->orderId}")->assertNotFound();
        $this->actingAsUser($this->other)->postJson("/api/v1/marketplace/my/orders/{$this->orderId}/cancel")->assertNotFound();

        // Staff still see it in the shop's order list
        $this->actingAsUser($this->manager)->getJson('/api/v1/marketplace/orders')->assertJsonPath('data.0.id', $this->orderId);
    });

    it('lets the customer cancel a pending order, releasing its stock, and nothing else', function () {
        $this->actingAsUser($this->customer)->postJson("/api/v1/marketplace/my/orders/{$this->orderId}/cancel")
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled');
        expect($this->lamp->fresh()->stock)->toBe(5);

        $this->actingAsUser($this->customer)->postJson("/api/v1/marketplace/my/orders/{$this->orderId}/cancel")
            ->assertStatus(409)
            ->assertJsonPath('code', 'order_not_cancellable');
    });

    it('never cancels an order that was paid in the meantime', function () {
        Order::query()->withoutGlobalScopes()->whereKey($this->orderId)->update(['status' => OrderStatus::Paid->value, 'paid_at' => now()]);

        $this->actingAsUser($this->customer)->postJson("/api/v1/marketplace/my/orders/{$this->orderId}/cancel")->assertStatus(409);
        expect(Order::query()->withoutGlobalScopes()->find($this->orderId)->status)->toBe(OrderStatus::Paid);
    });

    it('shows customers the payments they started, and only those', function () {
        $order = Order::query()->withoutGlobalScopes()->find($this->orderId);
        $payment = fn ($initiator) => Payment::query()->withoutGlobalScopes()->forceCreate([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $this->shop->id, 'payable_type' => $order->getMorphClass(), 'payable_id' => $order->id,
            'provider' => 'stripe', 'status' => 'pending', 'amount_cents' => 1000, 'currency' => 'EUR',
            'base_amount_cents' => 1000, 'base_currency' => 'EUR', 'initiated_by' => $initiator->id,
        ]);

        $mine = $payment($this->customer);
        $theirs = $payment($this->manager);

        $this->actingAsUser($this->customer)->getJson("/api/v1/payments/{$mine->uuid}")->assertOk();
        $this->actingAsUser($this->customer)->getJson("/api/v1/payments/{$theirs->uuid}")->assertNotFound();
        $this->actingAsUser($this->manager)->getJson("/api/v1/payments/{$mine->uuid}")->assertOk();
    });
});

it('grants shop.cart to every shop role, self-registered members included', function () {
    foreach (['member', 'sales', 'manager', 'admin'] as $role) {
        expect($this->createUser($this->shop, $role)->hasPermission('shop.cart'))->toBeTrue("{$role} should hold shop.cart");
    }
});

it('keeps history in Announcements only when migrating existing rooms', function () {
    $migration = require database_path('migrations/2026_12_09_100200_keep_history_in_announcements_only.php');

    $room = fn (string $slug) => ChatRoom::query()->withoutGlobalScopes()->create([
        'tenant_id' => $this->shop->id, 'name' => $slug, 'slug' => $slug, 'keeps_history' => true,
    ]);
    $announcements = $room('announcements');
    $lounge = $room('lounge');
    $message = fn (ChatRoom $room, string $body) => ['tenant_id' => $this->shop->id, 'room_id' => $room->id, 'user_id' => $this->manager->id, 'body' => $body, 'created_at' => now(), 'updated_at' => now()];
    DB::table('chat_messages')->insert([$message($lounge, 'old'), $message($announcements, 'kept')]);

    $migration->up();

    expect($lounge->fresh()->keeps_history)->toBeFalse()
        ->and($announcements->fresh()->keeps_history)->toBeTrue()
        ->and(DB::table('chat_messages')->pluck('body')->all())->toBe(['kept']);
});

it('seeds no Sales floor room for the demo shop', function () {
    $this->seed(ChatDemoSeeder::class);

    expect(ChatRoom::query()->withoutGlobalScopes()->where('tenant_id', $this->shop->id)->pluck('slug')->all())
        ->not->toContain('sales-floor')
        ->toContain('announcements');
});
