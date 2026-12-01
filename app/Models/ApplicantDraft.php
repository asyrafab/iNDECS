<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\HasExtensionAttributes;
use App\Support\DepartmentStructure;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Fillable(['application_type_id', 'title', 'site_address', 'notes', 'work_type', 'building_category', 'storeys', 'floor_area', 'site_conditions', 'lighting_types', 'owner_name', 'lots'])]
class ApplicantDraft extends Model
{
    use HasExtensionAttributes;
    use HasUlids;
    use SoftDeletes;

    /** Project particulars that drive the checklist rules (ADR-362/363). */
    public const PARTICULARS = ['work_type', 'building_category', 'storeys', 'floor_area', 'site_conditions'];

    /** PRC-001: what the registering company represents on this draft; the other party takes the opposite role. */
    public const COMPANY_ROLES = ['psp' => 'PSP', 'developer' => 'Pemaju'];

    public const NEED_ROLE = 'Pilih sama ada syarikat anda mewakili PSP atau Pemaju dahulu.';

    /** The role a company plays on this draft: the registering company's chosen role, or the opposite for the other party. */
    public function roleOf(?string $companyId): ?string
    {
        if ($companyId === null || $this->company_role === null) {
            return null;
        }
        if ($companyId === $this->company_id) {
            return $this->company_role;
        }

        return $this->company_role === 'psp' ? 'developer' : 'psp';
    }

    protected $table = 'core.applicant_drafts';

    /** Drafts this user created. For the per-user draft quota only; never use it to grant access (PRC-001). */
    public function scopeOwnedBy(Builder $query, User $user): Builder
    {
        return $query->where('user_id', $user->id);
    }

    /**
     * PRC-001: drafts the user may open — their personal drafts, and drafts their active company registered or was
     * assigned to (an active assignment), where they are an admin of that company or one of its handlers on the
     * draft. Mirrors DraftAccess::can($user, $draft, 'view').
     */
    public function scopeAccessibleBy(Builder $query, User $user): Builder
    {
        $memberships = fn (bool $adminOnly) => CompanyMember::query()->select('company_id')->where('user_id', $user->id)
            ->where('status', 'active')->when($adminOnly, fn ($q) => $q->where('role', 'admin'))
            ->whereHas('company', fn ($q) => $q->where('status', 'active'));
        $assignedTo = fn (bool $adminOnly) => DraftParty::query()->select('draft_id')->where('status', 'active')
            ->whereIn('company_id', $memberships($adminOnly));

        return $query->where(function (Builder $access) use ($user, $memberships, $assignedTo): void {
            $access->where(fn (Builder $personal) => $personal->whereNull('company_id')->where('user_id', $user->id))
                ->orWhereIn('company_id', $memberships(true))
                ->orWhereIn('id', $assignedTo(true))
                ->orWhere(fn (Builder $handled) => $handled
                    ->whereIn('id', DraftHandler::query()->select('draft_id')->where('user_id', $user->id)->whereIn('company_id', $memberships(false)))
                    ->where(fn (Builder $side) => $side->whereIn('company_id', $memberships(false))->orWhereIn('id', $assignedTo(false))));
        });
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /** PRC-001 Part 2: assignments of the other party (all statuses). */
    public function parties(): HasMany
    {
        return $this->hasMany(DraftParty::class, 'draft_id');
    }

    /** PRC-001 Part 2: the company currently assigned (accepted). */
    public function assignedParty(): HasOne
    {
        return $this->hasOne(DraftParty::class, 'draft_id')->where('status', 'active');
    }

    public function handlers(): HasMany
    {
        return $this->hasMany(DraftHandler::class, 'draft_id');
    }

    public function applicationType(): BelongsTo
    {
        return $this->belongsTo(ApplicationType::class);
    }

    public function documents(): HasMany
    {
        return $this->hasMany(ApplicantDraftDocument::class, 'draft_id');
    }

    /** Preparation ends once payment or the paid review journey starts. */
    public function removable(): bool
    {
        return $this->exists && ! $this->trashed()
            && ! $this->journey()->exists()
            && ! CheckPayment::query()->where('draft_id', $this->id)->whereIn('status', ['pending', 'paid'])->exists();
    }

    /** The paid AIRS check journey, once the applicant has paid. */
    public function journey(): HasOne
    {
        return $this->hasOne(PaidCheckJourney::class, 'draft_id');
    }

    /** @return array{work_type: ?string, building_category: ?string, storeys: ?int, floor_area: ?float, site_conditions: list<string>} */
    public function particulars(): array
    {
        return [
            'work_type' => $this->work_type,
            'building_category' => $this->building_category,
            'storeys' => $this->storeys,
            'floor_area' => $this->floor_area,
            'site_conditions' => array_values($this->site_conditions ?? []),
        ];
    }

    /** Lighting types an LJUP draft declares (keys of config('airs.lighting_types')); empty for other types. */
    public function lightingTypes(): array
    {
        return array_values($this->lighting_types ?? []);
    }

    protected function extensionAttributeCasts(): array
    {
        return ['work_type' => 'string', 'building_category' => 'string', 'storeys' => 'integer',
            'floor_area' => 'float', 'site_conditions' => 'array', 'lighting_types' => 'array'];
    }

    protected function extensionAttributeStorage(): array
    {
        $type = (string) $this->application_type_id;

        return ['table' => DepartmentStructure::draftTable($type), 'key' => 'draft_id',
            'fields' => [...self::PARTICULARS, ...($type === 'LJUP' ? ['lighting_types'] : [])]];
    }

    protected function casts(): array
    {
        return ['version' => 'integer', 'title_provisional' => 'boolean', 'storeys' => 'integer', 'floor_area' => 'float', 'site_conditions' => 'array', 'lighting_types' => 'array', 'lots' => 'array', 'prefill_sources' => 'array', 'intake_answers' => 'array'];
    }
}
