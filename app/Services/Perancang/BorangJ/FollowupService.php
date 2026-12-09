<?php

declare(strict_types=1);

namespace App\Services\Perancang\BorangJ;

use App\Enums\ApplicationStage;
use App\Enums\ApplicationStatus;
use App\Models\Application;
use App\Models\AuditLog;
use App\Models\Osc\ApplicationDecisionReceipt;
use App\Models\User;
use App\Services\Osc\OscPhase6AgencyClearancesService;
use App\Services\Perancang\PkmAmendmentFollowupService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Borang J: follow-up of conditional PKM decisions (replaces the PRC-008 amendment follow-up). */
final class FollowupService
{
    public const OPEN_STATES = ['menunggu_maklumbalas', 'sedia_diperaku', 'disyorkan_tarik_balik', 'menunggu_keputusan'];

    public const STATE_LABELS = [
        'menunggu_maklumbalas' => 'Menunggu maklum balas',
        'sedia_diperaku' => 'Sedia diperaku',
        'disyorkan_tarik_balik' => 'Disyorkan tarik balik',
        'menunggu_keputusan' => 'Menunggu keputusan JK OSC',
        'selesai' => 'Selesai',
    ];

    public const ITEM_STATUS_LABELS = ['belum' => 'Belum dipatuhi', 'dipatuhi' => 'Dipatuhi', 'tidak_berkaitan' => 'Tidak berkaitan'];

    public const RECOMMENDATION_LABELS = ['belum' => 'Belum disyorkan', 'lulus' => 'Lulus', 'tolak' => 'Tolak', 'tangguh' => 'Tangguh'];

    public const DECISION_LABELS = [
        'lulus' => 'Lulus', 'tolak' => 'Tolak', 'tarik_balik' => 'Tarik balik', 'tambah_masa' => 'Tambah masa',
        'tangguh' => 'Tangguh', 'rujuk_spc' => 'Rujuk SPC', 'rujuk_jpn' => 'Rujuk JPN',
    ];

    public const CLOSED_REASON_LABELS = [
        'lulus' => 'Diluluskan oleh jawatankuasa', 'tolak' => 'Ditolak oleh jawatankuasa',
        'tarik_balik' => 'Ditarik balik oleh jawatankuasa', 'ditarik_pemaju' => 'Ditarik balik oleh pemaju',
    ];

    /** Statuses where a committee decision is still awaited (same as PRC-008); a follow-up can only start then. */
    public const RECORDABLE = ['submitted', 'in_review', 'awaiting_feedback', 'awaiting_decision', 'returned_for_amendment'];

    private const DECISIONS = ['lulus', 'tolak', 'tarik_balik', 'tambah_masa', 'tangguh', 'rujuk_spc', 'rujuk_jpn'];

    private const OPEN_MESSAGE = 'Tindakan susulan Borang J bagi PKM ini masih terbuka.';

    private const PRC008_OPEN_MESSAGE = 'PKM ini masih mempunyai tindakan susulan PRC-008 yang belum dipindahkan ke Borang J. Jalankan pemindahan dahulu.';

    /** Item text when a NADI or PRC-008 decision carried no condition text. */
    public const NO_CONDITION_TEXT = 'Syarat tidak dinyatakan dalam keputusan.';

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
            $locked = Application::query()->whereKey($application->id)->lockForUpdate()->firstOrFail();
            $existing = DB::table('perancang.pkm_condition_followups')->where('decision_id', $receipt->decision_id)->value('id');
            if ($existing !== null) {
                return (string) $existing;
            }
            $open = DB::table('perancang.pkm_condition_followups')->where('application_id', $application->id)->whereIn('state', self::OPEN_STATES)->value('id');
            if ($open !== null) {
                $this->auditEvent('borang_j_receipt_not_attached', $application->id, $receipt->confirmed_by, [],
                    ['decision_id' => $receipt->decision_id, 'followup_id' => (string) $open]);

                return (string) $open;
            }

            $text = trim((string) $receipt->conditions);
            $meetingOn = $receipt->confirmed_at->setTimezone('Asia/Kuala_Lumpur')->toDateString();
            $id = $this->insert($application, $text, [
                'decision_id' => $receipt->decision_id, 'source' => 'nadi', 'source_meeting_number' => $receipt->meeting_number,
                'source_meeting_on' => $meetingOn, 'agenda_number' => (string) $receipt->item_position, 'recorded_by' => $receipt->confirmed_by,
            ]);
            $status = $locked->current_status instanceof \BackedEnum ? $locked->current_status->value : (string) $locked->current_status;
            $after = ['followup_id' => $id, 'source' => 'nadi', 'decision_id' => $receipt->decision_id,
                'source_meeting_on' => $meetingOn, 'deadline_on' => FollowupDeadline::from($meetingOn)];
            if (in_array($status, self::RECORDABLE, true)) {
                $this->setApplication($application, $receipt->confirmed_by, ApplicationStatus::ReturnedForAmendment, ApplicationStage::CommitteeMeeting, 'borang_j_started', 'Lulus bersyarat (NADI)'.(filled($receipt->meeting_number) ? ' · '.$receipt->meeting_number : ''));
            } else {
                // Already decided elsewhere: the follow-up is still kept, but the NADI write-back never reopens the application.
                $after['status_unchanged'] = true;
            }
            $this->audit($application->id, $receipt->confirmed_by, $after);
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
            if (DB::table('perancang.pkm_amendment_followups')->where('application_id', $application->id)->whereIn('state', PkmAmendmentFollowupService::OPEN)->exists()) {
                $this->fail('decision_text', self::PRC008_OPEN_MESSAGE);
            }

            $id = $this->insert($application, trim($data['decision_text']), [
                'decision_id' => null, 'source' => 'manual', 'source_meeting_number' => $data['source_meeting_number'] ?? null,
                'source_meeting_on' => $data['source_meeting_on'], 'agenda_number' => $data['agenda_number'] ?? null, 'recorded_by' => $actor->id,
            ]);
            $this->setApplication($application, $actor->id, ApplicationStatus::ReturnedForAmendment, ApplicationStage::CommitteeMeeting, 'borang_j_started', 'Lulus bersyarat (direkod secara manual)'
                .(filled($data['source_meeting_number'] ?? null) ? ' · '.$data['source_meeting_number'] : ''));
            $this->audit($application->id, $actor->id, ['followup_id' => $id, 'source' => 'manual', 'source_meeting_on' => $data['source_meeting_on'],
                'deadline_on' => FollowupDeadline::from($data['source_meeting_on'])]);
            FollowupState::refresh($id);

            return $id;
        });
    }

    /**
     * PRC-008 cutover: a Borang J follow-up for an open PRC-008 row, without an actor and with a given deadline.
     * Must run inside a transaction. The application status is left as it is.
     */
    public function startFromLegacy(object $legacy, string $deadlineOn): string
    {
        $application = Application::query()->findOrFail($legacy->application_id);
        $id = $this->insert($application, trim((string) $legacy->amendments), [
            'decision_id' => null, 'source' => 'manual', 'source_meeting_number' => $legacy->meeting_number,
            'source_meeting_on' => $legacy->decided_on, 'agenda_number' => null, 'recorded_by' => null,
            'legacy_followup_id' => $legacy->id, 'deadline_on' => $deadlineOn,
        ]);
        AuditLog::query()->create(['auditable_type' => Application::class, 'auditable_id' => $application->id, 'event' => 'borang_j_started',
            'actor_id' => null, 'before_values' => [], 'after_values' => ['followup_id' => $id, 'source' => 'manual', 'legacy_followup_id' => $legacy->id,
                'source_meeting_on' => $legacy->decided_on, 'deadline_on' => $deadlineOn], 'ip_address' => null]);

        return $id;
    }

    /** @return Collection<int, object> the follow-up's items in order, each with its parties */
    public function items(object $followup): Collection
    {
        $items = DB::table('perancang.pkm_condition_items')->where('followup_id', $followup->id)->orderBy('position')->get();
        $parties = DB::table('perancang.pkm_condition_item_parties')->whereIn('item_id', $items->pluck('id'))->orderBy('id')->get()->groupBy('item_id');

        return $items->each(fn ($item) => $item->parties = $parties->get($item->id, collect())->values());
    }

    /** @return Collection<int, object> committee decisions recorded on the follow-up, newest first */
    public function decisions(object $followup): Collection
    {
        return DB::table('perancang.pkm_condition_decisions')->where('followup_id', $followup->id)->orderByDesc('decided_on')->orderByDesc('id')->get();
    }

    /** @return array<string, array{label: string, guidance: string}> */
    public function issueTypes(): array
    {
        return config('perancang_c1_issue_types', []);
    }

    /** Replaces the condition items of the open follow-up. Items keep their status only when the text at that position is unchanged. */
    public function replaceItems(User $actor, Application $application, array $items): void
    {
        $agencies = array_keys(OscPhase6AgencyClearancesService::AGENCIES);
        $departments = DB::table('core.departments')->pluck('id')->map(fn ($id) => (string) $id)->all();
        $validator = Validator::make(['items' => $items], [
            'items' => ['required', 'array', 'min:1'],
            'items.*.label' => ['nullable', 'string', 'max:30'],
            'items.*.text' => ['required', 'string', 'max:5000'],
            'items.*.parties' => ['nullable', 'array'],
            'items.*.parties.*.party_type' => ['required', 'in:department,agency,pemaju'],
            'items.*.parties.*.party_code' => ['required', 'string', 'max:20'],
        ], [], ['items' => 'syarat', 'items.*.text' => 'teks syarat', 'items.*.label' => 'label syarat',
            'items.*.parties.*.party_code' => 'pihak bertanggungjawab', 'items.*.parties.*.party_type' => 'jenis pihak']);
        $validator->after(function ($validator) use ($items, $agencies, $departments): void {
            foreach ($items as $i => $item) {
                foreach ((array) ($item['parties'] ?? []) as $j => $party) {
                    $type = $party['party_type'] ?? null;
                    $code = (string) ($party['party_code'] ?? '');
                    $known = match ($type) {
                        'agency' => in_array($code, $agencies, true),
                        'department' => in_array($code, $departments, true),
                        'pemaju' => $code === 'PEMAJU',
                        default => true, // the party_type rule reports it
                    };
                    if (! $known) {
                        $validator->errors()->add("items.$i.parties.$j.party_code", 'Pihak bertanggungjawab tidak sah.');
                    }
                }
            }
        });
        $validator->validateWithBag('borangj');
        $items = array_values($items);

        DB::transaction(function () use ($actor, $application, $items): void {
            $followup = $this->lockOpen($application);
            $existing = DB::table('perancang.pkm_condition_items')->where('followup_id', $followup->id)->orderBy('position')->get()->keyBy('position');
            $before = $existing->map(fn ($row) => ['text' => $row->text, 'status' => $row->status])->values()->all();

            foreach ($items as $index => $item) {
                $position = $index + 1;
                $text = trim((string) $item['text']);
                $label = filled($item['label'] ?? null) ? trim((string) $item['label']) : null;
                $row = $existing->get($position);
                if ($row === null) {
                    $itemId = DB::table('perancang.pkm_condition_items')->insertGetId(['followup_id' => $followup->id, 'position' => $position, 'label' => $label,
                        'text' => $text, 'status' => 'belum', 'created_at' => now(), 'updated_at' => now()]);
                } else {
                    $itemId = $row->id;
                    $changed = trim((string) $row->text) !== $text;
                    DB::table('perancang.pkm_condition_items')->where('id', $itemId)->update(['label' => $label, 'text' => $text, 'updated_at' => now()]
                        + ($changed ? ['status' => 'belum', 'marked_by' => null, 'marked_at' => null] : []));
                }
                DB::table('perancang.pkm_condition_item_parties')->where('item_id', $itemId)->delete();
                foreach ((array) ($item['parties'] ?? []) as $party) {
                    DB::table('perancang.pkm_condition_item_parties')->insertOrIgnore(['item_id' => $itemId, 'party_type' => $party['party_type'], 'party_code' => $party['party_code']]);
                }
            }
            $surplus = $existing->filter(fn ($row, $position) => $position > count($items))->pluck('id');
            if ($surplus->isNotEmpty()) {
                DB::table('perancang.pkm_condition_item_parties')->whereIn('item_id', $surplus)->delete();
                DB::table('perancang.pkm_condition_items')->whereIn('id', $surplus)->delete();
            }

            FollowupState::refresh($followup->id);
            $after = DB::table('perancang.pkm_condition_items')->where('followup_id', $followup->id)->orderBy('position')->get(['text', 'status'])
                ->map(fn ($row) => ['text' => $row->text, 'status' => $row->status])->all();
            $this->auditEvent('borang_j_items_replaced', $application->id, $actor->id, ['items' => $before], ['followup_id' => $followup->id, 'items' => $after]);
        });
    }

    public function markItem(User $actor, Application $application, int $itemId, string $status): void
    {
        if (! in_array($status, ['belum', 'dipatuhi', 'tidak_berkaitan'], true)) {
            $this->fail('status', 'Status syarat tidak sah.');
        }

        DB::transaction(function () use ($actor, $application, $itemId, $status): void {
            $followup = $this->lockOpen($application);
            $item = DB::table('perancang.pkm_condition_items')->where('id', $itemId)->where('followup_id', $followup->id)->lockForUpdate()->first();
            if ($item === null) {
                $this->fail('item', 'Syarat ini bukan sebahagian daripada tindakan susulan Borang J semasa.');
            }
            DB::table('perancang.pkm_condition_items')->where('id', $itemId)->update(['status' => $status, 'marked_by' => $actor->id, 'marked_at' => now(), 'updated_at' => now()]);
            FollowupState::refresh($followup->id);
            $this->auditEvent('borang_j_item_marked', $application->id, $actor->id, ['item_id' => $itemId, 'status' => $item->status],
                ['followup_id' => $followup->id, 'item_id' => $itemId, 'status' => $status]);
        });
    }

    /** Perancang's note, recommendation and issue category. */
    public function updateAssessment(User $actor, Application $application, array $input): void
    {
        $data = Validator::make($input, [
            'perancang_note' => ['nullable', 'string', 'max:10000'],
            'recommendation' => ['required', 'in:belum,lulus,tolak,tangguh'],
            'issue_type' => ['nullable', 'string', 'in:'.implode(',', array_keys($this->issueTypes()))],
        ], [], ['perancang_note' => 'catatan Perancang', 'recommendation' => 'syor', 'issue_type' => 'kategori isu'])->validateWithBag('borangj');

        DB::transaction(function () use ($actor, $application, $data): void {
            $followup = $this->lockOpen($application);
            $values = ['perancang_note' => filled($data['perancang_note'] ?? null) ? trim($data['perancang_note']) : null,
                'recommendation' => $data['recommendation'], 'issue_type' => $data['issue_type'] ?? null];
            DB::table('perancang.pkm_condition_followups')->where('id', $followup->id)->update($values + ['updated_at' => now()]);
            $this->auditEvent('borang_j_assessed', $application->id, $actor->id,
                ['perancang_note' => $followup->perancang_note, 'recommendation' => $followup->recommendation, 'issue_type' => $followup->issue_type],
                $values + ['followup_id' => $followup->id]);
        });
    }

    /**
     * Records the OSC committee's decision on the open follow-up. iNDECS never decides: lulus, tolak and tarik_balik
     * close it and move the application; the other decisions move the deadline or pause the overdue flag.
     */
    public function recordDecision(User $actor, Application $application, array $input): void
    {
        $data = Validator::make($input, [
            'decision' => ['required', 'in:'.implode(',', self::DECISIONS)],
            'decided_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.$this->today()],
            'meeting_number' => ['nullable', 'string', 'max:60'],
            'new_deadline_on' => ['nullable', 'required_if:decision,tambah_masa', 'date_format:Y-m-d', 'after:decided_on'],
            'note' => ['nullable', 'string', 'max:10000'],
        ], [], ['decision' => 'keputusan jawatankuasa', 'decided_on' => 'tarikh keputusan', 'meeting_number' => 'nombor mesyuarat',
            'new_deadline_on' => 'tarikh akhir baharu', 'note' => 'catatan'])->validateWithBag('borangj');
        $decision = $data['decision'];
        $newDeadline = $decision === 'tambah_masa' ? $data['new_deadline_on'] : null;

        DB::transaction(function () use ($actor, $application, $data, $decision, $newDeadline): void {
            $followup = $this->lockOpen($application);
            DB::table('perancang.pkm_condition_decisions')->insert(['followup_id' => $followup->id, 'decision' => $decision, 'decided_on' => $data['decided_on'],
                'meeting_number' => $data['meeting_number'] ?? null, 'new_deadline_on' => $newDeadline,
                'note' => filled($data['note'] ?? null) ? trim($data['note']) : null, 'recorded_by' => $actor->id, 'created_at' => now(), 'updated_at' => now()]);

            $closing = [
                'lulus' => [ApplicationStatus::Approved, ApplicationStage::ApprovalIssued, 'borang_j_committee_approved', 'Diluluskan oleh jawatankuasa'],
                'tolak' => [ApplicationStatus::Rejected, ApplicationStage::Decision, 'borang_j_committee_rejected', 'Ditolak oleh jawatankuasa'],
                'tarik_balik' => [ApplicationStatus::Withdrawn, ApplicationStage::Decision, 'borang_j_committee_withdrawn', 'Ditarik balik oleh jawatankuasa'],
            ][$decision] ?? null;
            $after = ['followup_id' => $followup->id, 'decision' => $decision, 'decided_on' => $data['decided_on'],
                'meeting_number' => $data['meeting_number'] ?? null, 'new_deadline_on' => $newDeadline];
            if ($closing !== null) {
                $this->close($followup->id, $actor, $decision);
                $this->setApplication($application, $actor->id, $closing[0], $closing[1], $closing[2],
                    $closing[3].(filled($data['meeting_number'] ?? null) ? ' · '.$data['meeting_number'] : ''));
            } elseif ($decision === 'tambah_masa') {
                DB::table('perancang.pkm_condition_followups')->where('id', $followup->id)
                    ->update(['deadline_on' => $newDeadline, 'paused_after_on' => null, 'updated_at' => now()]);
            } else {
                // Paused until the first OSC meeting after the decision day, scheduled or not (FollowupState::paused).
                $after['paused_after_on'] = $data['decided_on'];
                DB::table('perancang.pkm_condition_followups')->where('id', $followup->id)
                    ->update(['paused_after_on' => $data['decided_on'], 'updated_at' => now()]);
            }

            $after['state'] = FollowupState::refresh($followup->id);
            $this->auditEvent('borang_j_committee_decided', $application->id, $actor->id,
                ['state' => $followup->state, 'deadline_on' => $followup->deadline_on, 'paused_after_on' => $followup->paused_after_on], $after);
        });
    }

    /** The developer withdrew the application by letter: closes the follow-up and withdraws the application. */
    public function recordDeveloperWithdrawal(User $actor, Application $application, array $input): void
    {
        $data = Validator::make($input, [
            'letter_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.$this->today()],
            'letter_reference' => ['required', 'string', 'max:160'],
        ], [], ['letter_on' => 'tarikh surat pemaju', 'letter_reference' => 'rujukan surat pemaju'])->validateWithBag('borangj');

        DB::transaction(function () use ($actor, $application, $data): void {
            $followup = $this->lockOpen($application);
            $reference = trim($data['letter_reference']);
            $this->close($followup->id, $actor, 'ditarik_pemaju');
            $this->setApplication($application, $actor->id, ApplicationStatus::Withdrawn, ApplicationStage::Decision, 'borang_j_developer_withdrawn',
                'Ditarik balik oleh pemaju: '.$reference);
            $this->auditEvent('borang_j_developer_withdrawn', $application->id, $actor->id, ['state' => $followup->state],
                ['followup_id' => $followup->id, 'letter_on' => $data['letter_on'], 'letter_reference' => $reference]);
        });
    }

    /** Re-evaluates the flag of every open follow-up (hourly job). Returns how many were looked at. */
    public function refreshAll(): int
    {
        $ids = DB::table('perancang.pkm_condition_followups')->whereIn('state', self::OPEN_STATES)->pluck('id');
        foreach ($ids as $id) {
            FollowupState::refresh((string) $id);
        }

        return $ids->count();
    }

    /** Locks the application and returns its current follow-up, refusing when there is none or it is closed. Must run inside a transaction. */
    private function lockOpen(Application $application): object
    {
        Application::query()->whereKey($application->id)->lockForUpdate()->firstOrFail();
        $followup = $this->current($application);
        if ($followup === null) {
            $this->fail('followup', 'Tiada tindakan susulan Borang J bagi PKM ini.');
        }
        if ($followup->state === 'selesai') {
            $this->fail('followup', 'Tindakan susulan Borang J ini telah selesai dan tidak boleh diubah.');
        }

        return $followup;
    }

    private function auditEvent(string $event, string $applicationId, int $actorId, array $before, array $after): void
    {
        AuditLog::query()->create(['auditable_type' => Application::class, 'auditable_id' => $applicationId, 'event' => $event,
            'actor_id' => $actorId, 'before_values' => $before, 'after_values' => $after, 'ip_address' => request()?->ip()]);
    }

    /** Must run inside a transaction: a follow-up row, its one item and the suggested parties. */
    private function insert(Application $application, string $text, array $source): string
    {
        $id = (string) Str::ulid();
        DB::table('perancang.pkm_condition_followups')->insert($source + ['id' => $id, 'application_id' => $application->id, 'decision_text' => $text,
            'deadline_on' => FollowupDeadline::from($source['source_meeting_on']), 'state' => 'menunggu_maklumbalas',
            'created_at' => now(), 'updated_at' => now()]);
        $itemId = DB::table('perancang.pkm_condition_items')->insertGetId(['followup_id' => $id, 'position' => 1, 'text' => $text !== '' ? $text : self::NO_CONDITION_TEXT,
            'status' => 'belum', 'created_at' => now(), 'updated_at' => now()]);
        foreach ($this->parties->suggest($text) as $party) {
            DB::table('perancang.pkm_condition_item_parties')->insertOrIgnore(['item_id' => $itemId, 'party_type' => $party['party_type'], 'party_code' => $party['party_code']]);
        }

        return $id;
    }

    /** Status changes always write a stage history row (AGENTS.md). */
    private function setApplication(Application $application, int $actorId, ApplicationStatus $status, ApplicationStage $stage, string $action, string $remarks): void
    {
        $locked = Application::query()->lockForUpdate()->findOrFail($application->id);
        $previousStage = $locked->current_stage;
        $previousStatus = $locked->current_status;
        $locked->forceFill(['current_status' => $status, 'current_stage' => $stage, 'row_version' => $locked->row_version + 1])->save();
        $locked->stageHistory()->create(['previous_stage' => $previousStage, 'new_stage' => $stage, 'previous_status' => $previousStatus,
            'new_status' => $status, 'action' => $action, 'actor_id' => $actorId, 'remarks' => $remarks]);
    }

    private function close(string $followupId, User $actor, string $reason): void
    {
        DB::table('perancang.pkm_condition_followups')->where('id', $followupId)->update(['state' => 'selesai', 'closed_reason' => $reason,
            'closed_by' => $actor->id, 'closed_at' => now(), 'paused_after_on' => null, 'updated_at' => now()]);
    }

    private function today(): string
    {
        return now('Asia/Kuala_Lumpur')->toDateString();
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
