<?php

declare(strict_types=1);

namespace App\Notifications\Referrals;

use App\Models\DepartmentReferral;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Workshop LSK-001: tells the officer who sent a referral that the department replied. */
final class ReferralReplied extends Notification
{
    public function __construct(public DepartmentReferral $referral) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $referral = $this->referral->loadMissing(['application', 'toDepartment', 'replier']);
        $application = $referral->application;

        return (new MailMessage)
            ->subject('Jawapan rujukan: '.($application->base_file_reference ?: $application->application_reference))
            ->greeting('Salam sejahtera,')
            ->line("{$referral->toDepartment?->name} telah menjawab rujukan bagi permohonan {$application->application_reference}.")
            ->line('Pendirian: '.$referral->positionLabel().'.')
            ->line($referral->comments ?: 'Tiada ulasan tambahan.')
            ->line('Dijawab oleh '.($referral->replier?->name ?? '—').'. Buka rekod permohonan untuk melihat jawapan penuh.');
    }
}
