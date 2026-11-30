<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'application_id',
    'permission_category',
    'permission_type',
    'amendment_scope',
    'existing_land_use',
    'proposed_land_use',
    'density',
    'plot_ratio',
    'number_of_units',
    'number_of_storeys',
    'building_height',
    'planning_standards',
    'technical_conditions',
    'approval_valid_until',
    'legacy_mjkp_id',
    'legacy_status_code',
    'legacy_status_kini',
    'legacy_kategori',
    'legacy_keluasan',
    'legacy_no_fail',
    'legacy_fail_m',
    'legacy_xid',
    'legacy_yid',
    'legacy_payload',
    'brief_form_code',
    'brief_template_version',
    'committee_name',
    'meeting_number',
    'meeting_date',
    'meeting_paper_ref',
    'layout_plan_ref',
    'osc_reference',
    'is_appeal',
    'initial_submitted_at',
    'resubmitted_at',
    'plan_fee_paid_at',
    'plan_fee_amount',
    'gdv_amount',
    'total_floor_area_sqft',
    'total_floor_area_sqm',
    'density_allowed_without_charge',
    'density_max_with_charge',
    'density_proposed_text',
    'plot_ratio_allowed_without_charge',
    'plot_ratio_allowed_with_charge',
    'plot_ratio_proposed_text',
    'open_space_required_sqm',
    'open_space_provided_sqm',
    'open_space_percentage',
    'open_space_notes',
    'car_parking_required',
    'car_parking_provided',
    'motorcycle_parking_required',
    'motorcycle_parking_provided',
    'oku_parking_provided',
    'evcb_parking_provided',
    'developer_company_name',
    'developer_ssm_number',
    'developer_registered_address',
    'developer_operating_address',
    'developer_directors',
    'land_owners_text',
    'power_of_attorney_ref',
    'land_category',
    'declared_land_area_text',
    'site_placement',
    'declared_coordinates_text',
    'declared_parliament',
    'declared_dun',
    'site_condition',
    'assessment_tax_note',
    'structure_plan_zoning',
    'local_plan_zoning',
    'rezoning_notes',
    'road_access',
    'drainage_outfall',
    'infra_charge_density_amount',
    'infra_charge_floor_area_amount',
    'infra_charge_plot_ratio_amount',
    'infra_charge_details',
    'sec21_notice_taken',
    'objection_hearing_meeting',
    'objection_hearing_date',
    'objection_summary',
    'director_opinion',
    'committee_decision_request',
    'signatory_name',
    'signatory_title',
    'prepared_by',
    'reviewed_by_1',
    'reviewed_by_2',
    'brief_source_file',
    'brief_source_format',
    'brief_extracted_at',
    'brief_extraction_status',
    'brief_payload',
    'additional_applications',
    'developer_form49_ref',
    'developer_director_list',
    'land_owner_type',
    'related_km_reference',
    'related_km_status',
    'assignor_name',
    'assignee_name',
    'development_charge_amount',
    'development_charge_basis',
])]
class PkmApplication extends Model
{
    protected $table = 'perancang.app_pkm_applications';

    protected $primaryKey = 'application_id';

    public $incrementing = false;

    protected $keyType = 'string';

    public function application(): BelongsTo
    {
        return $this->belongsTo(Application::class);
    }

    public function components(): HasMany
    {
        return $this->hasMany(PkmComponent::class, 'application_id', 'application_id')
            ->orderBy('sort_order')
            ->orderBy('id');
    }

    public function facilities(): HasMany
    {
        return $this->hasMany(PkmFacility::class, 'application_id', 'application_id')
            ->orderBy('sort_order')
            ->orderBy('id');
    }

    public function technicalReviews(): HasMany
    {
        return $this->hasMany(PkmTechnicalReview::class, 'application_id', 'application_id')
            ->orderBy('sort_order')
            ->orderBy('id');
    }

    public function neighbourNotices(): HasMany
    {
        return $this->hasMany(PkmNeighbourNotice::class, 'application_id', 'application_id')
            ->orderBy('sort_order')
            ->orderBy('id');
    }

    public function issues(): HasMany
    {
        return $this->hasMany(PkmIssue::class, 'application_id', 'application_id')
            ->orderBy('sort_order')
            ->orderBy('id');
    }

    public function conditions(): HasMany
    {
        return $this->hasMany(PkmCondition::class, 'application_id', 'application_id')
            ->orderBy('condition_number')
            ->orderBy('id');
    }

    /** Export/display text for the workshop PRC-002 add-ons, e.g. "Pecah Sempadan; Tukarguna". */
    public function getAdditionalApplicationsTextAttribute(): string
    {
        return collect($this->additional_applications ?? [])
            ->map(fn (string $code) => \App\Services\Perancang\PkmDetailFields::ADDITIONAL_APPLICATIONS[$code] ?? $code)->implode('; ');
    }

    public function getDirectorsTextAttribute(): string
    {
        return collect($this->developer_director_list ?? [])
            ->map(fn (array $row) => trim(($row['name'] ?? '').(filled($row['address'] ?? null) ? ' — '.$row['address'] : '')))->implode("\n");
    }

    public function getLandOwnerTypeTextAttribute(): string
    {
        return \App\Services\Perancang\PkmDetailFields::LAND_OWNER_TYPES[$this->land_owner_type] ?? (string) $this->land_owner_type;
    }

    protected function casts(): array
    {
        return [
            'amendment_scope' => \App\Enums\Perancang\AmendmentScope::class,
            'density' => 'decimal:2',
            'plot_ratio' => 'decimal:3',
            'building_height' => 'decimal:2',
            'approval_valid_until' => 'date',
            'km_issued_on' => 'date',
            'km_permanent_at' => 'datetime',
            'legacy_mjkp_id' => 'integer',
            'legacy_xid' => 'float',
            'legacy_yid' => 'float',
            'legacy_payload' => 'array',
            'meeting_date' => 'date',
            'is_appeal' => 'boolean',
            'initial_submitted_at' => 'date',
            'resubmitted_at' => 'date',
            'plan_fee_paid_at' => 'date',
            'plan_fee_amount' => 'decimal:2',
            'gdv_amount' => 'decimal:2',
            'total_floor_area_sqft' => 'decimal:2',
            'total_floor_area_sqm' => 'decimal:2',
            'open_space_required_sqm' => 'decimal:2',
            'open_space_provided_sqm' => 'decimal:2',
            'open_space_percentage' => 'decimal:2',
            'car_parking_required' => 'integer',
            'car_parking_provided' => 'integer',
            'motorcycle_parking_required' => 'integer',
            'motorcycle_parking_provided' => 'integer',
            'oku_parking_provided' => 'integer',
            'evcb_parking_provided' => 'integer',
            'infra_charge_density_amount' => 'decimal:2',
            'infra_charge_floor_area_amount' => 'decimal:2',
            'infra_charge_plot_ratio_amount' => 'decimal:2',
            'infra_charge_details' => 'array',
            'sec21_notice_taken' => 'boolean',
            'objection_hearing_date' => 'date',
            'brief_extracted_at' => 'datetime',
            'brief_payload' => 'array',
            'additional_applications' => 'array',
            'developer_director_list' => 'array',
            'development_charge_amount' => 'decimal:2',
        ];
    }
}
