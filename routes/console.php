<?php

require __DIR__.'/identity-sandbox-console.php';

use App\Services\Osc\NadiDecisionWriteBack;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('osc:nadi-deliver-decisions {--decision=}', function (NadiDecisionWriteBack $writeBack): int {
    $id = $this->option('decision');
    if ($id === null) {
        $writeBack->runDue();

        return 0;
    }

    $status = $writeBack->retry($id);
    if ($status === null) {
        $this->error('Keputusan NADI tidak ditemui.');

        return 1;
    }
    $this->info($status);

    return $status === 'acknowledged' ? 0 : 1;
})->purpose('Deliver or retry confirmed NADI decisions for iNDECS');

Schedule::command('amira:prune-guidance')->daily()->withoutOverlapping();
Schedule::command('amira:prune')->dailyAt('03:00')->withoutOverlapping();
Schedule::command('airs:recover-checks')->everyMinute()->withoutOverlapping();
Schedule::command('paid-check:hand-over-expired')->everyFiveMinutes()->withoutOverlapping();
// Workshop PRC-008: bring PKMs approved with amendments back to the next OSC meetings.
Schedule::command('pkm:amendment-followups')->hourly()->withoutOverlapping();
Schedule::command('notifications:outbox')->everyMinute()->withoutOverlapping(); // KEJ-001 outbox sweeper.
Schedule::command('osc:nadi-deliver-decisions')->everyMinute()->withoutOverlapping();
Schedule::command('signing:check-certificate')->dailyAt('08:00')->withoutOverlapping(); // KEJ-001 expiry alerts.
