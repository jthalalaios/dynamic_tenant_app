<?php

namespace App\Http\Requests\Shop;

use App\Services\Marketplace\CartService;

/**
 * Set a product's quantity in the cart; 0 removes it.
 */
class CartItemRequest extends CurrencyRequest
{
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'quantity' => ['required', 'integer', 'min:0', 'max:'.CartService::MAX_QUANTITY],
        ];
    }

    public function quantity(): int
    {
        return (int) $this->validated('quantity');
    }
}
