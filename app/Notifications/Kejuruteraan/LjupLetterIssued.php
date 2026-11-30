<?php

declare(strict_types=1);

namespace App\Notifications\Kejuruteraan;

use App\Models\IssuedLetter;
use App\Models\PaidCheckJourney;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** KEJ-001: tells the applicant an official LJUP letter is ready. The PDF is not attached; it is downloaded from the portal. */
final class LjupLetterIssued extends Notification
{
    public function __construct(public string $letterId) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $letter = IssuedLetter::query()->findOrFail($this->letterId);
        $draft = PaidCheckJourney::query()->where('application_id', $letter->application_id)->value('draft_id');

        return (new MailMessage)
            ->subject('Surat keputusan '.$letter->reference_no)
            ->greeting('Salam sejahtera,')
            ->line('Surat keputusan bagi permohonan lampu jalan anda telah dikeluarkan oleh Jabatan Kejuruteraan, MBSP.')
            ->line('Muat turun surat dan pelan yang ditandatangani secara digital daripada portal iNDECS. Fail PDF asal ialah salinan rasmi; jangan simpan semula, mampat atau gabung fail tersebut.')
            ->action('Buka portal iNDECS', route('portal.drafts.edit', $draft));
    }
}
