<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** KEJ-001: the iNDECS signing certificate expires soon; letters cannot be issued after it expires. */
final class SigningCertificateExpiring extends Notification
{
    public function __construct(public string $subject, public string $validTo, public int $daysLeft, public int $threshold) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject("Sijil tandatangan iNDECS tamat dalam {$this->daysLeft} hari")
            ->greeting('Perhatian pentadbir iNDECS,')
            ->line("Sijil tandatangan digital iNDECS ({$this->subject}) tamat tempoh pada {$this->validTo}.")
            ->line('Selepas tarikh itu surat rasmi tidak dapat dikeluarkan. Perbaharui sijil dan kemas kini tetapan SIGNING_* dalam .env.')
            ->line('Rujuk docs/runbooks/signing-certificate.md.');
    }
}
