<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('fleet:alerts')->dailyAt('08:00');
Schedule::command('erp:sync-due')->everyMinute()->withoutOverlapping();
Schedule::command('gps:poll')->everyMinute()->withoutOverlapping();
Schedule::command('qsl:housekeeping replenish')->everyFifteenMinutes()->withoutOverlapping();
Schedule::command('qsl:housekeeping webhooks')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('qsl:housekeeping prune')->dailyAt('03:30');
Schedule::command('activitylog:clean')->weekly();
