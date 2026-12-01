<?php

namespace App\Models;

use App\Enums\DocumentVerificationStatus;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

#[Fillable([
    'draft_document_id',
    'portal_company_id',
    'portal_shared',
    'scan_status',
    'scanned_at',
    'application_id',
    'document_type_id',
    'revision_number',
    'original_name',
    'storage_path',
    'mime_type',
    'size_bytes',
    'checksum_sha256',
    'uploaded_by',
    'uploaded_at',
    'verification_status',
    'verification_remarks',
    'verified_by',
    'verified_at',
    'is_current',
    'supersedes_id',
])]
class ApplicationDocument extends Model
{
    protected $table = 'core.application_documents';

    use HasUlids;

    public function application(): BelongsTo
    {
        return $this->belongsTo(Application::class);
    }

    public function documentType(): BelongsTo
    {
        return $this->belongsTo(DocumentType::class);
    }

    /** PRC-001 Part 2: the portal company that uploaded the file (null for personal or staff uploads). */
    public function portalCompany(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'portal_company_id');
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    public function supersedes(): BelongsTo
    {
        return $this->belongsTo(self::class, 'supersedes_id');
    }

    public function isMjkpReference(): bool
    {
        return str_starts_with((string) $this->storage_path, 'mjkp://');
    }

    public function isOscMinutesReference(): bool
    {
        return str_starts_with((string) $this->storage_path, 'osc-minutes://');
    }

    public function isOscPapersReference(): bool
    {
        return str_starts_with((string) $this->storage_path, 'osc-papers://');
    }

    public function isJkpppReference(): bool
    {
        return str_starts_with((string) $this->storage_path, 'jkppp://');
    }

    public function isBantahanReference(): bool
    {
        return str_starts_with((string) $this->storage_path, 'bantahan://');
    }

    public function isSuratAgensiReference(): bool
    {
        return str_starts_with((string) $this->storage_path, 'surat-agensi://');
    }

    public function storageDisk(): Filesystem
    {
        if ($this->isMjkpReference()) {
            return Storage::disk('mjkp_legacy');
        }
        if ($this->isOscMinutesReference()) {
            return Storage::disk('osc_minutes');
        }
        if ($this->isOscPapersReference()) {
            return Storage::disk('osc_papers');
        }
        if ($this->isJkpppReference()) {
            return Storage::disk('jkppp_landskap');
        }
        if ($this->isBantahanReference()) {
            return Storage::disk('bantahan_hearings');
        }
        if ($this->isSuratAgensiReference()) {
            return Storage::disk('surat_agensi');
        }

        return Storage::disk('local');
    }

    public function resolvedStoragePath(): string
    {
        $path = (string) $this->storage_path;

        if ($this->isMjkpReference()) {
            return substr($path, 7);
        }
        if ($this->isOscMinutesReference()) {
            return substr($path, strlen('osc-minutes://'));
        }
        if ($this->isOscPapersReference()) {
            return substr($path, strlen('osc-papers://'));
        }
        if ($this->isJkpppReference()) {
            return substr($path, strlen('jkppp://'));
        }
        if ($this->isBantahanReference()) {
            return substr($path, strlen('bantahan://'));
        }
        if ($this->isSuratAgensiReference()) {
            return substr($path, strlen('surat-agensi://'));
        }

        return $path;
    }

    protected function casts(): array
    {
        return [
            'revision_number' => 'integer',
            'size_bytes' => 'integer',
            'uploaded_at' => 'datetime',
            'scanned_at' => 'datetime',
            'verified_at' => 'datetime',
            'verification_status' => DocumentVerificationStatus::class,
            'is_current' => 'boolean',
            'portal_shared' => 'boolean',
        ];
    }
}
