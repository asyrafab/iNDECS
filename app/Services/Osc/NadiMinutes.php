<?php

declare(strict_types=1);

namespace App\Services\Osc;

use App\Enums\Osc\MeetingRole;
use App\Enums\Osc\MeetingStatus;
use App\Enums\Osc\NadiOutcome;
use App\Models\AuditLog;
use App\Models\Osc\AgendaItem;
use App\Models\Osc\AgendaVersion;
use App\Models\Osc\Meeting;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class NadiMinutes
{
    public function canOpen(Meeting $meeting, User $actor): bool
    {
        return $actor->is_active && $actor->account_type === 'staff'
            && $meeting->members()->where('user_id', $actor->id)->where('role', MeetingRole::Steno->value)->exists();
    }

    public function agenda(Meeting $meeting): ?AgendaVersion
    {
        $id = DB::table('core.osc_hall_states')->where('meeting_id', $meeting->id)->value('agenda_version_id');

        return $id === null ? null : $meeting->versions()->find($id);
    }

    /** @return array<string, mixed> */
    public function entry(AgendaVersion $agenda, string $item): array
    {
        $entry = collect($agenda->items)->firstWhere('id', $item);
        abort_if($entry === null, 404);

        return $entry;
    }

    /** @return array{revision: int, discussion: ?string, actions: array, updated_at: ?CarbonImmutable} */
    public function draft(string $item): array
    {
        $row = DB::table('core.osc_nadi_minute_item_drafts')->where('agenda_item_id', $item)->first();

        return [
            'revision' => $row->revision ?? 0, 'discussion' => $row->discussion ?? null,
            'actions' => $row === null ? [] : $this->actions(json_decode($row->actions, true, flags: JSON_THROW_ON_ERROR)),
            'updated_at' => $row === null ? null : CarbonImmutable::parse($row->updated_at),
        ];
    }

    /** @return array{id: string, outcome_label: string, text: ?string, conditions: ?string, confirmed_at: string}|null */
    public function decision(Meeting $meeting, string $item): ?array
    {
        $record = ConfirmedNadiDecisions::query()
            ->join('core.osc_agenda_versions as agenda', 'agenda.id', '=', 'proposal.agenda_version_id')
            ->where('agenda.meeting_id', $meeting->id)->where('decision.agenda_item_id', $item)
            ->whereColumn('proposal.agenda_item_id', 'decision.agenda_item_id')
            ->first(['decision.id', 'decision.confirmed_at', 'proposal.outcome', 'proposal.proposal', 'proposal.conditions']);
        if ($record === null) {
            return null;
        }

        return [
            'id' => $record->id, 'outcome_label' => NadiOutcome::from($record->outcome)->label(), 'text' => $record->proposal,
            'conditions' => $record->conditions, 'confirmed_at' => OscTime::format(CarbonImmutable::parse($record->confirmed_at)),
        ];
    }

    /** @param array<string, mixed> $input */
    public function save(Meeting $meeting, User $actor, string $item, array $input): void
    {
        DB::transaction(function () use ($meeting, $actor, $item, $input): void {
            $locked = Meeting::query()->lockForUpdate()->findOrFail($meeting->id);
            abort_unless($this->canOpen($locked, $actor), 403);
            abort_if($locked->status === MeetingStatus::MinutesConfirmed, 409, 'Minit mesyuarat telah disahkan.');
            $agenda = $this->agenda($locked);
            if ($agenda === null || $agenda->id !== (int) $input['agenda_version_id']) {
                throw ValidationException::withMessages(['draft' => 'Agenda telah berubah. Muat semula draf sebelum menyimpan.']);
            }
            $this->entry($agenda, $item);
            abort_unless($locked->items()->whereKey($item)->exists(), 404);
            $previous = $this->draft($item);
            if ($previous['revision'] !== (int) $input['expected_revision']) {
                throw ValidationException::withMessages(['draft' => 'Draf telah berubah. Muat semula dan semak draf yang disimpan.']);
            }

            $discussion = $input['discussion'] ?? null;
            $actions = $this->actions($input['actions'] ?? []);
            if ($previous['revision'] > 0 && $discussion === $previous['discussion'] && $actions === $previous['actions']) {
                return;
            }

            $revision = $previous['revision'] + 1;
            DB::table('core.osc_nadi_minute_item_drafts')->updateOrInsert(['agenda_item_id' => $item], [
                'agenda_version_id' => $agenda->id, 'revision' => $revision, 'discussion' => $discussion,
                'actions' => json_encode($actions, JSON_THROW_ON_ERROR), 'updated_by' => $actor->id, 'updated_at' => now(),
            ]);
            AuditLog::query()->create([
                'auditable_type' => AgendaItem::class, 'auditable_id' => $item, 'actor_id' => $actor->id,
                'event' => 'osc_nadi_minute_draft_saved', 'before_values' => ['revision' => $previous['revision']],
                'after_values' => ['revision' => $revision, 'agenda_version_id' => $agenda->id, 'action_count' => count($actions)],
                'ip_address' => request()?->ip(),
            ]);
        });
    }

    /** @return list<array{description: string, responsible_party: ?string, due_on: ?string}> */
    private function actions(array $rows): array
    {
        return collect($rows)->filter(fn (array $action): bool => filled($action['description'] ?? null))
            ->map(fn (array $action): array => [
                'description' => $action['description'], 'responsible_party' => $action['responsible_party'] ?? null,
                'due_on' => $action['due_on'] ?? null,
            ])->values()->all();
    }
}
