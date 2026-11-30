<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Workshop LSK-001 (Wave 3): one department asks another for its view on an application. */
final class DepartmentReferral extends Model
{
    use HasUlids;

    public const OPEN = ['menunggu', 'diambil'];

    public const STATUSES = ['menunggu' => 'Menunggu', 'diambil' => 'Sedang diteliti', 'dijawab' => 'Dijawab', 'ditarik_balik' => 'Ditarik balik'];

    public const POSITIONS = [
        'tiada_halangan' => 'Tiada halangan',
        'disokong_bersyarat' => 'Disokong dengan syarat',
        'tidak_disokong' => 'Tidak disokong',
        'tidak_berkaitan' => 'Tidak berkaitan',
    ];

    protected $table = 'core.department_referrals';

    protected $guarded = [];

    public function application(): BelongsTo
    {
        return $this->belongsTo(Application::class);
    }

    public function fromDepartment(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'from_department_id');
    }

    public function toDepartment(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'to_department_id');
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function taker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'taken_by');
    }

    public function replier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'replied_by');
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN, true);
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }

    public function positionLabel(): ?string
    {
        return $this->position === null ? null : (self::POSITIONS[$this->position] ?? $this->position);
    }

    public function isOverdue(): bool
    {
        return $this->isOpen() && $this->reply_by !== null && $this->reply_by->lt(now('Asia/Kuala_Lumpur')->startOfDay());
    }

    protected function casts(): array
    {
        return [
            'reply_by' => 'date',
            'matched_terms' => 'array',
            'taken_at' => 'datetime',
            'replied_at' => 'datetime',
            'withdrawn_at' => 'datetime',
            'requested_by' => 'integer',
            'taken_by' => 'integer',
            'replied_by' => 'integer',
            'row_version' => 'integer',
        ];
    }
}
