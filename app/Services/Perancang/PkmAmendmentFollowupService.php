<?php

declare(strict_types=1);

namespace App\Services\Perancang;

use App\Enums\ApplicationStage;
use App\Enums\ApplicationStatus;
use App\Enums\Osc\TablingPurpose;
use App\Models\Application;
use App\Models\AuditLog;
use App\Models\Osc\AgendaItem;
use App\Models\Osc\Meeting;
use App\Models\User;
use App\Enums\Osc\AgendaItemStatus;
use App\Services\Osc\AgendaService;
use App\Services\Osc\OscAccess;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Workshop PRC-008: a PKM approved with amendments goes back to the next OSC meeting; if the
 * applicant has not complied, to the following one as the final meeting; after its paper cutoff a
 * rejection is recommended for the committee. iNDECS never rejects by itself.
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
    ];

    public const OPEN = ['menunggu_mesyuarat', 'dalam_agenda', 'perlu_manual', 'disyorkan_tolak'];

    /** States the daily job moves on; a recommended rejection waits for the committee. */
    private const MOVING = ['menunggu_mesyuarat', 'dalam_agenda', 'perlu_manual'];

    public const DECISIONS = ['tolak' => 'Tolak', 'tambah_masa' => 'Beri tempoh satu mesyuarat lagi', 'lulus' => 'Lulus (pindaan dipatuhi lewat)'];

    public const FINAL_PREFIX = 'Syor: Tolak — pindaan tidak dipatuhi · ';

    public const COMPLIED_PREFIX = 'Makluman: pindaan dipatuhi · ';

    /** Statuses where a committee decision is still awaited. */
    private const RECORDABLE = ['submitted', 'in_review', 'awaiting_feedback', 'awaiting_decision', 'returned_for_amendment'];

    public function __construct(private readonly AgendaService $agenda) {}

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

    public function record(User $actor, Application $application, array $input): void
    {
        $data = Validator::make($input, [
            'decided_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.$this->today()],
            'meeting_number' => ['nullable', 'string', 'max:60'],
            'amendments' => ['required', 'string', 'max:5000'],
        ], [], ['decided_on' => 'tarikh keputusan', 'amendments' => 'pindaan yang diperlukan'])->validateWithBag('pindaan');
        $presenter = $application->assignee && $application->assignee->is_active ? $application->assignee : $actor;

        DB::transaction(function () use ($actor, $application, $data, $presenter): void {
            $locked = Application::query()->whereKey($application->id)->lockForUpdate()->firstOrFail();
            $status = $locked->current_status instanceof \BackedEnum ? $locked->current_status->value : (string) $locked->current_status;
            if (! in_array($status, self::RECORDABLE, true)) {
                $this->fail('amendments', 'Keputusan lulus dengan pindaan hanya boleh direkodkan bagi PKM yang belum diputuskan.');
            }
            if (DB::table('perancang.pkm_amendment_followups')->where('application_id', $application->id)->whereIn('state', self::OPEN)->exists()) {
                $this->fail('amendments', 'Keputusan lulus dengan pindaan bagi PKM ini masih dalam tindakan.');
            }
            $id = (string) Str::ulid();
            DB::table('perancang.pkm_amendment_followups')->insert(['id' => $id, 'application_id' => $application->id,
                'decided_on' => $data['decided_on'], 'meeting_number' => $data['meeting_number'] ?? null, 'amendments' => trim($data['amendments']),
                'presenter_id' => $presenter->id, 'recorded_by' => $actor->id, 'state' => 'menunggu_mesyuarat', 'created_at' => now(), 'updated_at' => now()]);
            $this->setApplication($application, ApplicationStatus::ReturnedForAmendment, ApplicationStage::CommitteeMeeting, 'pkm_amendment_recorded', $actor,
                'Lulus dengan pindaan'.(filled($data['meeting_number'] ?? null) ? ' (Bil. '.$data['meeting_number'].')' : ''));
            $this->audit($application->id, 'pkm_amendment_recorded', $actor, [], ['followup_id' => $id, 'decided_on' => $data['decided_on'],
                'meeting_number' => $data['meeting_number'] ?? null, 'amendments' => trim($data['amendments'])]);
            $this->advanceLocked($id);
        });
    }

    public function comply(User $actor, Application $application, array $input): void
    {
        $data = Validator::make($input, [
            'complied_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.$this->today()],
            'plan_reference' => ['required', 'string', 'max:160'],
        ], [], ['complied_on' => 'tarikh pindaan dipatuhi', 'plan_reference' => 'rujukan pelan pindaan'])->validateWithBag('pindaan');

        DB::transaction(function () use ($actor, $application, $data): void {
            $followup = $this->lockOpen($application, 'plan_reference');
            DB::table('perancang.pkm_amendment_followups')->where('id', $followup->id)->update(['state' => 'dipatuhi', 'complied_on' => $data['complied_on'],
                'plan_reference' => trim($data['plan_reference']), 'closed_by' => $actor->id, 'closed_at' => now(), 'updated_at' => now()]);
            $this->setApplication($application, ApplicationStatus::Approved, ApplicationStage::ApprovalIssued, 'pkm_amendment_complied', $actor,
                'Pindaan dipatuhi: '.trim($data['plan_reference']));
            // A paper still waiting on an upcoming agenda now only reports the status to the committee.
            foreach (DB::table('perancang.pkm_amendment_rounds')->where('followup_id', $followup->id)->whereNotNull('agenda_item_id')->get() as $round) {
                $meeting = Meeting::query()->find($round->meeting_id);
                $item = AgendaItem::query()->find($round->agenda_item_id);
                if ($meeting !== null && $item !== null && $item->status !== AgendaItemStatus::Returned && $meeting->scheduled_at->isFuture()) {
                    $this->retitle($meeting, $item, self::COMPLIED_PREFIX);
                }
            }
            $this->audit($application->id, 'pkm_amendment_complied', $actor, ['state' => $followup->state],
                ['complied_on' => $data['complied_on'], 'plan_reference' => trim($data['plan_reference'])]);
        });
    }

    public function decide(User $actor, Application $application, array $input): void
    {
        $data = Validator::make($input, [
            'decision' => ['required', Rule::in(array_keys(self::DECISIONS))],
            'decided_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.$this->today()],
        ], [], ['decision' => 'keputusan jawatankuasa', 'decided_on' => 'tarikh keputusan'])->validateWithBag('pindaan');

        DB::transaction(function () use ($actor, $application, $data): void {
            $followup = $this->lockOpen($application, 'decision');
            if ($followup->state !== 'disyorkan_tolak') {
                $this->fail('decision', 'Keputusan jawatankuasa direkodkan selepas penolakan disyorkan pada mesyuarat akhir.');
            }
            $common = ['committee_decision' => $data['decision'], 'committee_decided_on' => $data['decided_on'], 'updated_at' => now()];
            if ($data['decision'] === 'tambah_masa') {
                DB::table('perancang.pkm_amendment_followups')->where('id', $followup->id)->update($common + ['state' => 'dalam_agenda',
                    'max_rounds' => $followup->max_rounds + 1, 'current_round' => $followup->current_round + 1]);
            } else {
                $state = $data['decision'] === 'tolak' ? 'ditolak' : 'diluluskan';
                DB::table('perancang.pkm_amendment_followups')->where('id', $followup->id)->update($common + ['state' => $state, 'closed_by' => $actor->id, 'closed_at' => now()]);
                $data['decision'] === 'tolak'
                    ? $this->setApplication($application, ApplicationStatus::Rejected, ApplicationStage::Decision, 'pkm_amendment_committee_rejected', $actor, 'Ditolak oleh jawatankuasa: pindaan tidak dipatuhi')
                    : $this->setApplication($application, ApplicationStatus::Approved, ApplicationStage::ApprovalIssued, 'pkm_amendment_committee_approved', $actor, 'Diluluskan oleh jawatankuasa selepas pindaan');
            }
            $this->audit($application->id, 'pkm_amendment_committee_decided', $actor, ['state' => $followup->state], $data);
            if ($data['decision'] === 'tambah_masa') {
                $this->advanceLocked($followup->id);
            }
        });
    }

    /** Moves every open follow-up on (daily job). Returns how many were looked at. */
    public function advanceAll(): int
    {
        $ids = DB::table('perancang.pkm_amendment_followups')->whereIn('state', self::MOVING)->pluck('id');
        foreach ($ids as $id) {
            DB::transaction(fn () => $this->advanceLocked((string) $id));
        }

        return $ids->count();
    }

    public function advanceFor(Application $application): void
    {
        $id = DB::table('perancang.pkm_amendment_followups')->where('application_id', $application->id)->whereIn('state', self::MOVING)->value('id');
        if ($id !== null) {
            DB::transaction(fn () => $this->advanceLocked((string) $id));
        }
    }

    /** Must run inside a transaction. */
    private function advanceLocked(string $id): void
    {
        $followup = DB::table('perancang.pkm_amendment_followups')->where('id', $id)->lockForUpdate()->first();
        if ($followup === null || ! in_array($followup->state, self::MOVING, true)) {
            return;
        }
        $round = DB::table('perancang.pkm_amendment_rounds')->where('followup_id', $id)->where('round', $followup->current_round)->first();
        if ($round === null) {
            $this->propose($followup, null);

            return;
        }
        $meeting = Meeting::query()->find($round->meeting_id);
        $item = $round->agenda_item_id ? AgendaItem::query()->find($round->agenda_item_id) : null;
        $accepted = $item !== null && $item->status === AgendaItemStatus::Accepted;
        $held = $meeting !== null && $meeting->scheduled_at->isPast();
        // A paper OSC returned, never accepted before the meeting, or that disappeared is not a round
        // held: propose the same round again to a later meeting (ADR-437 review).
        if ($meeting === null || $item === null || $item->status === AgendaItemStatus::Returned || ($held && ! $accepted)) {
            DB::table('perancang.pkm_amendment_rounds')->where('id', $round->id)->delete();
            $this->propose($followup, $meeting?->scheduled_at);

            return;
        }
        if ($round->is_final) {
            if ($accepted && $meeting->paper_cutoff_at->isPast()) {
                $this->recommendRejection($followup, $round, $meeting, $item);
            }

            return;
        }
        if ($held && $accepted) {
            DB::table('perancang.pkm_amendment_followups')->where('id', $id)->update(['current_round' => $followup->current_round + 1, 'updated_at' => now()]);
            $this->propose(DB::table('perancang.pkm_amendment_followups')->where('id', $id)->first(), $meeting->scheduled_at);
        }
    }

    private function propose(object $followup, ?\DateTimeInterface $notBefore): void
    {
        $previous = DB::table('perancang.pkm_amendment_rounds as r')->join('core.osc_meetings as m', 'm.id', '=', 'r.meeting_id')
            ->where('r.followup_id', $followup->id)->max('m.scheduled_at');
        $after = collect([
            Carbon::parse($followup->decided_on, 'Asia/Kuala_Lumpur')->endOfDay(),
            $previous !== null ? Carbon::parse($previous) : null,
            $notBefore !== null ? Carbon::instance($notBefore) : null,
        ])->filter()->max()->copy()->utc()->format('Y-m-d H:i:sP');
        $final = $followup->current_round >= $followup->max_rounds;
        $application = Application::query()->findOrFail($followup->application_id);

        // A paper already tabled for this PKM (for example by hand) is linked, not duplicated.
        $linked = DB::table('perancang.pkm_amendment_rounds')->whereNotNull('agenda_item_id')->pluck('agenda_item_id');
        $existing = AgendaItem::query()->where('application_id', $application->id)->where('status', '!=', AgendaItemStatus::Returned->value)
            ->whereNotIn('id', $linked)
            ->whereHas('meeting', fn ($meeting) => $meeting->whereIn('status', ['draft', 'agenda_published'])->where('scheduled_at', '>', $after)
                ->when($final, fn ($query) => $query->where('paper_cutoff_at', '>', now()->utc()->format('Y-m-d H:i:sP'))))
            ->with('meeting')->get()->sortBy(fn (AgendaItem $item) => $item->meeting->scheduled_at)->first();
        if ($existing !== null) {
            $this->addRound($followup, $existing->meeting, $existing, $final, null, 'linked');

            return;
        }

        $meeting = Meeting::query()->whereIn('status', ['draft', 'agenda_published'])->where('scheduled_at', '>', $after)
            ->where('proposal_cutoff_at', '>', now()->utc()->format('Y-m-d H:i:sP'))
            // The final round needs time for papers before the cutoff, or it would be recommended for rejection at once.
            ->when($final, fn ($query) => $query->where('paper_cutoff_at', '>', now()->utc()->format('Y-m-d H:i:sP')))
            ->orderBy('scheduled_at')->first();
        if ($meeting === null) {
            $this->setState($followup->id, 'menunggu_mesyuarat', null);

            return;
        }
        $presenter = User::query()->find($followup->presenter_id);
        $actor = $this->proposer($followup, $application);
        if ($actor === null || $presenter === null || ! $presenter->is_active) {
            $this->setState($followup->id, 'perlu_manual', 'Tiada pegawai aktif yang boleh mencadangkan agenda OSC atau membentangkan kertas ini.');

            return;
        }
        try {
            $item = DB::transaction(fn () => $this->agenda->proposeLinked($meeting, $application, TablingPurpose::Pindaan, $presenter, $actor));
        } catch (Throwable $exception) {
            $reason = $exception instanceof ValidationException ? collect($exception->errors())->flatten()->first() : 'Cadangan agenda OSC tidak dapat dibuat secara automatik.';
            $this->setState($followup->id, 'perlu_manual', (string) $reason);

            return;
        }
        $this->addRound($followup, $meeting, $item, $final, $actor, 'proposed');
    }

    private function addRound(object $followup, Meeting $meeting, AgendaItem $item, bool $final, ?User $actor, string $how): void
    {
        DB::table('perancang.pkm_amendment_rounds')->insert(['followup_id' => $followup->id, 'round' => $followup->current_round,
            'meeting_id' => $meeting->id, 'agenda_item_id' => $item->id, 'is_final' => $final, 'created_at' => now(), 'updated_at' => now()]);
        $this->setState($followup->id, 'dalam_agenda', null);
        $this->audit($followup->application_id, 'pkm_amendment_'.$how, $actor, [], ['round' => $followup->current_round, 'meeting_id' => $meeting->id,
            'agenda_item_id' => $item->id, 'final' => $final, 'trigger' => app()->runningInConsole() ? 'jadual' : 'tindakan pegawai']);
    }

    /** The recording officer, else the presenter, else the PKM's PIC: the first who may still propose OSC papers. */
    private function proposer(object $followup, Application $application): ?User
    {
        foreach (array_unique(array_filter([$followup->recorded_by, $followup->presenter_id, $application->assigned_to])) as $id) {
            $user = User::query()->find($id);
            if ($user !== null && $user->is_active && $user->account_type === 'staff'
                && (OscAccess::canManage($user) || $user->canPerformOsc('osc.agenda.propose', (string) $application->responsible_department_id))) {
                return $user;
            }
        }

        return null;
    }

    private function recommendRejection(object $followup, object $round, Meeting $meeting, AgendaItem $item): void
    {
        $this->setState($followup->id, 'disyorkan_tolak', null);
        $this->retitle($meeting, $item, self::FINAL_PREFIX);
        $this->audit($followup->application_id, 'pkm_amendment_rejection_recommended', null, [], ['round' => $round->round, 'agenda_item_id' => $round->agenda_item_id]);
    }

    /** Prefixes an agenda title while the agenda can still change (never on a meeting in progress or closed). */
    private function retitle(Meeting $meeting, AgendaItem $item, string $prefix): void
    {
        $status = $meeting->status instanceof \BackedEnum ? $meeting->status->value : (string) $meeting->status;
        if (! in_array($status, ['draft', 'agenda_published'], true) || str_starts_with($item->title, $prefix)) {
            return;
        }
        $title = $item->title;
        foreach ([self::FINAL_PREFIX, self::COMPLIED_PREFIX] as $known) {
            if (str_starts_with($title, $known)) {
                $title = substr($title, strlen($known));
            }
        }
        DB::table('core.osc_agenda_items')->where('id', $item->id)->update(['title' => Str::limit($prefix.$title, 255, ''),
            'row_version' => $item->row_version + 1, 'updated_at' => now()]);
        AuditLog::query()->create(['auditable_type' => AgendaItem::class, 'auditable_id' => $item->id, 'event' => 'osc_item_retitled',
            'before_values' => ['title' => $item->title], 'after_values' => ['title' => Str::limit($prefix.$title, 255, ''), 'source' => 'pkm_amendment_followup']]);
    }

    private function lockOpen(Application $application, string $field): object
    {
        return DB::table('perancang.pkm_amendment_followups')->where('application_id', $application->id)->whereIn('state', self::OPEN)->lockForUpdate()->first()
            ?? $this->fail($field, 'Tiada keputusan lulus dengan pindaan yang masih dalam tindakan bagi PKM ini.');
    }

    private function setState(string $id, string $state, ?string $reason): void
    {
        DB::table('perancang.pkm_amendment_followups')->where('id', $id)->update(['state' => $state, 'manual_reason' => $reason, 'updated_at' => now()]);
    }

    /** Status changes always write a stage history row (AGENTS.md). */
    private function setApplication(Application $application, ApplicationStatus $status, ApplicationStage $stage, string $action, User $actor, string $remarks): void
    {
        $locked = Application::query()->lockForUpdate()->findOrFail($application->id);
        $previousStage = $locked->current_stage;
        $previousStatus = $locked->current_status;
        $locked->forceFill(['current_status' => $status, 'current_stage' => $stage, 'row_version' => $locked->row_version + 1])->save();
        $locked->stageHistory()->create(['previous_stage' => $previousStage, 'new_stage' => $stage, 'previous_status' => $previousStatus,
            'new_status' => $status, 'action' => $action, 'actor_id' => $actor->id, 'remarks' => $remarks]);
    }

    private function today(): string
    {
        return now('Asia/Kuala_Lumpur')->toDateString();
    }

    private function audit(string $id, string $event, ?User $actor, array $before, array $after): void
    {
        AuditLog::query()->create(['auditable_type' => Application::class, 'auditable_id' => $id, 'event' => $event, 'actor_id' => $actor?->id,
            'before_values' => $before, 'after_values' => $after, 'ip_address' => request()?->ip()]);
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message])->errorBag('pindaan');
    }
}
