<?php

namespace App\Http\Resources;

use App\Models\Payment;
use Brick\Math\BigDecimal;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A checkout attempt. Identified by its UUID; the checkout URL is only exposed while it can
 * still be paid.
 *
 * @mixin Payment
 */
class PaymentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->uuid,
            'status' => $this->status->value,
            'provider' => $this->provider,
            'amount_cents' => $this->amount_cents,
            'currency' => $this->currency,
            'base_amount_cents' => $this->base_amount_cents,
            'base_currency' => $this->base_currency,
            // Units of `currency` per 1 unit of the item's own currency
            'exchange_rate' => (string) BigDecimal::of((string) $this->exchange_rate)->strippedOfTrailingZeros(),
            'checkout_url' => $this->isOpen() ? $this->checkout_url : null,
            'expires_at' => to_user_timezone($this->expires_at),
            'paid_at' => to_user_timezone($this->paid_at),
            'failure_code' => $this->failure_code,
            'payable' => ['type' => $this->payable_type, 'id' => $this->payable_id],
            'created_at' => to_user_timezone($this->created_at),
        ];
    }
}
