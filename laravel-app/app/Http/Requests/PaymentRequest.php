<?php

namespace App\Http\Requests;

use App\Currency\Currency;
use Illuminate\Validation\Rule;

/**
 * Start a checkout. `currency` lets the customer pay in another supported currency
 * (converted at the current rate); omitted = the item's own currency.
 */
class PaymentRequest extends ApiRequest
{
    public function rules(): array
    {
        return [
            'currency' => ['sometimes', 'nullable', 'string', Rule::in(Currency::codes())],
        ];
    }

    public function currency(): ?string
    {
        return $this->validated('currency');
    }
}
