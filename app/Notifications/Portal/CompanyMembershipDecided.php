<?php

declare(strict_types=1);

namespace App\Notifications\Portal;

use App\Models\CompanyMember;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** PRC-001: tells the requester whether a company admin approved them. */
final class CompanyMembershipDecided extends Notification
{
    public function __construct(public int $memberId) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $member = CompanyMember::query()->with('company')->findOrFail($this->memberId);
        $decision = $member->status === 'active' ? 'diluluskan' : 'ditolak';

        return (new MailMessage)
            ->subject('Permohonan menyertai '.$member->company->name.' '.$decision)
            ->greeting('Salam sejahtera,')
            ->line('Permohonan anda menyertai '.$member->company->name.' telah '.$decision.'.') // the mail template escapes lines
            ->action('Buka portal iNDECS', route('portal.company'));
    }
}
