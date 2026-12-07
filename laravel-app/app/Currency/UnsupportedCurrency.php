<?php

namespace App\Currency;

use App\Exceptions\BusinessRuleException;

class UnsupportedCurrency extends BusinessRuleException
{
    public function __construct(public readonly string $currency)
    {
        parent::__construct(__('messages.currency_unsupported', ['currency' => $currency]), 'currency_unsupported', 422);
    }
}
