<?php

namespace App\Services\Marketplace;

use App\Currency\Currency;
use App\Currency\CurrencyConverter;
use App\Enums\OrderStatus;
use App\Exceptions\BusinessRuleException;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Payments\PaymentService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class OrderService
{
    public function __construct(
        private readonly CurrencyConverter $converter,
        private readonly PaymentService $payments,
    ) {}

    /**
     * Place an order, reserving stock atomically.
     *
     * Products may be priced in different currencies: every line is converted into the order's
     * currency (the request's, else the workspace's) at the current rate. The total is also kept
     * in the base currency with the rate used, so reports stay correct when rates move.
     *
     * $customer is the account buying (storefront checkout); staff placing an order for someone
     * at the counter leave it null.
     *
     * @param  array{customer_name: string, customer_email?: ?string, currency?: ?string, items: list<array{product_id: int, quantity: int}>}  $data
     */
    public function place(array $data, User $actor, ?User $customer = null): Order
    {
        $currency = Currency::of($data['currency'] ?? $actor->tenant?->currency ?? Currency::base()->code);
        $base = Currency::base();

        return DB::transaction(function () use ($data, $actor, $customer, $currency, $base) {
            // Merge duplicate lines, then lock rows in a stable order to avoid deadlocks
            $quantities = collect($data['items'])
                ->groupBy('product_id')
                ->map(fn ($lines) => (int) $lines->sum('quantity'))
                ->sortKeys();

            $products = Product::query()
                ->whereKey($quantities->keys())
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $lines = [];
            foreach ($quantities as $productId => $quantity) {
                $product = $products->get($productId);

                if ($product === null || ! $product->is_active) {
                    throw ValidationException::withMessages(['items' => __('messages.product_unavailable')]);
                }

                if ($product->stock < $quantity) {
                    throw ValidationException::withMessages([
                        'items' => __('messages.insufficient_stock', ['product' => $product->name, 'stock' => $product->stock]),
                    ]);
                }

                $product->decrement('stock', $quantity);

                // Unit price in the order's currency, rounded once per unit like a price tag
                $unit = $this->converter->convert($product->price_cents, $product->currency, $currency)->amount;
                $lineTotal = $unit * $quantity;

                $lines[] = [
                    'product_id' => $product->id,
                    'product_name' => $product->name,
                    'source_currency' => $product->currency,
                    'source_unit_price_cents' => $product->price_cents,
                    'unit_price_cents' => $unit,
                    'quantity' => $quantity,
                    'line_total_cents' => $lineTotal,
                    'base_line_total_cents' => $this->converter->convert($lineTotal, $currency, $base)->amount,
                ];
            }

            $total = array_sum(array_column($lines, 'line_total_cents'));
            $toBase = $this->converter->convert($total, $currency, $base);

            $order = Order::query()->create([
                'number' => $this->nextNumber(),
                'customer_name' => $data['customer_name'],
                'customer_email' => $data['customer_email'] ?? null,
                'status' => OrderStatus::Pending,
                'total_cents' => $total,
                'currency' => $currency->code,
                'base_currency' => $base->code,
                'base_total_cents' => $toBase->amount,
                // Units of the order's currency per 1 unit of the base currency
                'exchange_rate' => (string) $this->converter->rate($base, $currency),
                'placed_by' => $actor->getKey(),
                'customer_id' => $customer?->getKey(),
            ]);

            $order->items()->createMany($lines);

            return $order->load('items');
        });
    }

    /**
     * Move an order to its next status. $onlyFrom, when given, is the status the caller saw (e.g.
     * a customer cancelling a pending order): checked under the row lock, so an order paid a
     * moment earlier is refused instead of being cancelled.
     */
    public function transition(Order $order, OrderStatus $next, ?OrderStatus $onlyFrom = null): Order
    {
        $order = DB::transaction(function () use ($order, $next, $onlyFrom) {
            $order = Order::query()->lockForUpdate()->findOrFail($order->getKey());

            if ($onlyFrom !== null && ($order->status !== $onlyFrom || $order->paid_at !== null)) {
                throw new BusinessRuleException(__('messages.order_not_cancellable'), 'order_not_cancellable', 409);
            }

            if (! $order->status->canTransitionTo($next)) {
                throw new BusinessRuleException(
                    __('messages.invalid_transition', ['from' => $order->status->value, 'to' => $next->value]),
                    'invalid_status_transition',
                    422,
                );
            }

            // Cancelling releases the reserved stock back to the catalogue
            if ($next === OrderStatus::Cancelled) {
                foreach ($order->items as $item) {
                    if ($item->product_id !== null) {
                        Product::query()->withTrashed()->whereKey($item->product_id)->increment('stock', $item->quantity);
                    }
                }
            }

            // "Mark paid" by hand (cash, bank transfer) records when, like an online payment does
            $order->update([
                'status' => $next,
                'paid_at' => $next === OrderStatus::Paid ? ($order->paid_at ?? now()) : $order->paid_at,
            ]);

            return $order;
        });

        // After the commit: closes open checkouts at the provider and flags captured money for refund
        if ($next === OrderStatus::Cancelled) {
            $this->payments->payableCancelled($order);
        } elseif ($next === OrderStatus::Paid) {
            $this->payments->voidOpenCheckouts($order);
        }

        return $order;
    }

    private function nextNumber(): string
    {
        do {
            $number = 'ORD-'.now()->format('ymd').'-'.Str::upper(Str::random(6));
        } while (Order::query()->withTrashed()->where('number', $number)->exists());

        return $number;
    }
}
