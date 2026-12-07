<?php

namespace App\Currency;

use App\Exceptions\BusinessRuleException;

/**
 * No rate was ever fetched for a conversion that needs it (or, when the optional
 * currency.exchange_rates.max_age_hours limit is set, the last known one is older than it).
 */
class ExchangeRateUnavailable extends BusinessRuleException
{
    public function __construct(string $from, string $to)
    {
        parent::__construct(__('messages.exchange_rate_unavailable', ['from' => $from, 'to' => $to]), 'exchange_rate_unavailable', 503);
    }
}
