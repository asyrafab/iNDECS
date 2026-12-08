<?php

namespace App\Console\Commands;

use App\Services\Perancang\BorangJ\FollowupService;
use Illuminate\Console\Command;

/** Borang J: refreshes the flag of open condition follow-ups. Never withdraws or rejects; only a recorded committee decision does. */
final class RefreshBorangJFollowups extends Command
{
    protected $signature = 'pkm:borang-j';

    protected $description = 'Refresh the state of open Borang J condition follow-ups (recommend withdrawal when overdue)';

    public function handle(FollowupService $followups): int
    {
        $this->info($followups->refreshAll().' tindakan susulan Borang J disemak.');

        return self::SUCCESS;
    }
}
