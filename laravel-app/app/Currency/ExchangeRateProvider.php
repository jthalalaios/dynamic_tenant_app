<?php

namespace App\Currency;

interface ExchangeRateProvider
{
    /**
     * Latest rates against $base. `fetchedAt` is left null: the repository stamps it on save.
     *
     * @throws ExchangeRateFetchFailed
     */
    public function latest(string $base): RatesSnapshot;

    /**
     * Short identifier stored with the rates (e.g. "exchangerate-api").
     */
    public function name(): string;
}
