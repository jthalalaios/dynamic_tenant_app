<?php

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
