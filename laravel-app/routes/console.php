<?php

use App\Jobs\FetchExchangeRates;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// onOneServer: with several scheduler replicas (or a rollout overlapping two pods) each task
// still runs once; the lock lives in the shared cache store (Redis)
Schedule::command('presence:close-stale')->everyFiveMinutes()->withoutOverlapping()->onOneServer();
Schedule::command('passport:purge')->daily()->onOneServer();

// Exchange rates against the base currency (EUR). Failed fetches retry on the queue after
// 1 minute, 1 hour, 2 hours, then daily (config/currency.php), see App\Jobs\FetchExchangeRates
Schedule::job(new FetchExchangeRates)->hourly()->onOneServer()->name('exchange-rates:fetch');

// Images nothing references any more (replaced avatars, deleted members), after the grace period
Schedule::command('media:prune')->hourly()->withoutOverlapping()->onOneServer();
