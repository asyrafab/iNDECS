<?php

declare(strict_types=1);

namespace App\Notifications\Portal;

use App\Models\DraftParty;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** PRC-001 Part 2: tells the registering company that the invited company accepted or declined. */
final class DraftPartyDecided extends Notification
{
    public function __construct(public int $partyId) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $party = DraftParty::query()->with(['company', 'draft'])->findOrFail($this->partyId);
        $accepted = $party->status === 'active';

        return (new MailMessage)
            ->subject(($accepted ? 'Jemputan diterima: ' : 'Jemputan ditolak: ').$party->draft->title)
            ->greeting('Salam sejahtera,')
            ->line($party->company->name.($accepted ? ' menerima' : ' menolak').' jemputan sebagai pihak terlibat bagi draf "'.$party->draft->title.'".')
            ->line($accepted ? 'Syarikat itu kini boleh melihat dokumen yang anda kongsi dan memuat naik dokumennya sendiri.' : 'Anda boleh menjemput syarikat lain sebelum bayaran.')
            ->action('Buka draf', route('portal.drafts.edit', $party->draft_id));
    }
}
