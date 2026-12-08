<?php

namespace App\Http\Controllers\Api\V1\Marketplace;

use App\Currency\Currency;
use App\Enums\OrderStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\OrderResource;
use App\Http\Resources\ProductResource;
use App\Models\Order;
use App\Models\Product;
use Illuminate\Http\JsonResponse;

class DashboardController extends Controller
{
    private const LOW_STOCK_THRESHOLD = 10;

    /**
     * Shop overview. The numbers come from one aggregate query per table (not one per figure),
     * each a single pass over the workspace's rows.
     */
    public function __invoke(): JsonResponse
    {
        $startOfDay = now(user_timezone())->startOfDay()->utc();
        $revenueStatuses = array_map(fn (OrderStatus $s) => $s->value, [OrderStatus::Paid, OrderStatus::Shipped, OrderStatus::Delivered]);
        $placeholders = implode(', ', array_fill(0, count($revenueStatuses), '?'));

        $products = Product::query()
            ->toBase()
            ->selectRaw('count(*) as products')
            ->selectRaw('sum(case when is_active = ? then 1 else 0 end) as active_products', [true])
            ->selectRaw('coalesce(sum(stock), 0) as units_in_stock')
            ->selectRaw('sum(case when stock < ? then 1 else 0 end) as low_stock', [self::LOW_STOCK_THRESHOLD])
            ->first();

        $orders = Order::query()
            ->toBase()
            ->selectRaw('sum(case when created_at >= ? then 1 else 0 end) as orders_today', [$startOfDay])
            ->selectRaw('sum(case when status = ? then 1 else 0 end) as pending_orders', [OrderStatus::Pending->value])
            // Orders in every currency, added up in the base currency
            ->selectRaw("coalesce(sum(case when status in ({$placeholders}) then base_total_cents else 0 end), 0) as revenue_cents", $revenueStatuses)
            ->first();

        return response()->json([
            'data' => [
                'stats' => [
                    'products' => (int) $products->products,
                    'active_products' => (int) $products->active_products,
                    'units_in_stock' => (int) $products->units_in_stock,
                    'low_stock' => (int) $products->low_stock,
                    'orders_today' => (int) $orders->orders_today,
                    'pending_orders' => (int) $orders->pending_orders,
                    'revenue_cents' => (int) $orders->revenue_cents,
                    'revenue_currency' => Currency::base()->code,
                ],
                'low_stock' => ProductResource::collection(
                    Product::query()->with('image')->where('stock', '<', self::LOW_STOCK_THRESHOLD)->orderBy('stock')->limit(5)->get()
                ),
                'recent_orders' => OrderResource::collection(
                    Order::query()->withCount('items')->with('latestPayment')->latest()->limit(5)->get()
                ),
            ],
        ]);
    }
}
