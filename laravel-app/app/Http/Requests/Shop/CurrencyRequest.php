<?php

namespace App\Http\Requests\Shop;

use App\Currency\Currency;
use App\Http\Requests\ApiRequest;
use Illuminate\Validation\Rule;

/**
 * An optional `currency` (cart prices, checkout billing); omitted = the customer's own.
 */
class CurrencyRequest extends ApiRequest
{
    public function rules(): array
    {
        return [
            'currency' => ['sometimes', 'nullable', 'string', Rule::in(Currency::codes())],
        ];
    }

    public function currency(): string
    {
        return $this->validated('currency') ?? $this->user()->preferredCurrency();
    }
}
