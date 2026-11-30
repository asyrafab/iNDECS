<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\NotificationOutboxService;
use Illuminate\Console\Command;

/** KEJ-001: sends notifications that were queued in the outbox but not yet sent. */
final class SendNotificationOutbox extends Command
{
    protected $signature = 'notifications:outbox';

    protected $description = 'Send pending notifications from the transactional outbox';

    public function handle(NotificationOutboxService $outbox): int
    {
        $this->info($outbox->sendDue().' notifikasi dihantar.');

        return self::SUCCESS;
    }
}
