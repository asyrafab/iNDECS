<?php

declare(strict_types=1);

namespace App\Notifications\Perancang;

use App\Models\Application;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Workshop PRC-007: tells the area PIC that OSC activated a PKM and it is now theirs. */
final class PkmAssignedToPic extends Notification
{
    public function __construct(public Application $application) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $application = $this->application;

        return (new MailMessage)
            ->subject("Permohonan PKM baharu: {$application->base_file_reference}")
            ->greeting('Salam sejahtera,')
            ->line("Unit OSC telah mengaktifkan permohonan {$application->application_reference} ({$application->base_file_reference}) dan menugaskannya kepada anda sebagai PIC kawasan.")
            ->line($application->title)
            ->line('Tarikh sasaran: '.($application->due_date?->format('d/m/Y') ?? '—').'.')
            ->action('Buka permohonan', route('perancang.show', $application));
    }
}
