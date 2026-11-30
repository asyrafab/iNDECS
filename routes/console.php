<?php

require __DIR__.'/identity-sandbox-console.php';

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('amira:prune-guidance')->daily()->withoutOverlapping();
Schedule::command('amira:prune')->dailyAt('03:00')->withoutOverlapping();
Schedule::command('airs:recover-checks')->everyMinute()->withoutOverlapping();
Schedule::command('paid-check:hand-over-expired')->everyFiveMinutes()->withoutOverlapping();
// Workshop PRC-008: bring PKMs approved with amendments back to the next OSC meetings.
Schedule::command('pkm:amendment-followups')->hourly()->withoutOverlapping();
Schedule::command('notifications:outbox')->everyMinute()->withoutOverlapping(); // KEJ-001 outbox sweeper.
Schedule::command('signing:check-certificate')->dailyAt('08:00')->withoutOverlapping(); // KEJ-001 expiry alerts.
