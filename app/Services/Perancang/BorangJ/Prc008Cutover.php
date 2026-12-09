<?php

declare(strict_types=1);

namespace App\Services\Perancang\BorangJ;

use App\Enums\Osc\AgendaItemStatus;
use App\Models\AuditLog;
use App\Models\Osc\AgendaItem;
use App\Services\Perancang\PkmAmendmentFollowupService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** One-off cutover: open PRC-008 amendment follow-ups become Borang J follow-ups; agenda papers on unpublished agendas are returned. */
final class Prc008Cutover
{
    public const RETURN_REASON = 'Digantikan oleh Borang J';

    public function __construct(private readonly FollowupService $followups) {}

    /** @return array{converted: int, returned_items: int, skipped: int} */
    public function run(CarbonImmutable $today): array
    {
        $result = ['converted' => 0, 'returned_items' => 0, 'skipped' => 0];
        $ids = DB::table('perancang.pkm_amendment_followups as f')->whereIn('f.state', PkmAmendmentFollowupService::OPEN)
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('perancang.pkm_condition_followups as j')->whereColumn('j.legacy_followup_id', 'f.id'))
            ->orderBy('f.created_at')->pluck('f.id');

        foreach ($ids as $id) {
            $outcome = DB::transaction(fn () => $this->convert((string) $id, $today));
            if ($outcome === null) {
                $result['skipped']++;

                continue;
            }
            $result['converted']++;
            $result['returned_items'] += $outcome;
        }

        return $result;
    }

    /** Returns the number of agenda items returned, or null when the row was skipped. */
    private function convert(string $id, CarbonImmutable $today): ?int
    {
        $legacy = DB::table('perancang.pkm_amendment_followups')->where('id', $id)->lockForUpdate()->first();
        if ($legacy === null || ! in_array($legacy->state, PkmAmendmentFollowupService::OPEN, true)
            || DB::table('perancang.pkm_condition_followups')->where('legacy_followup_id', $id)->exists()) {
            return 0;
        }
        DB::table('core.applications')->where('id', $legacy->application_id)->lockForUpdate()->first();
        if (DB::table('perancang.pkm_condition_followups')->where('application_id', $legacy->application_id)->where('state', '<>', 'selesai')->exists()) {
            return null;
        }

        // A recommended rejection keeps no grace: its deadline is the original 115 days, so the resolver itself yields
        // disyorkan_tarik_balik and every later refresh keeps it. When those 115 days have not run out yet, yesterday stands in.
        $deadline = $legacy->state === 'disyorkan_tolak'
            ? min(FollowupDeadline::from($legacy->decided_on), $today->setTimezone('Asia/Kuala_Lumpur')->subDay()->toDateString())
            : max(FollowupDeadline::from($legacy->decided_on), $this->graceDate($today));
        $followupId = $this->followups->startFromLegacy($legacy, $deadline);
        FollowupState::refresh($followupId);
        $returned = $this->returnDraftItems($id);
        DB::table('perancang.pkm_amendment_followups')->where('id', $id)->update(['state' => 'dipindahkan', 'manual_reason' => 'Dipindahkan ke Borang J',
            'closed_at' => now(), 'closed_by' => null, 'updated_at' => now()]);

        return $returned;
    }

    /** The date of the second OSC meeting after today, else four weeks from today. */
    private function graceDate(CarbonImmutable $today): string
    {
        $from = $today->setTimezone('Asia/Kuala_Lumpur')->addDay()->startOfDay()->utc()->format('Y-m-d H:i:sP');
        $second = DB::table('core.osc_meetings')->where('scheduled_at', '>=', $from)->orderBy('scheduled_at')->offset(1)->limit(1)->value('scheduled_at');

        return $second !== null
            ? CarbonImmutable::parse($second)->setTimezone('Asia/Kuala_Lumpur')->toDateString()
            : $today->setTimezone('Asia/Kuala_Lumpur')->addDays(28)->toDateString();
    }

    private function returnDraftItems(string $legacyId): int
    {
        $count = 0;
        $itemIds = DB::table('perancang.pkm_amendment_rounds as r')->join('core.osc_agenda_items as i', 'i.id', '=', 'r.agenda_item_id')
            ->join('core.osc_meetings as m', 'm.id', '=', 'i.meeting_id')->where('r.followup_id', $legacyId)->where('m.status', 'draft')
            ->where('i.status', '<>', AgendaItemStatus::Returned->value)->pluck('i.id');
        foreach ($itemIds as $itemId) {
            $item = AgendaItem::query()->lockForUpdate()->find($itemId);
            if ($item === null || $item->status === AgendaItemStatus::Returned) {
                continue;
            }
            $before = ['status' => $item->status->value, 'position' => $item->position];
            $item->update(['status' => AgendaItemStatus::Returned, 'position' => null, 'return_reason' => self::RETURN_REASON, 'row_version' => $item->row_version + 1]);
            AuditLog::query()->create(['auditable_type' => AgendaItem::class, 'auditable_id' => $item->id, 'event' => 'osc_item_returned', 'actor_id' => null,
                'before_values' => $before, 'after_values' => ['status' => AgendaItemStatus::Returned->value, 'position' => null,
                    'return_reason' => self::RETURN_REASON, 'source' => 'borang_j_cutover'], 'ip_address' => null]);
            $count++;
        }

        return $count;
    }
}
