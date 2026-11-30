<?php

declare(strict_types=1);

namespace App\Notifications\Referrals;

use App\Models\DepartmentReferral;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Workshop LSK-001: tells the receiving department's officers that a referral arrived. */
final class ReferralSent extends Notification
{
    public function __construct(public DepartmentReferral $referral) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $referral = $this->referral->loadMissing(['application', 'fromDepartment', 'requester']);
        $application = $referral->application;

        return (new MailMessage)
            ->subject('Rujukan jabatan baharu: '.($application->base_file_reference ?: $application->application_reference))
            ->greeting('Salam sejahtera,')
            ->line("{$referral->fromDepartment?->name} memohon ulasan jabatan anda bagi permohonan {$application->application_reference}.")
            ->line($application->title)
            ->line('Perkara: '.$referral->reason)
            ->line('Jawapan diperlukan sebelum: '.($referral->reply_by?->format('d/m/Y') ?? 'tiada tarikh ditetapkan').'.')
            ->action('Buka rujukan', route('referrals.show', $referral));
    }
}
