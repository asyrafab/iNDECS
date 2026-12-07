<?php

declare(strict_types=1);

namespace App\Services\Osc;

use App\Enums\Osc\MeetingRole;
use App\Enums\Osc\MeetingStatus;
use App\Models\AuditLog;
use App\Models\Osc\Meeting;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class HallPresentation
{
    public function __construct(
        private readonly PublishedAgenda $agendas,
        private readonly AgendaPaperService $papers,
        private readonly NadiPdfPages $pdf,
        private readonly HallDecision $decision,
    ) {}

    public function canControl(Meeting $meeting, User $actor): bool
    {
        return OscAccess::canManage($actor) && $meeting->members()->where('user_id', $actor->id)
            ->where('role', MeetingRole::Secretary->value)->exists();
    }

    /** @return array<string, mixed> */
    public function current(Meeting $meeting, User $actor): array
    {
        abort_unless($this->agendas->canReadMeeting($meeting, $actor), 403);
        $state = DB::table('core.osc_hall_states as hall')->join('core.osc_agenda_versions as agenda', 'agenda.id', '=', 'hall.agenda_version_id')
            ->where('hall.meeting_id', $meeting->id)->first(['hall.*', 'agenda.version']);
        $visible = [];
        if ($state !== null) {
            try {
                [$agenda, $visible] = $this->agendas->open($meeting, $state->version, $actor);
            } catch (HttpExceptionInterface $exception) {
                if (! in_array($exception->getStatusCode(), [403, 404], true)) {
                    throw $exception;
                }
            }
        }
        $active = $state?->item_id !== null && in_array($state->item_id, $visible, true);

        return [
            'revision' => $state->revision ?? 0, 'version' => $state->version ?? null, 'visible_items' => $visible,
            'item' => $active ? $state->item_id : null, 'view' => $active ? $state->view : 'waiting',
            'page' => $active ? $state->page : null,
            'camera' => $active && $state->camera !== null ? json_decode($state->camera, true, flags: JSON_THROW_ON_ERROR) : null,
            'decision' => $active ? $this->decision->status($meeting, $state, $actor, collect($agenda->items)->firstWhere('id', $state->item_id)) : null,
        ];
    }

    /** @param array<string, mixed> $command */
    public function update(Meeting $meeting, User $actor, array $command): void
    {
        abort_unless($this->canControl($meeting, $actor), 403);
        $number = (int) $command['version'];
        $itemId = $command['item'] ?? null;
        $view = $command['view'];
        $page = $view === 'paper' ? (int) $command['page'] : null;
        $camera = null;
        if ($view === 'map') {
            $camera = array_map('floatval', array_intersect_key($command['camera'], array_flip(['lon', 'lat', 'zoom'])));
            if (isset($command['camera']['basemap'])) {
                $camera['basemap'] = $command['camera']['basemap'];
            }
        }

        if ($itemId === null) {
            [$agenda] = $this->agendas->open($meeting, $number, $actor);
        } else {
            [$agenda, $item, $evidence] = $this->agendas->item($meeting, $number, $itemId, $actor);
            if ($view === 'paper') {
                abort_if($evidence['paper'] === null, 422, 'Kertas kerja tidak tersedia.');
                $paper = $this->papers->publishedRecord($item, $evidence['paper']);
                abort_if($page > $this->pdf->count($paper, $actor), 422, 'Halaman kertas kerja tidak tersedia.');
            }
            abort_if($view === 'plan' && $evidence['plan'] === null, 422, 'Pelan tidak tersedia.');
        }

        DB::transaction(function () use ($meeting, $actor, $command, $agenda, $itemId, $view, $page, $camera): void {
            $locked = Meeting::query()->lockForUpdate()->findOrFail($meeting->id);
            abort_unless($this->canControl($locked, $actor), 403);
            abort_if(in_array($locked->status, [MeetingStatus::Closed, MeetingStatus::MinutesConfirmed], true), 409, 'Mesyuarat telah ditutup.');
            $previous = DB::table('core.osc_hall_states')->where('meeting_id', $meeting->id)->first();
            abort_if((int) $command['expected_revision'] !== ($previous->revision ?? 0), 409, 'Paparan dewan telah berubah.');
            if ($previous === null || $previous->agenda_version_id !== $agenda->id) {
                abort_if($itemId !== null || $previous?->item_id !== null, 409, 'Pilih agenda sebelum membentangkan perkara.');
            }
            abort_if($itemId === null && $previous?->item_id !== null, 409, 'Pembentangan telah bermula.');

            $revision = ($previous->revision ?? 0) + 1;
            $changedItem = $previous?->item_id !== $itemId;

            DB::table('core.osc_hall_states')->updateOrInsert(['meeting_id' => $meeting->id], [
                'agenda_version_id' => $agenda->id, 'item_id' => $itemId, 'revision' => $revision,
                'presentation_revision' => $itemId === null ? null : ($changedItem ? $revision : $previous->presentation_revision),
                'view' => $view, 'page' => $page, 'camera' => $camera === null ? null : json_encode($camera, JSON_THROW_ON_ERROR),
                'updated_by' => $actor->id, 'updated_at' => now(),
            ]);

            if ($previous === null || $previous->agenda_version_id !== $agenda->id || $previous->item_id !== $itemId) {
                AuditLog::query()->create([
                    'auditable_type' => Meeting::class, 'auditable_id' => $meeting->id,
                    'event' => $itemId === null ? 'osc_hall_agenda_adopted' : 'osc_hall_item_presented',
                    'actor_id' => $actor->id, 'after_values' => ['agenda_version_id' => $agenda->id, 'item_id' => $itemId],
                    'ip_address' => request()?->ip(),
                ]);
            }
        });
    }
}
