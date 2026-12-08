<?php

namespace App\Http\Requests\Shop;

use App\Services\Marketplace\CartService;

/**
 * A guest's cart, sent once after signing in. Unknown products are skipped by the service rather
 * than refused, so an outdated browser cart never blocks the merge.
 */
class CartMergeRequest extends CurrencyRequest
{
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'items' => ['required', 'array', 'max:'.CartService::MAX_LINES],
            'items.*.product_id' => ['required', 'integer', 'min:1'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:'.CartService::MAX_QUANTITY],
        ];
    }

    /**
     * @return list<array{product_id: int, quantity: int}>
     */
    public function lines(): array
    {
        return array_map(
            fn (array $item) => ['product_id' => (int) $item['product_id'], 'quantity' => (int) $item['quantity']],
            array_values($this->validated('items')),
        );
    }
}
