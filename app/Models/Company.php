<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** PRC-001: a PSP firm or a developer. Members join with an admin's approval. */
final class Company extends Model
{
    use HasUlids;

    protected $table = 'core.companies';

    protected $guarded = ['*'];

    public const TYPE_LABELS = ['psp' => 'PSP', 'developer' => 'Pemaju'];

    public const STATUS_LABELS = ['active' => 'Aktif', 'suspended' => 'Digantung'];

    /** Uppercase, without spaces or hyphens: "1234567-x" → "1234567X". */
    public static function normaliseSsm(string $ssm): string
    {
        return (string) preg_replace('/[\s\-]+/', '', strtoupper(trim($ssm)));
    }

    /** New 12-digit SSM numbers, or the old format of 6–8 digits and a check letter. */
    public static function validSsm(string $normalised): bool
    {
        return preg_match('/^\d{12}$/', $normalised) === 1 || preg_match('/^\d{6,8}[A-Z]$/', $normalised) === 1;
    }

    public function members(): HasMany
    {
        return $this->hasMany(CompanyMember::class);
    }

    public function activeAdmins(): HasMany
    {
        return $this->members()->where('role', 'admin')->where('status', 'active');
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    public function typeLabel(): string
    {
        return self::TYPE_LABELS[$this->type] ?? $this->type;
    }
}
