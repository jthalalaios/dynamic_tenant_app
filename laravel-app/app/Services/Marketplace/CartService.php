<?php

namespace App\Services\Marketplace;

use App\Currency\Currency;
use App\Currency\CurrencyConverter;
use App\Currency\ExchangeRateUnavailable;
use App\Exceptions\BusinessRuleException;
use App\Models\CartItem;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * A customer's shopping cart: one line per product, kept on the server so it follows the account
 * across devices. Guests keep theirs in the browser and merge it in after signing in (merge()).
 *
 * Nothing is reserved: adding checks the product is for sale and in stock right now, and
 * checkout() hands the lines to OrderService::place(), which locks the products, checks the
 * stock again and takes it, all in one transaction with emptying the cart.
 */
class CartService
{
    /** Distinct products per cart (an order takes up to 100 lines) */
    public const MAX_LINES = 50;

    /** Units of one product per cart */
    public const MAX_QUANTITY = 99;

    public function __construct(
        private readonly OrderService $orders,
        private readonly CurrencyConverter $converter,
    ) {}

    /**
     * The cart, priced in $currency. Lines whose product was deleted are dropped: they can never
     * be bought. Lines of a product taken off sale or short of stock stay, flagged unavailable,
     * so the customer sees why and decides.
     */
    public function contents(User $user, string $currency): Cart
    {
        $lines = $this->lines($user);

        $gone = $lines->filter(fn (CartItem $line) => $line->product === null);
        if ($gone->isNotEmpty()) {
            CartItem::query()->whereKey($gone->modelKeys())->delete();
            $lines = $lines->diff($gone)->values();
        }

        return new Cart($lines, Currency::of($currency), $this->subtotal($lines, $currency));
    }

    /**
     * Set how many units of a product the cart holds (0 removes the line).
     */
    public function setQuantity(User $user, Product $product, int $quantity): void
    {
        if ($quantity < 1) {
            $this->remove($user, $product);

            return;
        }

        $this->ensureBuyable($product, $quantity);

        DB::transaction(function () use ($user, $product, $quantity) {
            $this->lockCart($user);
            $exists = CartItem::query()->where('user_id', $user->id)->where('product_id', $product->id)->exists();

            if (! $exists && CartItem::query()->where('user_id', $user->id)->count() >= self::MAX_LINES) {
                throw new BusinessRuleException(__('messages.cart_full', ['max' => self::MAX_LINES]), 'cart_full', 422);
            }

            $this->write($user, [$product->id => $quantity]);
        });
    }

    public function remove(User $user, Product $product): void
    {
        CartItem::query()->where('user_id', $user->id)->where('product_id', $product->id)->delete();
    }

    public function clear(User $user): void
    {
        CartItem::query()->where('user_id', $user->id)->delete();
    }

    /**
     * Add a guest's cart (kept in the browser) to the account's. Quantities add up, capped by the
     * stock and MAX_QUANTITY; products no longer for sale, sold out or past MAX_LINES are skipped,
     * so signing in never fails because of an outdated guest cart.
     *
     * @param  list<array{product_id: int, quantity: int}>  $items
     */
    public function merge(User $user, array $items): void
    {
        $wanted = collect($items)
            ->groupBy('product_id')
            ->map(fn ($lines) => (int) $lines->sum('quantity'))
            ->filter(fn (int $quantity) => $quantity > 0);

        if ($wanted->isEmpty()) {
            return;
        }

        DB::transaction(function () use ($user, $wanted) {
            $this->lockCart($user);
            $current = CartItem::query()->where('user_id', $user->id)->pluck('quantity', 'product_id');
            $products = Product::query()->whereKey($wanted->keys())->where('is_active', true)->get(['id', 'stock'])->keyBy('id');
            $room = self::MAX_LINES - $current->count();
            $writes = [];

            foreach ($wanted as $productId => $quantity) {
                $product = $products->get($productId);
                if ($product === null || $product->stock < 1) {
                    continue;
                }

                $isNew = ! $current->has($productId);
                if ($isNew && $room < 1) {
                    continue;
                }

                $next = min((int) ($current[$productId] ?? 0) + $quantity, $product->stock, self::MAX_QUANTITY);
                if ($next !== (int) ($current[$productId] ?? 0)) {
                    $writes[$productId] = $next;
                }
                $room -= $isNew ? 1 : 0;
            }

            $this->write($user, $writes);
        });
    }

    /**
     * Turn the cart into an order billed to the customer, then empty it, atomically: the order is
     * placed only if every line can be bought (OrderService checks and takes the stock), and two
     * checkouts of the same cart (double click, two tabs) never place two orders: the second waits
     * for the first's lock (lockCart) and finds the cart empty.
     */
    public function checkout(User $user, string $currency): Order
    {
        return DB::transaction(function () use ($user, $currency) {
            $this->lockCart($user);
            $lines = CartItem::query()->where('user_id', $user->id)->orderBy('product_id')->get(['id', 'product_id', 'quantity']);

            if ($lines->isEmpty()) {
                throw new BusinessRuleException(__('messages.cart_empty'), 'cart_empty', 422);
            }

            $order = $this->orders->place([
                'customer_name' => $user->name,
                'customer_email' => $user->email,
                'currency' => $currency,
                'items' => $lines->map(fn (CartItem $line) => ['product_id' => $line->product_id, 'quantity' => $line->quantity])->all(),
            ], $user, $user);

            CartItem::query()->whereKey($lines->modelKeys())->delete();

            return $order;
        });
    }

    /**
     * @return Collection<int, CartItem>
     */
    private function lines(User $user): Collection
    {
        return CartItem::query()
            ->where('user_id', $user->id)
            ->with('product.image')
            ->orderBy('id')
            ->get();
    }

    /**
     * Sum of the lines that can be bought, converted like checkout does (unit price rounded once,
     * times the quantity), so the estimate matches the order. Null without exchange rates.
     *
     * @param  Collection<int, CartItem>  $lines
     */
    private function subtotal(Collection $lines, string $currency): ?int
    {
        try {
            return (int) $lines
                ->filter(fn (CartItem $line) => self::isAvailable($line))
                ->sum(fn (CartItem $line) => $this->converter->convert($line->product->price_cents, $line->product->currency, $currency)->amount * $line->quantity);
        } catch (ExchangeRateUnavailable) {
            return null;
        }
    }

    /**
     * The line can be checked out as it stands: product for sale, enough stock.
     */
    public static function isAvailable(CartItem $line): bool
    {
        return $line->product !== null && $line->product->is_active && $line->product->stock >= $line->quantity;
    }

    private function ensureBuyable(Product $product, int $quantity): void
    {
        if (! $product->is_active) {
            throw new BusinessRuleException(__('messages.product_unavailable'), 'product_unavailable', 422);
        }

        if ($product->stock < $quantity) {
            throw new BusinessRuleException(
                __('messages.insufficient_stock', ['product' => $product->name, 'stock' => $product->stock]),
                'insufficient_stock',
                422,
            );
        }
    }

    /**
     * Serialize every change to one customer's cart (two tabs, a double click) on their account
     * row: locking cart lines would not cover a line that does not exist yet.
     */
    private function lockCart(User $user): void
    {
        DB::table('users')->where('id', $user->id)->lockForUpdate()->value('id');
    }

    /**
     * Upsert quantities by (user, product), stamping the tenant (upserts skip model events).
     *
     * @param  array<int, int>  $quantities  product id => quantity
     */
    private function write(User $user, array $quantities): void
    {
        if ($quantities === []) {
            return;
        }

        $now = now();

        CartItem::query()->upsert(
            collect($quantities)->map(fn (int $quantity, int $productId) => [
                'tenant_id' => $user->tenant_id,
                'user_id' => $user->id,
                'product_id' => $productId,
                'quantity' => $quantity,
                'created_at' => $now,
                'updated_at' => $now,
            ])->values()->all(),
            ['user_id', 'product_id'],
            ['quantity', 'updated_at'],
        );
    }
}
