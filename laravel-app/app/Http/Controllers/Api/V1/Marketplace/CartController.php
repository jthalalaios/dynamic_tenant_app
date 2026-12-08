<?php

namespace App\Http\Controllers\Api\V1\Marketplace;

use App\Http\Controllers\Controller;
use App\Http\Requests\Shop\CartItemRequest;
use App\Http\Requests\Shop\CartMergeRequest;
use App\Http\Requests\Shop\CurrencyRequest;
use App\Http\Resources\CartResource;
use App\Http\Resources\OrderResource;
use App\Models\Product;
use App\Services\Marketplace\CartService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

/**
 * The signed-in customer's own cart (shop.cart). Every write answers with the whole cart, so the
 * client never needs a second request to show it. `currency` (optional, on every call) prices
 * the subtotal; omitted = the customer's display currency.
 */
class CartController extends Controller
{
    public function __construct(private readonly CartService $cart) {}

    public function show(CurrencyRequest $request): CartResource
    {
        return $this->respond($request);
    }

    public function update(CartItemRequest $request, Product $product): CartResource
    {
        $this->cart->setQuantity($request->user(), $product, $request->quantity());

        return $this->respond($request);
    }

    public function destroyItem(CurrencyRequest $request, Product $product): CartResource
    {
        $this->cart->remove($request->user(), $product);

        return $this->respond($request);
    }

    public function destroy(CurrencyRequest $request): CartResource
    {
        $this->cart->clear($request->user());

        return $this->respond($request);
    }

    /**
     * Add the cart a guest built in the browser (sent once, right after signing in).
     */
    public function merge(CartMergeRequest $request): CartResource
    {
        $this->cart->merge($request->user(), $request->lines());

        return $this->respond($request);
    }

    /**
     * Place an order from the cart, billed in `currency`, and empty the cart.
     */
    public function checkout(CurrencyRequest $request): JsonResponse
    {
        $order = $this->cart->checkout($request->user(), $request->currency());

        return (new OrderResource($order->load(['items', 'latestPayment'])))->response()->setStatusCode(Response::HTTP_CREATED);
    }

    private function respond(CurrencyRequest $request): CartResource
    {
        return new CartResource($this->cart->contents($request->user(), $request->currency()));
    }
}
