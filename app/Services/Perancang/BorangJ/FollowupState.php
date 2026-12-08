<?php

declare(strict_types=1);

namespace App\Services\Perancang\BorangJ;

use App\Models\Application;
use App\Models\AuditLog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Borang J: the state of a condition follow-up follows from its items, deadline and any pause. */
final class FollowupState
{
    private const MET = ['dipatuhi', 'tidak_berkaitan'];

    public static function resolve(object $followup, Collection $items, ?CarbonImmutable $today = null): string
    {
        if (in_array($followup->state, ['selesai', 'menunggu_keputusan'], true)) {
            return $followup->state;
        }
        if ($items->isNotEmpty() && $items->every(fn ($item) => in_array($item->status, self::MET, true))) {
            return 'sedia_diperaku';
        }
        $todayOn = ($today ?? CarbonImmutable::now('Asia/Kuala_Lumpur'))->toDateString();
        if (substr((string) $followup->deadline_on, 0, 10) < $todayOn && ! self::paused($followup, $todayOn)) {
            return 'disyorkan_tarik_balik';
        }

        return 'menunggu_maklumbalas';
    }

    /** Locks the follow-up, resolves its state and stores it when it changed. System runs have no actor. */
    public static function refresh(string $followupId): string
    {
        return DB::transaction(function () use ($followupId): string {
            $followup = DB::table('perancang.pkm_condition_followups')->where('id', $followupId)->lockForUpdate()->firstOrFail();
            $items = DB::table('perancang.pkm_condition_items')->where('followup_id', $followupId)->get(['status']);
            $state = self::resolve($followup, $items);
            if ($state !== $followup->state) {
                DB::table('perancang.pkm_condition_followups')->where('id', $followupId)->update(['state' => $state, 'updated_at' => now()]);
                AuditLog::query()->create(['auditable_type' => Application::class, 'auditable_id' => $followup->application_id,
                    'event' => 'borang_j_state_changed', 'actor_id' => auth()->id(),
                    'before_values' => ['state' => $followup->state], 'after_values' => ['state' => $state, 'followup_id' => $followupId],
                    'ip_address' => request()?->ip()]);
            }

            return $state;
        });
    }

    private static function paused(object $followup, string $todayOn): bool
    {
        if ($followup->paused_until_meeting_id === null) {
            return false;
        }
        $at = DB::table('core.osc_meetings')->where('id', $followup->paused_until_meeting_id)->value('scheduled_at');

        return $at !== null && Carbon::parse($at)->setTimezone('Asia/Kuala_Lumpur')->toDateString() >= $todayOn;
    }
}
