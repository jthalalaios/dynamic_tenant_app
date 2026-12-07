<?php

namespace App\Console\Commands;

use App\Currency\Currency;
use App\Currency\ExchangeRateService;
use App\Jobs\FetchExchangeRates;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

#[Signature('exchange-rates:fetch
    {--queue : Dispatch the retrying job instead of fetching now}
    {--if-missing : Only when no rates are stored yet (first boot)}')]
#[Description('Fetch the latest exchange rates against the base currency')]
class FetchExchangeRatesCommand extends Command
{
    public function handle(ExchangeRateService $rates): int
    {
        if ($this->option('if-missing') && $rates->hasRates()) {
            $this->components->info('Exchange rates already present.');

            return self::SUCCESS;
        }

        if ($this->option('queue')) {
            FetchExchangeRates::dispatch();
            $this->components->info('Exchange rate fetch queued.');

            return self::SUCCESS;
        }

        try {
            $snapshot = $rates->refresh();
        } catch (Throwable $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $this->components->info(sprintf('Stored %d rates against %s (as of %s).', count($snapshot->rates), $snapshot->base, $snapshot->asOf?->toDateTimeString() ?? 'unknown'));

        $this->table(['Currency', 'Decimals', "Per 1 {$snapshot->base}"], array_map(
            fn (Currency $c) => [$c->code, $c->decimals, $snapshot->rates[$c->code] ?? '—'],
            Currency::all(),
        ));

        return self::SUCCESS;
    }
}
