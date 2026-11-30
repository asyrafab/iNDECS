<?php

declare(strict_types=1);

namespace App\Notifications\Portal;

use App\Models\CompanyMember;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** PRC-001: tells company admins that someone asked to join. */
final class CompanyJoinRequested extends Notification
{
    public function __construct(public int $memberId) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $member = CompanyMember::query()->with(['company', 'user'])->findOrFail($this->memberId);

        return (new MailMessage)
            ->subject('Permohonan menyertai '.$member->company->name)
            ->greeting('Salam sejahtera,')
            ->line(e($member->user->name).' memohon untuk menyertai '.e($member->company->name).' di portal iNDECS.')
            ->line('Luluskan hanya jika beliau kakitangan syarikat anda. Ahli boleh membuka draf yang diserahkan kepada mereka.')
            ->action('Semak permohonan', route('portal.company'));
    }
}
