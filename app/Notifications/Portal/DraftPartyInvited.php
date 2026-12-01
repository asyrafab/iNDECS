<?php

declare(strict_types=1);

namespace App\Notifications\Portal;

use App\Models\DraftParty;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** PRC-001 Part 2: tells the invited company's admins that a draft's registering company assigned them. */
final class DraftPartyInvited extends Notification
{
    public function __construct(public int $partyId) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $party = DraftParty::query()->with(['company', 'draft.company'])->findOrFail($this->partyId);

        // Plain strings: the mail template escapes them once.
        return (new MailMessage)
            ->subject('Jemputan sebagai pihak terlibat: '.$party->draft->title)
            ->greeting('Salam sejahtera,')
            ->line($party->draft->company->name.' menjemput '.$party->company->name.' sebagai pihak terlibat bagi draf "'.$party->draft->title.'" di portal iNDECS.')
            ->line('Jika diterima, pentadbir dan pengendali syarikat anda boleh membuka draf, melihat dokumen yang dikongsi dan memuat naik dokumen syarikat anda. Bayaran dan penghantaran kekal dengan syarikat pendaftar.')
            ->action('Lihat jemputan', route('portal.home'));
    }
}
