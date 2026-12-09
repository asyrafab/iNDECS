<?php

declare(strict_types=1);

namespace App\Services\Perancang;

use App\Models\Application;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Workshop PRC-008 (retired): Borang J replaced the amendment follow-up, and its page section and dashboard
 * panel now read Borang J. What remains: the open states for the cutover of rows that predate it (Prc008Cutover)
 * and a read-only history of the old rows and their rounds on the PKM page.
 */
final class PkmAmendmentFollowupService
{
    public const STATES = [
        'menunggu_mesyuarat' => 'Menunggu mesyuarat OSC dijadualkan',
        'dalam_agenda' => 'Dalam agenda mesyuarat OSC',
        'perlu_manual' => 'Perlu dicadangkan secara manual',
        'disyorkan_tolak' => 'Disyorkan tolak',
        'dipatuhi' => 'Pindaan dipatuhi',
        'ditolak' => 'Ditolak oleh jawatankuasa',
        'diluluskan' => 'Diluluskan oleh jawatankuasa',
        'dipindahkan' => 'Dipindahkan ke Borang J',
    ];

    public const OPEN = ['menunggu_mesyuarat', 'dalam_agenda', 'perlu_manual', 'disyorkan_tolak'];

    /** @return Collection<int, object> the application's PRC-008 rows, newest first, each with its rounds (meeting number and date) */
    public function history(Application $application): Collection
    {
        $rows = DB::table('perancang.pkm_amendment_followups')->where('application_id', $application->id)
            ->orderByDesc('decided_on')->orderByDesc('created_at')->get();
        if ($rows->isEmpty()) {
            return $rows;
        }
        // Rounds keep plain meeting references, so a meeting that no longer exists still leaves its round listed.
        $rounds = DB::table('perancang.pkm_amendment_rounds as r')->leftJoin('core.osc_meetings as m', 'm.id', '=', 'r.meeting_id')
            ->whereIn('r.followup_id', $rows->pluck('id'))->orderBy('r.round')
            ->get(['r.followup_id', 'r.round', 'r.is_final', 'm.number as meeting_number', 'm.scheduled_at'])->groupBy('followup_id');

        return $rows->each(fn ($row) => $row->rounds = $rounds->get($row->id, collect())->values());
    }
}
