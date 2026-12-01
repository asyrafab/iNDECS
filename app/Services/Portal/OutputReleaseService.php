<?php

declare(strict_types=1);

namespace App\Services\Portal;

use App\Models\ApplicantDraft;
use App\Models\AuditLog;
use App\Models\IssuedLetter;
use App\Models\OutputRelease;
use App\Models\PaidCheckJourney;
use App\Models\User;
use App\Notifications\Portal\OutputReleased;
use App\Services\NotificationOutboxService;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * PRC-001 Part 2: the holding party (the PSP on the draft) releases an issued letter and its signed plans to the
 * other party. Final: there is no undo. The developer's other route is a certified copy at the MBSP counter.
 */
final class OutputReleaseService
{
    public function __construct(private readonly DraftAccess $access, private readonly NotificationOutboxService $outbox) {}

    public function release(User $actor, ApplicantDraft $draft, string $letterId): OutputRelease
    {
        abort_unless($this->access->can($actor, $draft, 'view'), 404);
        $release = DB::transaction(function () use ($actor, $draft, $letterId): OutputRelease {
            $applicationId = PaidCheckJourney::query()->where('draft_id', $draft->id)->value('application_id');
            abort_if($applicationId === null, 404);
            $letter = IssuedLetter::query()->where('application_id', $applicationId)->where('state', 'issued')->lockForUpdate()->findOrFail($letterId);
            abort_unless($this->access->holdsOutputs($actor, $draft), 403, 'Hanya pemegang kelulusan boleh melepaskannya.');
            $other = $this->access->otherPartyId($draft);
            abort_if($other === null, 409, 'Tiada pihak lain untuk dilepaskan.');
            abort_if(OutputRelease::query()->where('issued_letter_id', $letter->id)->where('released_to_company_id', $other)->exists(),
                409, 'Kelulusan ini telah dilepaskan.');
            $release = new OutputRelease;
            $release->forceFill(['issued_letter_id' => $letter->id, 'released_to_company_id' => $other, 'released_by' => $actor->id,
                'released_at' => now()])->save();
            AuditLog::query()->create(['auditable_type' => IssuedLetter::class, 'auditable_id' => $letter->id, 'actor_id' => $actor->id,
                'event' => 'output_released', 'after_values' => ['release_id' => $release->id, 'company_id' => $other, 'draft_id' => $draft->id],
                'ip_address' => request()?->ip()]);
            foreach ($this->access->companyPeople($draft, $other) as $person) {
                $this->outbox->queue((int) $person->id, OutputReleased::class, ['releaseId' => $release->id, 'draftId' => $draft->id]);
            }

            return $release;
        });
        try {
            $this->outbox->sendDue();
        } catch (Throwable $e) {
            report($e); // the scheduled sweeper retries
        }

        return $release;
    }
}
