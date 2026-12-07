<?php

declare(strict_types=1);

namespace App\Services\Osc;

use App\Enums\Osc\MeetingRole;
use App\Enums\Osc\MeetingStatus;
use App\Enums\Osc\NadiOutcome;
use App\Models\AuditLog;
use App\Models\Osc\AgendaItem;
use App\Models\Osc\Meeting;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class HallDecision
{
    public function __construct(private readonly PublishedAgenda $agendas, private readonly NadiDecisionWriteBack $writeBack) {}

    public function mayOpenPanel(Meeting $meeting, User $actor): bool
    {
        return config('nadi.decision_rehearsal') && ($this->isChair($meeting, $actor)
            || $meeting->items()->where('presenter_id', $actor->id)->exists());
    }

    /** @return array<string, mixed>|null */
    public function status(Meeting $meeting, object $hall, User $actor, array $entry): ?array
    {
        if (! config('nadi.decision_rehearsal')) {
            return null;
        }

        [$proposal, $peraku, $decision] = $this->records($hall);

        return [
            'status' => $decision ? 'decided' : ($peraku ? 'endorsed' : 'waiting'),
            'outcome_label' => $decision ? NadiOutcome::from($decision->outcome)->label() : null,
            'can_review' => $this->isChair($meeting, $actor) || ($entry['presenter_id'] === $actor->id
                && $meeting->items()->whereKey($hall->item_id)->where('presenter_id', $actor->id)->exists()),
            'stamp' => hash('sha256', implode(':', [$meeting->status->value, $hall->presentation_revision, $proposal?->id, $peraku?->id, $decision?->id])),
        ];
    }

    /** @return array<string, mixed> */
    public function panel(Meeting $meeting, User $actor): array
    {
        abort_unless($this->mayOpenPanel($meeting, $actor), 403);
        $hall = $this->activeHall($meeting);
        [$item, $entry] = $this->activeItem($meeting, $actor, $hall);
        $presenter = $this->isPresenter($item, $entry, $actor);
        $chair = $this->isChair($meeting, $actor);
        abort_unless($presenter || $chair, 403);
        [$proposal, $peraku, $decision] = $this->records($hall);
        $open = $decision === null && $this->isOpen($meeting);

        return [
            'item' => $item->id, 'item_label' => 'Item '.$entry['position'].' · '.$entry['title'],
            'presentation_revision' => $hall->presentation_revision,
            'can_propose' => $open && $presenter, 'can_decide' => $open && $chair && $peraku !== null,
            'is_chair' => $chair, 'is_open' => $open,
            'proposal' => $proposal === null ? null : [
                'revision' => $proposal->revision, 'outcome' => $proposal->outcome,
                'text' => $proposal->proposal, 'conditions' => $proposal->conditions,
            ],
            'peraku_id' => $peraku?->id,
            'decision' => $decision === null ? null : [
                'id' => $decision->id, 'outcome_label' => NadiOutcome::from($decision->outcome)->label(),
                'text' => $decision->proposal, 'conditions' => $decision->conditions,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $command
     * @return array<string, mixed>
     */
    public function change(Meeting $meeting, User $actor, string $action, array $command): array
    {
        abort_unless($this->mayOpenPanel($meeting, $actor), 403);

        return DB::transaction(function () use ($meeting, $actor, $action, $command): array {
            $locked = Meeting::query()->lockForUpdate()->findOrFail($meeting->id);
            if ($action === 'confirm') {
                abort_unless($this->isChair($locked, $actor), 403);
                $existing = $this->decision($command['item']);
                if ($existing !== null && $existing->meeting_id === $meeting->id) {
                    abort_unless($existing->confirmed_by === $actor->id
                        && $existing->presentation_revision === (int) $command['presentation_revision']
                        && $existing->proposal_revision === (int) $command['proposal_revision']
                        && $existing->peraku_id === (int) $command['peraku_id']
                        && $existing->outcome === $command['outcome'], 409, 'Keputusan telah direkodkan.');

                    return ['decision_id' => $existing->id];
                }
            }

            abort_unless($this->isOpen($locked), 409, 'Mesyuarat telah ditutup.');
            $hall = $this->activeHall($locked);
            abort_unless($hall->item_id === $command['item'] && $hall->presentation_revision === (int) $command['presentation_revision'],
                409, 'Perkara di dewan telah berubah. Muat semula sebelum meneruskan.');
            [$item, $entry] = $this->activeItem($locked, $actor, $hall);
            abort_unless($action === 'confirm' || $this->isPresenter($item, $entry, $actor), 403);
            [$proposal, $peraku, $decision] = $this->records($hall);
            abort_if($decision !== null, 409, 'Keputusan telah direkodkan.');
            abort_unless(($proposal->revision ?? 0) === (int) $command['proposal_revision'], 409, 'Cadangan telah berubah. Semak versi terkini.');

            return match ($action) {
                'proposal' => $this->saveProposal($hall, $item, $actor, $proposal, $command),
                'peraku' => $this->endorse($hall, $item, $actor, $proposal, $peraku),
                'confirm' => $this->confirm($hall, $item, $actor, $proposal, $peraku, $command),
            };
        });
    }

    private function activeHall(Meeting $meeting): object
    {
        $hall = DB::table('core.osc_hall_states as hall')->join('core.osc_agenda_versions as agenda', 'agenda.id', '=', 'hall.agenda_version_id')
            ->where('hall.meeting_id', $meeting->id)->whereNotNull('hall.item_id')->first(['hall.*', 'agenda.version']);
        abort_if($hall === null, 409, 'Tiada perkara sedang dibentangkan.');

        return $hall;
    }

    /** @return array{AgendaItem, array<string, mixed>} */
    private function activeItem(Meeting $meeting, User $actor, object $hall): array
    {
        [$agenda, $item] = $this->agendas->item($meeting, $hall->version, $hall->item_id, $actor);

        return [$item, collect($agenda->items)->firstWhere('id', $item->id)];
    }

    private function isPresenter(AgendaItem $item, array $entry, User $actor): bool
    {
        return $item->presenter_id === $actor->id && $entry['presenter_id'] === $actor->id;
    }

    private function isChair(Meeting $meeting, User $actor): bool
    {
        return $meeting->members()->where('user_id', $actor->id)->where('role', MeetingRole::Chair->value)->exists();
    }

    private function isOpen(Meeting $meeting): bool
    {
        return in_array($meeting->status, [MeetingStatus::AgendaPublished, MeetingStatus::InProgress], true);
    }

    /** @return array{?object, ?object, ?object} */
    private function records(object $hall): array
    {
        $proposal = DB::table('core.osc_nadi_proposals')->where('agenda_item_id', $hall->item_id)
            ->where('agenda_version_id', $hall->agenda_version_id)->latest('revision')->first();
        $peraku = $proposal === null ? null : DB::table('core.osc_nadi_peraku as peraku')
            ->join('core.osc_nadi_proposals as proposal', 'proposal.id', '=', 'peraku.proposal_id')
            ->join('core.osc_agenda_items as item', 'item.id', '=', 'proposal.agenda_item_id')
            ->where('peraku.proposal_id', $proposal->id)->where('peraku.presentation_revision', $hall->presentation_revision)
            ->whereColumn('peraku.endorsed_by', 'item.presenter_id')->first(['peraku.*']);

        return [$proposal, $peraku, $this->decision($hall->item_id)];
    }

    private function decision(string $item): ?object
    {
        return ConfirmedNadiDecisions::query()
            ->join('core.osc_agenda_items as item', 'item.id', '=', 'decision.agenda_item_id')
            ->where('decision.agenda_item_id', $item)->first([
                'decision.*', 'peraku.presentation_revision', 'proposal.revision as proposal_revision',
                'proposal.outcome', 'proposal.proposal', 'proposal.conditions', 'item.meeting_id',
            ]);
    }

    private function saveProposal(object $hall, AgendaItem $item, User $actor, ?object $previous, array $command): array
    {
        $contents = ['outcome' => $command['outcome'], 'proposal' => $command['text'] ?? null, 'conditions' => $command['conditions'] ?? null];
        if ($previous && $contents === ['outcome' => $previous->outcome, 'proposal' => $previous->proposal, 'conditions' => $previous->conditions]) {
            return ['proposal_revision' => $previous->revision];
        }

        $proposals = DB::table('core.osc_nadi_proposals');
        $revision = (int) (clone $proposals)->where('agenda_item_id', $item->id)->max('revision') + 1;
        $id = $proposals->insertGetId($contents + [
            'agenda_item_id' => $item->id, 'agenda_version_id' => $hall->agenda_version_id, 'revision' => $revision,
            'saved_by' => $actor->id, 'saved_at' => now(),
        ]);
        $this->audit($item, $actor, 'osc_nadi_proposal_saved', ['proposal_id' => $id, 'revision' => $revision]);

        return ['proposal_revision' => $revision];
    }

    private function endorse(object $hall, AgendaItem $item, User $actor, ?object $proposal, ?object $peraku): array
    {
        abort_if($proposal === null, 409, 'Simpan cadangan sebelum Peraku.');
        if ($peraku !== null) {
            return ['peraku_id' => $peraku->id];
        }

        $id = DB::table('core.osc_nadi_peraku')->insertGetId([
            'proposal_id' => $proposal->id, 'presentation_revision' => $hall->presentation_revision,
            'endorsed_by' => $actor->id, 'endorsed_at' => now(),
        ]);
        $this->audit($item, $actor, 'osc_nadi_peraku', ['proposal_id' => $proposal->id, 'peraku_id' => $id, 'presentation_revision' => $hall->presentation_revision]);

        return ['peraku_id' => $id];
    }

    private function confirm(object $hall, AgendaItem $item, User $actor, ?object $proposal, ?object $peraku, array $command): array
    {
        abort_unless($proposal !== null && $peraku !== null && $peraku->id === (int) $command['peraku_id'],
            409, 'Menunggu perakuan pembentang untuk cadangan terkini.');
        abort_unless($proposal->outcome === $command['outcome'], 409, 'Pembentang perlu mengemas kini cadangan dan membuat Peraku sekali lagi.');

        $id = strtolower((string) Str::ulid());
        DB::table('core.osc_nadi_decisions')->insert([
            'id' => $id, 'agenda_item_id' => $item->id, 'peraku_id' => $peraku->id,
            'confirmed_by' => $actor->id, 'confirmed_at' => now(),
        ]);
        $this->writeBack->queue($id);
        $this->audit($item, $actor, 'osc_nadi_decision_confirmed', [
            'decision_id' => $id, 'peraku_id' => $peraku->id, 'outcome' => $proposal->outcome,
            'presentation_revision' => $hall->presentation_revision, 'agenda_version_id' => $hall->agenda_version_id,
        ]);

        return ['decision_id' => $id];
    }

    private function audit(AgendaItem $item, User $actor, string $event, array $data): void
    {
        AuditLog::query()->create([
            'auditable_type' => AgendaItem::class, 'auditable_id' => $item->id, 'event' => $event,
            'actor_id' => $actor->id, 'after_values' => $data, 'ip_address' => request()?->ip(),
        ]);
    }
}
