<?php

namespace App\Services\Marketplace;

use App\Currency\Currency;
use App\Models\CartItem;
use Illuminate\Database\Eloquent\Collection;

/**
 * A customer's cart as CartService::contents() priced it.
 */
final readonly class Cart
{
    /**
     * @param  Collection<int, CartItem>  $lines  with product.image loaded
     * @param  ?int  $subtotal  lines that can be bought, in $currency's minor units; null without exchange rates
     */
    public function __construct(
        public Collection $lines,
        public Currency $currency,
        public ?int $subtotal,
    ) {}
}
