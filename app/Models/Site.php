<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\HasElectoralAreas;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

#[Fillable([
    'development_address',
    'district',
    'mukim',
    'state',
    'site_area',
    'site_area_unit',
    'longitude',
    'latitude',
    'arcgis_global_id',
    'boundary_status',
    'boundary_confidence',
    'boundary_match_tier',
    'boundary_checks',
    'boundary_verified_at',
    'boundary_verified_by',
])]
class Site extends Model
{
    protected $table = 'core.sites';

    use HasElectoralAreas;
    use HasUlids;

    public const BOUNDARY_STATUS_AUTO_VERIFIED = 'auto_verified';

    public const BOUNDARY_STATUS_OFFICER_VERIFIED = 'officer_verified';

    public const BOUNDARY_STATUS_NEEDS_REVIEW = 'needs_review';

    public const BOUNDARY_STATUS_MISSING = 'missing';

    public const BOUNDARY_STATUS_UNVERIFIED = 'unverified';

    /**
     * @var array<string, string>
     */
    public const BOUNDARY_FLAG_LABELS = [
        'source_repaired_boundary_requires_officer_review' => 'Sempadan dibina semula daripada lot dalam brif asal; perlu pengesahan pegawai',
        'temporary_lot_reference' => 'Tajuk menggunakan Lot PT / Plot / Lot Sementara (perlu semakan pegawai)',
        'no_final_lot_number' => 'Tiada nombor lot kadaster muktamad dalam tajuk',
        'title_lot_far_from_point' => 'Lot daripada tajuk terlalu jauh daripada titik koordinat tapak (ditolak)',
        'point_outside_boundary' => 'Titik koordinat tapak berada di luar sempadan poligon',
        'area_mismatch' => 'Perbezaan ketara antara keluasan geometri dengan keluasan diisytihar',
        'jgw_no_overlap' => 'Sempadan tidak bertindih dengan pelan susun atur tergeorujuk (.jgw)',
        'fragmented_or_wide_geometry' => 'Sempadan terpecah kepada beberapa poligon atau taburan luas',
        'point_fallback_no_title_lot' => 'Dijana daripada titik koordinat sahaja (tiada lot dalam tajuk)',
        'matched_via_old_lot' => 'Dipadankan melalui Lot Lama — sila sahkan terhadap lot semasa',
        'no_matching_cadastral_lot' => 'Tiada lot kadaster sepadan ditemui dalam Complete_Cadastral',
        'image_plan_mismatch' => 'Sempadan tidak sepadan dengan kandungan pelan imej tergeorujuk (.jgw)',
        'image_plan_oversized_or_partial' => 'Poligon sempadan melebihi / tidak sepadan liputan pelan imej (.jgw)',
        'linked_from_pkm_needs_review' => 'Disalin daripada permohonan PKM berkaitan yang masih perlu semakan sempadan',
        'partial_lot_match' => 'Hanya sebahagian nombor lot yang diisytihar ditemui dalam Complete_Cadastral',
        'ambiguous_lot_across_mukims' => 'Nombor lot sepadan dengan beberapa mukim/seksyen — sila sahkan lot tepat',
    ];

    protected function casts(): array
    {
        return [
            'site_area' => 'decimal:4',
            'longitude' => 'decimal:7',
            'latitude' => 'decimal:7',
            'boundary_confidence' => 'integer',
            'boundary_checks' => 'array',
            'boundary_verified_at' => 'datetime',
        ];
    }

    public function boundaryStatusLabel(): string
    {
        return match ($this->boundary_status) {
            self::BOUNDARY_STATUS_OFFICER_VERIFIED => 'Disahkan pegawai',
            self::BOUNDARY_STATUS_AUTO_VERIFIED => 'Disahkan automatik',
            self::BOUNDARY_STATUS_NEEDS_REVIEW => 'Perlu semakan',
            self::BOUNDARY_STATUS_MISSING => 'Tiada sempadan',
            default => 'Belum disahkan',
        };
    }

    public function boundaryStatusTone(): string
    {
        return match ($this->boundary_status) {
            self::BOUNDARY_STATUS_OFFICER_VERIFIED,
            self::BOUNDARY_STATUS_AUTO_VERIFIED => 'compliant',
            self::BOUNDARY_STATUS_NEEDS_REVIEW => 'attention',
            self::BOUNDARY_STATUS_MISSING => 'critical',
            default => 'pending',
        };
    }

    /**
     * @return list<string>
     */
    public function boundaryFlagLabels(): array
    {
        $flags = is_array($this->boundary_checks['flags'] ?? null) ? $this->boundary_checks['flags'] : [];
        $labels = [];
        foreach ($flags as $flag) {
            if (is_string($flag) && isset(self::BOUNDARY_FLAG_LABELS[$flag])) {
                $labels[] = self::BOUNDARY_FLAG_LABELS[$flag];
            }
        }

        return $labels;
    }

    public function imagePlanVerdict(): ?string
    {
        $verdict = $this->boundary_checks['image_plan']['verdict'] ?? null;

        return is_string($verdict) ? $verdict : null;
    }

    public function imagePlanVerdictLabel(): ?string
    {
        return match ($this->imagePlanVerdict()) {
            'plan_confirmed' => 'Disahkan pelan imej (.jgw)',
            'plan_oversized_or_partial' => 'Poligon melebihi liputan pelan (.jgw)',
            'plan_mismatch_no_content' => 'Tidak sepadan pelan imej (.jgw)',
            'plan_inconclusive' => 'Semakan visual pelan diperlukan',
            default => null,
        };
    }
}
