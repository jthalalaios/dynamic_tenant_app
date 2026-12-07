<?php

namespace App\Http\Controllers\Api\V1;

use App\Currency\Currency;
use App\Currency\ExchangeRateRepository;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

/**
 * Public: the latest rates of the supported currencies against the base currency, used by
 * frontends to show approximate amounts in the viewer's currency. Charges never rely on
 * them: the API converts with its own rates when an order or a checkout is created.
 *
 * When fetching fails the last known rates are served, with `stale` set once they are
 * older than currency.exchange_rates.stale_after_hours.
 */
class ExchangeRateController extends Controller
{
    public function __invoke(ExchangeRateRepository $repository): JsonResponse
    {
        $snapshot = $repository->latest();
        $staleAfter = (int) config('currency.exchange_rates.stale_after_hours', 48);

        return response()->json([
            'base' => $snapshot->base,
            'rates' => array_intersect_key($snapshot->rates, array_flip(Currency::codes())),
            'as_of' => $snapshot->asOf?->toIso8601String(),
            'fetched_at' => $snapshot->fetchedAt?->toIso8601String(),
            'stale' => $snapshot->isEmpty() || $snapshot->isStale($staleAfter),
        ])->setPublic()->setMaxAge(300);
    }
}
