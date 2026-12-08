<?php

namespace App\Http\Resources;

use App\Models\CartItem;
use App\Services\Marketplace\Cart;
use App\Services\Marketplace\CartService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A customer's cart: its lines (each priced in its product's own currency) and the subtotal of
 * the lines that can be bought, converted into the cart's currency the way checkout will.
 *
 * @property Cart $resource
 */
class CartResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $lines = $this->resource->lines;

        return [
            'items' => $lines->map(fn (CartItem $line) => [
                'product_id' => $line->product_id,
                'quantity' => $line->quantity,
                // For sale, with enough stock for this quantity: what checkout will accept
                'is_available' => CartService::isAvailable($line),
                'line_total_cents' => $line->product->price_cents * $line->quantity,
                'currency' => $line->product->currency,
                'product' => new StorefrontProductResource($line->product),
            ])->values(),
            'count' => (int) $lines->sum('quantity'),
            'subtotal_cents' => $this->resource->subtotal,
            'currency' => $this->resource->currency->code,
            'max_lines' => CartService::MAX_LINES,
            'max_quantity' => CartService::MAX_QUANTITY,
        ];
    }
}
