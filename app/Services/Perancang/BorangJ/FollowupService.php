<?php

declare(strict_types=1);

namespace App\Services\Perancang\BorangJ;

use App\Enums\ApplicationStage;
use App\Enums\ApplicationStatus;
use App\Models\Application;
use App\Models\AuditLog;
use App\Models\Osc\ApplicationDecisionReceipt;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Borang J: follow-up of conditional PKM decisions (replaces the PRC-008 amendment follow-up). */
final class FollowupService
{
    public const OPEN_STATES = ['menunggu_maklumbalas', 'sedia_diperaku', 'disyorkan_tarik_balik', 'menunggu_keputusan'];

    /** Statuses where a committee decision is still awaited (same as PRC-008). */
    private const RECORDABLE = ['submitted', 'in_review', 'awaiting_feedback', 'awaiting_decision', 'returned_for_amendment'];

    private const OPEN_MESSAGE = 'Tindakan susulan Borang J bagi PKM ini masih terbuka.';

    public function __construct(private readonly PartySuggester $parties) {}

    public function current(Application $application): ?object
    {
        return DB::table('perancang.pkm_condition_followups')->where('application_id', $application->id)->orderByDesc('created_at')->orderByDesc('id')->first();
    }

    /**
     * Starts the follow-up for a confirmed NADI decision. Returns its id, or null when the decision is not a
     * conditional PKM approval. Replays return the existing id; an open follow-up from another decision is
     * returned untouched so the NADI write-back never fails.
     */
    public function startFromReceipt(ApplicationDecisionReceipt $receipt): ?string
    {
        $outcome = $receipt->outcome instanceof \BackedEnum ? $receipt->outcome->value : (string) $receipt->outcome;
        if ($outcome !== 'approved_with_conditions') {
            return null;
        }
        $application = Application::query()->find($receipt->application_id);
        if ($application === null || $application->application_type_id !== 'PKM') {
            return null;
        }

        return DB::transaction(function () use ($receipt, $application): string {
            Application::query()->whereKey($application->id)->lockForUpdate()->firstOrFail();
            $existing = DB::table('perancang.pkm_condition_followups')->where('decision_id', $receipt->decision_id)->value('id');
            if ($existing !== null) {
                return (string) $existing;
            }
            $open = DB::table('perancang.pkm_condition_followups')->where('application_id', $application->id)->whereIn('state', self::OPEN_STATES)->value('id');
            if ($open !== null) {
                return (string) $open;
            }

            $text = trim((string) $receipt->conditions);
            $meetingOn = $receipt->confirmed_at->setTimezone('Asia/Kuala_Lumpur')->toDateString();
            $id = $this->insert($application, $text, [
                'decision_id' => $receipt->decision_id, 'source' => 'nadi', 'source_meeting_number' => $receipt->meeting_number,
                'source_meeting_on' => $meetingOn, 'agenda_number' => (string) $receipt->item_position, 'recorded_by' => $receipt->confirmed_by,
            ]);
            $this->setApplication($application, $receipt->confirmed_by, 'Lulus bersyarat (NADI)'.(filled($receipt->meeting_number) ? ' · '.$receipt->meeting_number : ''));
            $this->audit($application->id, $receipt->confirmed_by, ['followup_id' => $id, 'source' => 'nadi', 'decision_id' => $receipt->decision_id,
                'source_meeting_on' => $meetingOn, 'deadline_on' => FollowupDeadline::from($meetingOn)]);
            FollowupState::refresh($id);

            return $id;
        });
    }

    public function startManual(User $actor, Application $application, array $input): string
    {
        $data = Validator::make($input, [
            'source_meeting_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.now('Asia/Kuala_Lumpur')->toDateString()],
            'source_meeting_number' => ['nullable', 'string', 'max:60'],
            'agenda_number' => ['nullable', 'string', 'max:20'],
            'decision_text' => ['required', 'string', 'max:20000'],
        ], [], ['source_meeting_on' => 'tarikh mesyuarat', 'source_meeting_number' => 'nombor mesyuarat', 'agenda_number' => 'nombor agenda',
            'decision_text' => 'keputusan jawatankuasa'])->validateWithBag('borangj');

        return DB::transaction(function () use ($actor, $application, $data): string {
            $locked = Application::query()->whereKey($application->id)->lockForUpdate()->firstOrFail();
            $status = $locked->current_status instanceof \BackedEnum ? $locked->current_status->value : (string) $locked->current_status;
            if (! in_array($status, self::RECORDABLE, true)) {
                $this->fail('decision_text', 'Tindakan susulan Borang J hanya boleh dimulakan bagi PKM yang belum diputuskan.');
            }
            if (DB::table('perancang.pkm_condition_followups')->where('application_id', $application->id)->whereIn('state', self::OPEN_STATES)->exists()) {
                $this->fail('decision_text', self::OPEN_MESSAGE);
            }

            $id = $this->insert($application, trim($data['decision_text']), [
                'decision_id' => null, 'source' => 'manual', 'source_meeting_number' => $data['source_meeting_number'] ?? null,
                'source_meeting_on' => $data['source_meeting_on'], 'agenda_number' => $data['agenda_number'] ?? null, 'recorded_by' => $actor->id,
            ]);
            $this->setApplication($application, $actor->id, 'Lulus bersyarat (direkod secara manual)'
                .(filled($data['source_meeting_number'] ?? null) ? ' · '.$data['source_meeting_number'] : ''));
            $this->audit($application->id, $actor->id, ['followup_id' => $id, 'source' => 'manual', 'source_meeting_on' => $data['source_meeting_on'],
                'deadline_on' => FollowupDeadline::from($data['source_meeting_on'])]);
            FollowupState::refresh($id);

            return $id;
        });
    }

    /** Must run inside a transaction: a follow-up row, its one item and the suggested parties. */
    private function insert(Application $application, string $text, array $source): string
    {
        $id = (string) Str::ulid();
        DB::table('perancang.pkm_condition_followups')->insert($source + ['id' => $id, 'application_id' => $application->id, 'decision_text' => $text,
            'deadline_on' => FollowupDeadline::from($source['source_meeting_on']), 'state' => 'menunggu_maklumbalas',
            'created_at' => now(), 'updated_at' => now()]);
        $itemId = DB::table('perancang.pkm_condition_items')->insertGetId(['followup_id' => $id, 'position' => 1, 'text' => $text,
            'status' => 'belum', 'created_at' => now(), 'updated_at' => now()]);
        foreach ($this->parties->suggest($text) as $party) {
            DB::table('perancang.pkm_condition_item_parties')->insertOrIgnore(['item_id' => $itemId, 'party_type' => $party['party_type'], 'party_code' => $party['party_code']]);
        }

        return $id;
    }

    /** Status changes always write a stage history row (AGENTS.md). */
    private function setApplication(Application $application, int $actorId, string $remarks): void
    {
        $locked = Application::query()->lockForUpdate()->findOrFail($application->id);
        $previousStage = $locked->current_stage;
        $previousStatus = $locked->current_status;
        $locked->forceFill(['current_status' => ApplicationStatus::ReturnedForAmendment, 'current_stage' => ApplicationStage::CommitteeMeeting,
            'row_version' => $locked->row_version + 1])->save();
        $locked->stageHistory()->create(['previous_stage' => $previousStage, 'new_stage' => ApplicationStage::CommitteeMeeting, 'previous_status' => $previousStatus,
            'new_status' => ApplicationStatus::ReturnedForAmendment, 'action' => 'borang_j_started', 'actor_id' => $actorId, 'remarks' => $remarks]);
    }

    private function audit(string $applicationId, int $actorId, array $after): void
    {
        AuditLog::query()->create(['auditable_type' => Application::class, 'auditable_id' => $applicationId, 'event' => 'borang_j_started',
            'actor_id' => $actorId, 'before_values' => [], 'after_values' => $after, 'ip_address' => request()?->ip()]);
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message])->errorBag('borangj');
    }
}
