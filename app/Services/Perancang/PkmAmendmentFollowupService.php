<?php

declare(strict_types=1);

namespace App\Services\Perancang;

use App\Models\Application;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Workshop PRC-008 (retired): Borang J replaced the amendment follow-up. Only reading remains, for rows
 * that predate the cutover (see Prc008Cutover); it no longer proposes agenda items.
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

    public const DECISIONS = ['tolak' => 'Tolak', 'tambah_masa' => 'Beri tempoh satu mesyuarat lagi', 'lulus' => 'Lulus (pindaan dipatuhi lewat)'];

    public const FINAL_PREFIX = 'Syor: Tolak — pindaan tidak dipatuhi · ';

    public const COMPLIED_PREFIX = 'Makluman: pindaan dipatuhi · ';

    public function current(Application $application): ?object
    {
        return DB::table('perancang.pkm_amendment_followups')->where('application_id', $application->id)->orderByDesc('created_at')->first();
    }

    /** @return Collection<int, object> rounds with their meeting */
    public function rounds(object $followup): Collection
    {
        return DB::table('perancang.pkm_amendment_rounds as r')->join('core.osc_meetings as m', 'm.id', '=', 'r.meeting_id')
            ->where('r.followup_id', $followup->id)->orderBy('r.round')->get(['r.*', 'm.number as meeting_number', 'm.scheduled_at']);
    }
}
