<?php

namespace App\Console\Commands;

use App\Services\Perancang\PkmAmendmentFollowupService;
use Illuminate\Console\Command;

/** Workshop PRC-008: moves "Lulus dengan pindaan" follow-ups on to the next OSC meetings. */
final class AdvancePkmAmendmentFollowups extends Command
{
    protected $signature = 'pkm:amendment-followups';

    protected $description = 'Propose PKMs approved with amendments to the next OSC meetings and recommend rejection after the final one';

    public function handle(PkmAmendmentFollowupService $followups): int
    {
        $this->info($followups->advanceAll().' tindakan susulan lulus dengan pindaan disemak.');

        return self::SUCCESS;
    }
}
