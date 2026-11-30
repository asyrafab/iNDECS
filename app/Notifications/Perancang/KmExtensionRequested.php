<?php

declare(strict_types=1);

namespace App\Notifications\Perancang;

use App\Models\Application;
use App\Models\User;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Workshop PRC-003 Part 2: tells the PIC that a developer requested a KM extension online. */
final class KmExtensionRequested extends Notification
{
    public function __construct(public Application $application, public User $developer) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $reference = $this->application->base_file_reference ?: $this->application->application_reference;

        return (new MailMessage)
            ->subject("Permohonan perlanjutan KM: {$reference}")
            ->greeting('Salam sejahtera,')
            ->line("{$this->developer->name} memohon perlanjutan tempoh Kebenaran Merancang bagi {$reference} melalui portal iNDECS.")
            ->line($this->application->title)
            ->line('Semak surat permohonan dan rekod keputusan dalam bahagian Tempoh sah KM.')
            ->action('Buka PKM', route('perancang.show', $this->application).'#tempoh-km');
    }
}
