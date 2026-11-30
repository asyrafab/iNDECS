<?php

declare(strict_types=1);

namespace App\Notifications\Perancang;

use App\Models\Application;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Workshop PRC-003 Part 2: tells the developer the decision on their KM extension request. */
final class KmExtensionDecided extends Notification
{
    public function __construct(public Application $application, public string $decision, public ?string $note) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $reference = $this->application->base_file_reference ?: $this->application->application_reference;
        $mail = (new MailMessage)
            ->subject('Keputusan perlanjutan KM: '.$reference)
            ->greeting('Salam sejahtera,');
        if ($this->decision === 'diluluskan') {
            $until = $this->application->pkm()->value('approval_valid_until');
            $mail->line("Permohonan perlanjutan Kebenaran Merancang bagi {$reference} telah diluluskan.")
                ->line('Tempoh sah baharu sehingga '.\Illuminate\Support\Carbon::parse($until)->format('d/m/Y').'. Sila jelaskan bayaran perlanjutan di kaunter MBSP jika belum dibayar.');
        } else {
            $mail->line("Permohonan perlanjutan Kebenaran Merancang bagi {$reference} tidak diluluskan.")
                ->line('Sebab: '.$this->note);
        }

        return $mail->action('Buka portal iNDECS', route('portal.km.show', $this->application));
    }
}
