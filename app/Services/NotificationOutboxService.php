<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\NotificationOutbox;
use App\Models\User;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * KEJ-001 (ADR-392 "transactional outbox"): queue() inside the transaction that makes the change; sendDue()
 * after commit and from the scheduler. A row is sent once; failures are retried up to MAX_ATTEMPTS.
 */
final class NotificationOutboxService
{
    public const MAX_ATTEMPTS = 5;

    /** @param class-string<Notification> $notificationClass constructed with ...$payload */
    public function queue(int $userId, string $notificationClass, array $payload): void
    {
        $row = new NotificationOutbox;
        $row->forceFill(['user_id' => $userId, 'notification' => $notificationClass, 'payload' => $payload, 'created_at' => now()])->save();
    }

    public function sendDue(int $limit = 100): int
    {
        $sent = 0;
        $ids = NotificationOutbox::query()->whereNull('sent_at')->where('attempts', '<', self::MAX_ATTEMPTS)
            ->orderBy('id')->limit($limit)->pluck('id');
        foreach ($ids as $id) {
            DB::transaction(function () use ($id, &$sent): void {
                // SKIP LOCKED: a parallel sweeper never sends the same row twice.
                $row = NotificationOutbox::query()->whereKey($id)->whereNull('sent_at')->lock('FOR UPDATE SKIP LOCKED')->first();
                if ($row === null) {
                    return;
                }
                try {
                    $user = User::query()->find($row->user_id);
                    $class = $row->notification;
                    if ($user !== null && is_a($class, Notification::class, true)) {
                        $user->notify(new $class(...$row->payload));
                    }
                    $row->forceFill(['sent_at' => now(), 'attempts' => $row->attempts + 1, 'last_error' => null])->save();
                    $sent++;
                } catch (Throwable $e) {
                    $row->forceFill(['attempts' => $row->attempts + 1, 'last_error' => mb_substr($e->getMessage(), 0, 1000)])->save();
                    report($e);
                }
            });
        }

        return $sent;
    }
}
