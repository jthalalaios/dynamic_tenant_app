<?php

namespace App\Http\Controllers\Api\V1\Marketplace;

use App\Enums\OrderStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\PaymentRequest;
use App\Http\Resources\OrderResource;
use App\Http\Resources\PaymentResource;
use App\Models\Order;
use App\Models\User;
use App\Payments\PaymentService;
use App\Services\Marketplace\OrderService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The signed-in customer's own orders (shop.cart): the ones they bought through the cart, never
 * anyone else's. Another customer's order answers 404, like one that does not exist.
 */
class MyOrderController extends Controller
{
    /** Customers come back here from the card checkout */
    private const RETURN_PATH = '/market/my-orders';

    public function __construct(private readonly OrderService $orders) {}

    /**
     * Newest first; `status` filters.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $orders = Order::query()
            ->where('customer_id', $request->user()->id)
            ->withCount('items')
            ->with(['items', 'latestPayment'])
            ->when($request->enum('status', OrderStatus::class), fn ($q, OrderStatus $s) => $q->where('status', $s))
            ->orderByDesc('id')
            ->paginate($this->perPage($request));

        return OrderResource::collection($orders);
    }

    public function show(Request $request, Order $order): OrderResource
    {
        $this->ensureOwn($order, $request->user());

        return new OrderResource($order->load(['items', 'latestPayment']));
    }

    /**
     * Pay a pending order by card (hosted checkout), optionally in another currency.
     */
    public function pay(PaymentRequest $request, Order $order, PaymentService $payments): JsonResponse
    {
        $this->ensureOwn($order, $request->user());

        $payment = $payments->checkout($order, $request->user(), $request->currency(), self::RETURN_PATH);

        return (new PaymentResource($payment))->response()->setStatusCode(
            $payment->wasRecentlyCreated ? Response::HTTP_CREATED : Response::HTTP_OK
        );
    }

    /**
     * Cancel an order that is still pending (not paid yet): its stock goes back on sale and any
     * open card checkout is closed.
     */
    public function cancel(Request $request, Order $order): OrderResource
    {
        $this->ensureOwn($order, $request->user());

        $order = $this->orders->transition($order, OrderStatus::Cancelled, onlyFrom: OrderStatus::Pending);

        return new OrderResource($order->load(['items', 'latestPayment']));
    }

    private function ensureOwn(Order $order, User $user): void
    {
        if ($order->customer_id !== $user->id) {
            throw new NotFoundHttpException(__('messages.not_found'), (new ModelNotFoundException)->setModel(Order::class, [$order->id]));
        }
    }
}
