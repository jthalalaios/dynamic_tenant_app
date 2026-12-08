<?php

namespace App\Http\Resources;

use App\Models\Product;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A product as shoppers see it (public catalogue, carts): what it is, its price and whether it
 * can be bought. Back-office fields (active flag, creation date) stay in ProductResource.
 *
 * @mixin Product
 */
class StorefrontProductResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'sku' => $this->sku,
            'name' => $this->name,
            'description' => $this->description,
            'category' => $this->category,
            'price_cents' => $this->price_cents,
            'currency' => $this->currency,
            'stock' => $this->stock,
            'is_available' => $this->is_active && $this->stock > 0,
            'image' => MediaResource::forRelation($this, 'image'),
        ];
    }
}
