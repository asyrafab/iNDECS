<?php

namespace App\Models;

use App\Airs\Models\ReviewCase;
use App\Enums\ApplicationStage;
use App\Enums\ApplicationStatus;
use App\Services\Osc\FileDossierGroupingService;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable([
    'workflow_template_id',
    'development_case_id',
    'application_type_id',
    'application_reference',
    'external_reference',
    'title',
    'description',
    'submission_date',
    'submission_year',
    'responsible_department_id',
    'current_stage',
    'current_status',
    'assigned_to',
    'assigned_at',
    'due_date',
    'priority',
    'row_version',
])]
class Application extends Model
{
    protected $table = 'core.applications';

    use HasUlids;

    public function scopePkm(Builder $query): Builder
    {
        return $query->where('application_type_id', 'PKM');
    }

    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        if ($user->role === 'system_admin' || blank($user->district)) {
            return $query;
        }

        return $query->where(function (Builder $districtQuery) use ($user): void {
            $districtQuery
                ->whereHas('sites', fn (Builder $siteQuery) => $siteQuery->where('district', $user->district))
                ->orWhereHas('lots', fn (Builder $lotQuery) => $lotQuery->where('district', $user->district));
        });
    }

    /**
     * Records a receiving department sees through a referral (ADR-434): same district rule as
     * their own records, but a record with no site or lot yet is visible to every officer so the
     * referral still reaches someone.
     */
    public function scopeVisibleToReferralOfficer(Builder $query, User $user): Builder
    {
        if ($user->role === 'system_admin' || blank($user->district)) {
            return $query;
        }

        return $query->where(function (Builder $districtQuery) use ($user): void {
            $districtQuery
                ->whereHas('sites', fn (Builder $siteQuery) => $siteQuery->where('district', $user->district))
                ->orWhereHas('lots', fn (Builder $lotQuery) => $lotQuery->where('district', $user->district))
                ->orWhere(fn (Builder $unlocated) => $unlocated->whereDoesntHave('sites')->whereDoesntHave('lots'));
        });
    }

    /**
     * LJUP applications visible to a Kejuruteraan officer. District scope (ADR-307) applies when the
     * application has site/lot rows; portal applications carry only a free-text address, so they are
     * visible to every LJUP officer until their site is recorded.
     */
    public function scopeVisibleToLjupOfficer(Builder $query, User $user): Builder
    {
        $query->where('application_type_id', 'LJUP');
        if ($user->role === 'system_admin' || blank($user->district)) {
            return $query;
        }

        return $query->where(function (Builder $districtQuery) use ($user): void {
            $districtQuery
                ->whereHas('sites', fn (Builder $siteQuery) => $siteQuery->where('district', $user->district))
                ->orWhereHas('lots', fn (Builder $lotQuery) => $lotQuery->where('district', $user->district))
                ->orWhere(fn (Builder $unlocated) => $unlocated->whereDoesntHave('sites')->whereDoesntHave('lots'));
        });
    }

    public function applicationType(): BelongsTo
    {
        return $this->belongsTo(ApplicationType::class);
    }

    public function developmentCase(): BelongsTo
    {
        return $this->belongsTo(DevelopmentCase::class);
    }

    public function fileReferenceLabel(): string
    {
        return $this->base_file_reference
            ?: app(FileDossierGroupingService::class)->parseMbspReference($this->external_reference)['base_file_reference']
            ?: 'Fail induk belum direkodkan';
    }

    public function canonicalApplication(): BelongsTo
    {
        return $this->belongsTo(self::class, 'canonical_application_id');
    }

    public function duplicateRepresentations(): HasMany
    {
        return $this->hasMany(self::class, 'canonical_application_id');
    }

    public function dossierSiblings(): Collection
    {
        return self::query()->whereNotNull('base_file_reference')
            ->where('base_file_reference', $this->base_file_reference)
            ->whereKeyNot($this->id)->whereNull('canonical_application_id')
            ->with(['sites', 'lots'])->orderBy('submission_date')->orderBy('id')->get();
    }

    public function scopeWithoutTechnicalDuplicates(Builder $query): Builder
    {
        return $query->whereNull('canonical_application_id');
    }

    public function responsibleDepartment(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'responsible_department_id');
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function airsCase(): HasOne
    {
        return $this->hasOne(ReviewCase::class);
    }

    public function earthworks(): HasOne
    {
        return $this->hasOne(EarthworksApplication::class);
    }

    public function drainage(): HasOne
    {
        return $this->hasOne(DrainageApplication::class);
    }

    public function ljup(): HasOne
    {
        return $this->hasOne(LjupApplication::class);
    }

    public function landscape(): HasOne
    {
        return $this->hasOne(LandscapeApplication::class);
    }

    public function bangunan(): HasOne
    {
        return $this->hasOne(BangunanApplication::class);
    }

    public function legacyBuilding(): HasOne
    {
        return $this->hasOne(ImportedBuildingRecord::class);
    }

    /** Workshop LSK-001 (Wave 3): referrals of this application to other departments. */
    public function referrals(): HasMany
    {
        return $this->hasMany(DepartmentReferral::class);
    }

    public function pkm(): HasOne
    {
        return $this->hasOne(PkmApplication::class);
    }

    public function applicationParties(): HasMany
    {
        return $this->hasMany(ApplicationParty::class);
    }

    public function parties(): BelongsToMany
    {
        return $this->belongsToMany(Party::class, 'application_parties')
            ->withPivot(['role', 'is_primary', 'submitted_snapshot'])
            ->withTimestamps();
    }

    public function sites(): BelongsToMany
    {
        return $this->belongsToMany(Site::class, 'application_sites')
            ->withPivot('is_primary')
            ->withTimestamps();
    }

    public function lots(): BelongsToMany
    {
        return $this->belongsToMany(Lot::class, 'application_lots')->withTimestamps();
    }

    /** Derived DUN/Parlimen values; loaded separately so ordinary site queries keep their existing cost. */
    public function electoralSites(): BelongsToMany
    {
        return $this->sites()->withElectoralAreas()->orderBy('core.sites.id');
    }

    public function stageHistory(): HasMany
    {
        return $this->hasMany(StageHistory::class)->latest();
    }

    public function documents(): HasMany
    {
        return $this->hasMany(ApplicationDocument::class);
    }

    public function currentDocuments(): HasMany
    {
        return $this->hasMany(ApplicationDocument::class)->where('is_current', true);
    }

    public function completenessReviews(): HasMany
    {
        return $this->hasMany(PkmCompletenessReview::class)->latest('cycle_number');
    }

    public function latestCompletenessReview(): HasOne
    {
        return $this->hasOne(PkmCompletenessReview::class)->ofMany('cycle_number', 'max');
    }

    protected function casts(): array
    {
        return [
            'submission_date' => 'date',
            'assigned_at' => 'datetime',
            'due_date' => 'date',
            'activated_at' => 'datetime',
            'current_stage' => ApplicationStage::class,
            'current_status' => ApplicationStatus::class,
            'row_version' => 'integer',
        ];
    }
}
