<?php

declare(strict_types=1);

namespace App\Services\Osc;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class ConfirmedNadiDecisions
{
    public static function query(): Builder
    {
        return DB::table('core.osc_nadi_decisions as decision')
            ->join('core.osc_nadi_peraku as peraku', 'peraku.id', '=', 'decision.peraku_id')
            ->join('core.osc_nadi_proposals as proposal', 'proposal.id', '=', 'peraku.proposal_id');
    }
}
