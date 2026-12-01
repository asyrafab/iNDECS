<?php

declare(strict_types=1);

namespace App\Notifications\Portal;

use App\Models\DraftParty;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** PRC-001 Part 2: tells the assigned (or invited) company's admins that the registering company withdrew it. */
final class DraftPartyWithdrawn extends Notification
{
    public function __construct(public int $partyId) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $party = DraftParty::query()->with(['company', 'draft.company'])->findOrFail($this->partyId);

        return (new MailMessage)
            ->subject('Penugasan ditarik balik: '.$party->draft->title)
            ->greeting('Salam sejahtera,')
            ->line($party->draft->company->name.' menarik balik '.$party->company->name.' sebagai pihak terlibat bagi draf "'.$party->draft->title.'".')
            ->line('Syarikat anda tidak lagi boleh membuka draf ini.')
            ->action('Buka portal iNDECS', route('portal.home'));
    }
}
