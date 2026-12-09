<?php

declare(strict_types=1);

namespace App\Services\Osc;

use App\Models\Application;
use App\Models\AuditLog;
use App\Models\Osc\AgendaItem;
use App\Models\Osc\AgendaVersion;
use App\Models\Osc\ApplicationDecisionReceipt;
use App\Models\Osc\Meeting;
use App\Services\Perancang\BorangJ\FollowupService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

final class NadiDecisionWriteBack
{
    public function queue(string $decisionId): void
    {
        $this->deliveries()->insertOrIgnore(['decision_id' => $decisionId, 'status' => 'pending', 'available_at' => now()]);
    }

    public function runDue(): void
    {
        $ids = $this->deliveries()->where('status', 'pending')->where('available_at', '<=', now())
            ->orderBy('available_at')->orderBy('decision_id')->limit(100)->pluck('decision_id');
        foreach ($ids as $id) {
            $this->deliver($id);
        }
    }

    public function retry(string $decisionId): ?string
    {
        if (! DB::table('core.osc_nadi_decisions')->where('id', $decisionId)->exists()) {
            return null;
        }
        $this->queue($decisionId);
        $this->deliveries()->where('decision_id', $decisionId)->where('status', '<>', 'acknowledged')
            ->update(['status' => 'pending', 'available_at' => now()]);
        $this->deliver($decisionId);

        return $this->deliveries()->where('decision_id', $decisionId)->value('status');
    }

    public function deliver(string $decisionId): void
    {
        try {
            DB::transaction(function () use ($decisionId): void {
                $row = $this->deliveries()->where('decision_id', $decisionId)->where('status', 'pending')
                    ->where('available_at', '<=', now())->lock('FOR UPDATE SKIP LOCKED')->first();
                if ($row === null) {
                    return;
                }

                $this->consume($row);
            });
        } catch (Throwable $failure) {
            // The chair's decision is already committed. This transaction can be retried independently.
            report($failure);
            try {
                $this->deliveries()->where('decision_id', $decisionId)->where('status', 'pending')->where('available_at', '<=', now())
                    ->increment('attempts', 1, ['issue' => 'retry_scheduled', 'available_at' => now()->addMinute()]);
            } catch (Throwable $retryFailure) {
                report($retryFailure);
            }
        }
    }

    /** @return list<array<string, mixed>> */
    public function forAdoptedAgenda(Meeting $meeting): array
    {
        $agendaId = DB::table('core.osc_hall_states')->where('meeting_id', $meeting->id)->value('agenda_version_id');
        $agenda = $agendaId === null ? null : AgendaVersion::query()->where('meeting_id', $meeting->id)->find($agendaId);
        if ($agenda === null) {
            return [];
        }

        $rows = DB::table('core.osc_nadi_decisions as decision')
            ->leftJoin('core.osc_nadi_decision_deliveries as delivery', 'delivery.decision_id', '=', 'decision.id')
            ->whereIn('decision.agenda_item_id', array_column($agenda->items, 'id'))
            ->get(['decision.id', 'decision.agenda_item_id', 'delivery.status', 'delivery.issue', 'delivery.acknowledged_at'])
            ->keyBy('agenda_item_id');

        return collect($agenda->items)->filter(fn (array $item): bool => $rows->has($item['id']))
            ->map(function (array $item) use ($rows): array {
                $row = $rows->get($item['id']);

                return [
                    'item' => $item['id'], 'item_label' => 'Item '.$item['position'].' · '.$item['title'],
                    'decision_id' => $row->id, 'status' => $row->status ?? 'not_queued',
                    'label' => match ($row->status) {
                        'acknowledged' => 'Disahkan oleh iNDECS',
                        'pending' => $row->issue === 'retry_scheduled' ? 'Menunggu percubaan semula iNDECS' : 'Menunggu pengesahan iNDECS',
                        'not_linked' => 'Kertas tanpa pautan permohonan',
                        'unsupported' => 'Jenis permohonan di luar rintis PKM',
                        'needs_review' => 'Perlu semakan penghantaran iNDECS',
                        default => 'Rekod terdahulu belum dihantar',
                    },
                    'detail' => match ($row->issue) {
                        'application_link_changed' => 'Pautan permohonan berbeza daripada agenda diterbitkan.',
                        'invalid_publication' => 'Padanan keputusan dan agenda perlu disemak.',
                        'application_missing' => 'Permohonan tidak ditemui.',
                        'receipt_conflict' => 'Butiran bercanggah dengan rekod penerimaan.',
                        default => null,
                    },
                    'acknowledged_at' => $row->acknowledged_at ? OscTime::format(CarbonImmutable::parse($row->acknowledged_at)) : null,
                ];
            })->values()->all();
    }

    private function consume(object $delivery): void
    {
        $source = ConfirmedNadiDecisions::query()
            ->where('decision.id', $delivery->decision_id)->first([
                'decision.*', 'proposal.agenda_item_id as proposal_item_id', 'proposal.agenda_version_id',
                'proposal.outcome', 'proposal.proposal', 'proposal.conditions',
            ]);
        $agenda = $source === null ? null : AgendaVersion::find($source->agenda_version_id);
        $item = $source === null ? null : AgendaItem::query()->lock('FOR UPDATE NOWAIT')->find($source->agenda_item_id);
        $entry = $agenda === null || $item === null ? null : collect($agenda->items)->firstWhere('id', $item->id);
        if ($entry === null || $source->proposal_item_id !== $item->id || $agenda->meeting_id !== $item->meeting_id
            || ($agenda->evidence_manifest['schema_version'] ?? null) !== 1 || ! isset($agenda->evidence_manifest['items'][$item->id])) {
            $this->finish($delivery, 'needs_review', 'invalid_publication');

            return;
        }

        $applicationId = $entry['application_id'] ?? null;
        if ($applicationId !== $item->application_id) {
            $this->finish($delivery, 'needs_review', 'application_link_changed');

            return;
        }
        if ($applicationId === null) {
            $this->finish($delivery, 'not_linked');

            return;
        }
        $application = Application::query()->lock('FOR UPDATE NOWAIT')->find($applicationId);
        if ($application === null) {
            $this->finish($delivery, 'needs_review', 'application_missing');

            return;
        }
        if ($application->application_type_id !== 'PKM' || $item->application_type_id !== 'PKM') {
            $this->finish($delivery, 'unsupported');

            return;
        }

        $receipt = ApplicationDecisionReceipt::query()->whereKey($source->id)->orWhere('agenda_item_id', $item->id)->first();
        $confirmedAt = CarbonImmutable::parse($source->confirmed_at);
        $record = [
            'application_id' => $applicationId, 'agenda_item_id' => $item->id, 'agenda_version_id' => $agenda->id,
            'outcome' => $source->outcome, 'proposal' => $source->proposal, 'conditions' => $source->conditions,
            'confirmed_by' => $source->confirmed_by,
        ];
        if ($receipt !== null && ($receipt->decision_id !== $source->id
            || array_replace($record, array_intersect_key($receipt->getRawOriginal(), $record)) !== $record
            || ! $receipt->confirmed_at->equalTo($confirmedAt))) {
            $this->finish($delivery, 'needs_review', 'receipt_conflict');

            return;
        }

        if ($receipt === null) {
            $receipt = new ApplicationDecisionReceipt;
            $receipt->forceFill($record + [
                'decision_id' => $source->id, 'meeting_number' => $agenda->meeting()->value('number'),
                'agenda_version' => $agenda->version, 'item_position' => $entry['position'],
                'confirmed_at' => $confirmedAt, 'acknowledged_at' => now(),
            ]);
            if (! $receipt->save()) {
                throw new RuntimeException('Rekod penerimaan keputusan NADI tidak dapat disimpan.');
            }
            AuditLog::query()->create([
                'auditable_type' => Application::class, 'auditable_id' => $applicationId,
                'event' => 'osc_nadi_decision_acknowledged',
                'after_values' => ['decision_id' => $source->id, 'agenda_item_id' => $item->id, 'confirmed_by' => $source->confirmed_by],
            ]);
            app(FollowupService::class)->startFromReceipt($receipt);
        }

        $this->finish($delivery, 'acknowledged', acknowledgedAt: $receipt->acknowledged_at);
    }

    private function finish(object $delivery, string $status, ?string $issue = null, ?CarbonImmutable $acknowledgedAt = null): void
    {
        $this->deliveries()->where('decision_id', $delivery->decision_id)->update([
            'status' => $status, 'issue' => $issue, 'acknowledged_at' => $acknowledgedAt, 'attempts' => $delivery->attempts + 1,
        ]);
    }

    private function deliveries(): Builder
    {
        return DB::table('core.osc_nadi_decision_deliveries');
    }
}
