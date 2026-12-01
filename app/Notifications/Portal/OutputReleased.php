<?php

declare(strict_types=1);

namespace App\Notifications\Portal;

use App\Models\ApplicantDraft;
use App\Models\Company;
use App\Models\OutputRelease;
use App\Services\Portal\DraftAccess;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** PRC-001 Part 2: tells the other party that the holding party released the approval letter and signed plans. */
final class OutputReleased extends Notification
{
    public function __construct(public int $releaseId, public string $draftId) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $release = OutputRelease::query()->with('letter')->findOrFail($this->releaseId);
        $draft = ApplicantDraft::query()->findOrFail($this->draftId);
        $holder = Company::query()->whereKey(app(DraftAccess::class)->holdingCompanyId($draft))->value('name');

        return (new MailMessage)
            ->subject('Kelulusan dilepaskan: '.$release->letter->reference_no)
            ->greeting('Salam sejahtera,')
            ->line($holder.' telah melepaskan surat kelulusan '.$release->letter->reference_no.' dan pelan bertandatangan bagi draf "'.$draft->title.'" kepada syarikat anda.')
            ->line('Muat turun fail PDF rasmi di halaman draf. Jangan simpan semula, mampat atau gabung fail tersebut.')
            ->action('Buka draf', route('portal.drafts.edit', $draft->id));
    }
}
