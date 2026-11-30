<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** KEJ-001: a notification waiting to be sent (transactional outbox). */
final class NotificationOutbox extends Model
{
    protected $table = 'core.notification_outbox';

    public $timestamps = false;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['payload' => 'array', 'sent_at' => 'datetime', 'created_at' => 'datetime', 'attempts' => 'integer'];
    }
}
