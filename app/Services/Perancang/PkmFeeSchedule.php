<?php

declare(strict_types=1);

namespace App\Services\Perancang;

use App\Models\Application;
use App\Models\AuditLog;
use App\Models\PkmApplication;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Codifies Jabatan Perancang Bandar MBSP's official PKM fee schedule (`Bayaran Fee.pdf`):
 *  1. Akta Perancangan Bandar dan Desa 1976, Jadual Ketiga (Bahagian Satu, Kedua & Ketiga)
 *  2. Penetapan Bayaran Permohonan Pelan Pembahagian Fasa Pembangunan & Pelan Nama Taman MBSP
 *  3. Pindaan Fee Permohonan Pelanjutan KM & Fee Kerja Tanpa Kebenaran (JPN Bil. 1/2025, 21 Jan 2025)
 */
final class PkmFeeSchedule
{
    public const SQM_TO_SQFT = 10.7639104;

    public const BASIS_OPTIONS = [
        'kediaman_baharu' => 'Bangunan baharu — Kediaman (RM 30 / RM 25 / RM 20 seunit)',
        'bukan_kediaman_ruang_lantai' => 'Bangunan baharu — Bukan kediaman mengikut ruang lantai (RM 4 / 100 kp)',
        'bukan_kediaman_stesen_minyak' => 'Bangunan baharu — Stesen minyak petrol (RM 500)',
        'bukan_kediaman_pandu_masuk' => 'Bangunan baharu — Pemajuan terbuka / pandu masuk (RM 500)',
        'pemajuan_campuran' => 'Bangunan baharu — Pemajuan campuran kediaman & bukan kediaman',
        'binaan_lain' => 'Bangunan baharu — Lain-lain binaan (RM 20)',
        'pecah_sempadan' => 'Pecah sempadan tanah (RM 10 satu pelot)',
        'cantuman_tanah' => 'Penyatuan / cantuman tanah (RM 20)',
        'perubahan_matan_kekal' => 'Perubahan matan kegunaan bangunan kekal (RM 100)',
        'perubahan_matan_sementara' => 'Perubahan matan kegunaan bangunan sementara / separa kekal (RM 30)',
        'pindaan_kediaman_tambah_unit' => 'Tambahan / pindaan kediaman — melibatkan tambahan unit',
        'pindaan_kediaman_tanpa_unit' => 'Tambahan / pindaan kediaman — tanpa tambahan unit (RM 10)',
        'pindaan_bukan_kediaman_tambah_lantai' => 'Tambahan / pindaan bukan kediaman — melibatkan tambahan ruang lantai (RM 4 / 100 kp)',
        'pindaan_bukan_kediaman_tanpa_lantai' => 'Tambahan / pindaan bukan kediaman — tanpa tambahan ruang lantai (RM 20)',
    ];

    public const PENALTY_MODES = [
        'tiada' => 'Tiada denda kerja tanpa kebenaran',
        '1_unit_kediaman' => 'Kerja tanpa kebenaran — 1 unit kediaman (10× atau min RM 2,000)',
        'lain_lain' => 'Kerja tanpa kebenaran — >1 unit kediaman / bukan kediaman (10× atau min RM 10,000)',
    ];

    /**
     * Tiered residential fee (Jadual Ketiga Akta 172):
     * RM 30/unit (first 100), RM 25/unit (next 100), RM 20/unit (above 200).
     */
    public function residentialUnitsFee(int $units): float
    {
        if ($units <= 0) {
            return 0.0;
        }

        $tier1 = min($units, 100);
        $tier2 = min(max($units - 100, 0), 100);
        $tier3 = max($units - 200, 0);

        return round(($tier1 * 30.0) + ($tier2 * 25.0) + ($tier3 * 20.0), 2);
    }

    /**
     * Non-residential floor area fee (Jadual Ketiga Akta 172):
     * RM 4.00 bagi 100 kaki persegi atau sebahagian darinya (statutory block),
     * or exact proportional sqft * 4 / 100 when $statutoryHundredBlock is false.
     */
    public function nonResidentialFloorAreaFee(float $sqft, bool $statutoryHundredBlock = true): float
    {
        if ($sqft <= 0) {
            return 0.0;
        }

        if ($statutoryHundredBlock) {
            return round(ceil($sqft / 100.0) * 4.0, 2);
        }

        return round(($sqft * 4.0) / 100.0, 2);
    }

    /**
     * @param  array{
     *     basis: string,
     *     units?: int,
     *     floor_area_sqft?: float,
     *     subdivision_plots?: int,
     *     statutory_hundred_block?: bool,
     *     include_phasing?: bool,
     *     park_naming?: 'tiada'|'sebelum_apdl'|'selepas_apdl',
     *     penalty_mode?: 'tiada'|'1_unit_kediaman'|'lain_lain'
     * }  $params
     * @return array{amount: float, base_plan_fee: float, breakdown: list<string>}
     */
    public function calculatePlanFee(array $params): array
    {
        $basis = $params['basis'] ?? 'kediaman_baharu';
        $units = max(0, (int) ($params['units'] ?? 0));
        $sqft = max(0.0, (float) ($params['floor_area_sqft'] ?? 0.0));
        $plots = max(0, (int) ($params['subdivision_plots'] ?? 0));
        $statutoryBlock = (bool) ($params['statutory_hundred_block'] ?? true);
        $breakdown = [];

        $baseFee = match ($basis) {
            'kediaman_baharu', 'pindaan_kediaman_tambah_unit' => $this->residentialUnitsFee($units),
            'bukan_kediaman_ruang_lantai', 'pindaan_bukan_kediaman_tambah_lantai' => $this->nonResidentialFloorAreaFee($sqft, $statutoryBlock),
            'bukan_kediaman_stesen_minyak', 'bukan_kediaman_pandu_masuk' => 500.00,
            'pemajuan_campuran' => round($this->residentialUnitsFee($units) + $this->nonResidentialFloorAreaFee($sqft, $statutoryBlock), 2),
            'binaan_lain', 'cantuman_tanah', 'pindaan_bukan_kediaman_tanpa_lantai' => 20.00,
            'pecah_sempadan' => round($plots * 10.00, 2),
            'perubahan_matan_kekal' => 100.00,
            'perubahan_matan_sementara' => 30.00,
            'pindaan_kediaman_tanpa_unit' => 10.00,
            default => 0.00,
        };

        if (in_array($basis, ['kediaman_baharu', 'pindaan_kediaman_tambah_unit', 'pemajuan_campuran'], true) && $units > 0) {
            $resFee = $this->residentialUnitsFee($units);
            $breakdown[] = sprintf('Kediaman (%s unit, kadar berperingkat RM 30/25/20): RM %s', number_format($units), number_format($resFee, 2));
        }

        if (in_array($basis, ['bukan_kediaman_ruang_lantai', 'pindaan_bukan_kediaman_tambah_lantai', 'pemajuan_campuran'], true) && $sqft > 0) {
            $flFee = $this->nonResidentialFloorAreaFee($sqft, $statutoryBlock);
            $breakdown[] = sprintf('Bukan kediaman (%s kp @ RM 4.00 / 100 kp): RM %s', number_format($sqft, 2), number_format($flFee, 2));
        }

        if ($basis === 'pecah_sempadan' && $plots > 0) {
            $breakdown[] = sprintf('Pecah sempadan (%s pelot × RM 10.00): RM %s', number_format($plots), number_format($baseFee, 2));
        }

        if ($breakdown === [] && $baseFee > 0) {
            $label = self::BASIS_OPTIONS[$basis] ?? $basis;
            $breakdown[] = sprintf('%s: RM %s', $label, number_format($baseFee, 2));
        }

        $addons = 0.0;
        if (! empty($params['include_phasing'])) {
            $addons += 100.00;
            $breakdown[] = 'Pelan Pembahagian Fasa Pembangunan: RM 100.00';
        }

        $naming = $params['park_naming'] ?? 'tiada';
        if ($naming === 'sebelum_apdl') {
            $addons += 200.00;
            $breakdown[] = 'Pelan Nama Taman & Jalan (sebelum kelulusan APDL): RM 200.00';
        } elseif ($naming === 'selepas_apdl') {
            $addons += 800.00;
            $breakdown[] = 'Pelan Nama Taman & Jalan (selepas kelulusan APDL): RM 800.00';
        }

        $subtotal = round($baseFee + $addons, 2);
        $penaltyMode = $params['penalty_mode'] ?? 'tiada';
        if ($penaltyMode === '1_unit_kediaman') {
            $total = max(2000.00, round($baseFee * 10.0, 2)) + $addons;
            $breakdown[] = sprintf('Denda kerja tanpa kebenaran (1 unit kediaman — 10× fi pelan atau min RM 2,000.00): RM %s', number_format($total - $addons, 2));

            return ['amount' => round($total, 2), 'base_plan_fee' => $baseFee, 'breakdown' => $breakdown];
        }
        if ($penaltyMode === 'lain_lain') {
            $total = max(10000.00, round($baseFee * 10.0, 2)) + $addons;
            $breakdown[] = sprintf('Denda kerja tanpa kebenaran (>1 unit / lain-lain — 10× fi pelan atau min RM 10,000.00): RM %s', number_format($total - $addons, 2));

            return ['amount' => round($total, 2), 'base_plan_fee' => $baseFee, 'breakdown' => $breakdown];
        }

        return ['amount' => $subtotal, 'base_plan_fee' => $baseFee, 'breakdown' => $breakdown];
    }

    /**
     * Advisory fee estimate derived from recorded PKM parameters (units, floor area, category, add-ons).
     *
     * @return array{amount: float|null, breakdown: list<string>}
     */
    public function suggestForPkm(?PkmApplication $pkm): array
    {
        if ($pkm === null) {
            return ['amount' => null, 'breakdown' => []];
        }

        $units = (int) ($pkm->number_of_units ?? 0);
        $sqft = $pkm->total_floor_area_sqft !== null
            ? (float) $pkm->total_floor_area_sqft
            : ($pkm->total_floor_area_sqm !== null ? round((float) $pkm->total_floor_area_sqm * self::SQM_TO_SQFT, 2) : 0.0);

        $landUse = mb_strtolower(trim(($pkm->proposed_land_use ?? '').' '.($pkm->permission_type ?? '')));
        $isResidential = str_contains($landUse, 'kediaman') || str_contains($landUse, 'perumahan') || str_contains($landUse, 'rumah') || str_contains($landUse, 'pangsapuri');
        $isMixed = str_contains($landUse, 'bercampur') || str_contains($landUse, 'campuran');
        $category = (string) $pkm->permission_category;

        $basis = null;
        if ($category === 'Perubahan Material Penggunaan' || in_array('tukarguna', $pkm->additional_applications ?? [], true) && $units === 0 && $sqft <= 0) {
            $basis = 'perubahan_matan_kekal';
        } elseif ($isMixed && $units > 0 && $sqft > 0) {
            $basis = 'pemajuan_campuran';
        } elseif ($isResidential && $units > 0) {
            $basis = $category === 'Pindaan Pelan' ? 'pindaan_kediaman_tambah_unit' : 'kediaman_baharu';
        } elseif (! $isResidential && $sqft > 0) {
            $basis = $category === 'Pindaan Pelan' ? 'pindaan_bukan_kediaman_tambah_lantai' : 'bukan_kediaman_ruang_lantai';
        } elseif ($units > 0) {
            $basis = 'kediaman_baharu';
        } elseif ($sqft > 0) {
            $basis = 'bukan_kediaman_ruang_lantai';
        }

        $addons = $pkm->additional_applications ?? [];
        $parkNaming = in_array('nama_taman_jalan', $addons, true) ? 'sebelum_apdl' : 'tiada';

        if ($basis === null && $parkNaming === 'tiada') {
            return ['amount' => null, 'breakdown' => []];
        }

        $calc = $this->calculatePlanFee([
            'basis' => $basis ?? 'binaan_lain',
            'units' => $basis === null ? 0 : $units,
            'floor_area_sqft' => $basis === null ? 0.0 : $sqft,
            'park_naming' => $parkNaming,
        ]);

        if ($basis === null) {
            // Only park naming add-on matched
            return ['amount' => 200.00, 'breakdown' => ['Pelan Nama Taman & Jalan (sebelum kelulusan APDL): RM 200.00']];
        }

        return ['amount' => $calc['amount'] > 0 ? $calc['amount'] : null, 'breakdown' => $calc['breakdown']];
    }

    /**
     * KM extension fee schedule approved by Jawatankuasa Perancang Negeri Bil. 1/2025 (21 Jan 2025).
     *
     * @return array{
     *     sequence: int,
     *     minimum_rm: float,
     *     percent: int,
     *     calculated_rm: float|null,
     *     technical_referral_note: string|null,
     *     summary: string
     * }
     */
    public function extensionQuote(int $sequence, ?float $basePlanFee = null, bool $isSmallResidential = false): array
    {
        $seq = max(1, min(5, $sequence));

        if ($isSmallResidential) {
            $minRm = 1000.00;
            $percent = 10;
        } else {
            [$minRm, $percent] = match ($seq) {
                1 => [1000.00, 10],
                2 => [3000.00, 20],
                3 => [10000.00, 30],
                4 => [10000.00, 40],
                default => [30000.00, 50],
            };
        }

        $referralNote = match ($seq) {
            3 => 'Perlu rujuk semula ke jabatan teknikal (JPN Bil. 1/2025).',
            5 => 'Jika perlu akan dirujuk semula ke jabatan teknikal (JPN Bil. 1/2025).',
            default => null,
        };

        $calculated = ($basePlanFee !== null && $basePlanFee > 0)
            ? round(max($minRm, ($basePlanFee * $percent) / 100.0), 2)
            : null;

        $summary = $calculated !== null
            ? sprintf(
                'RM %s (Perlanjutan ke-%d: RM %s atau %d%% daripada fi KM asal RM %s, yang mana lebih tinggi)',
                number_format($calculated, 2),
                $seq,
                number_format($minRm, 2),
                $percent,
                number_format($basePlanFee, 2),
            )
            : sprintf(
                'RM %s atau %d%% daripada jumlah fi KM asal, yang mana lebih tinggi (Perlanjutan ke-%d, JPN Bil. 1/2025)',
                number_format($minRm, 2),
                $percent,
                $seq,
            );

        return [
            'sequence' => $seq,
            'minimum_rm' => $minRm,
            'percent' => $percent,
            'calculated_rm' => $calculated,
            'technical_referral_note' => $referralNote,
            'summary' => $summary,
        ];
    }

    /**
     * Resolves the JPN Bil. 1/2025 extension fee quote directly from a PKM record.
     *
     * @return array{
     *     sequence: int,
     *     minimum_rm: float,
     *     percent: int,
     *     calculated_rm: float|null,
     *     technical_referral_note: string|null,
     *     summary: string
     * }
     */
    public function extensionQuoteForPkm(?PkmApplication $pkm, int $nextSequence): array
    {
        $baseFee = $pkm?->plan_fee_amount !== null ? (float) $pkm->plan_fee_amount : null;
        $units = $pkm?->number_of_units;
        $landUse = mb_strtolower(trim(($pkm?->proposed_land_use ?? '').' '.($pkm?->permission_type ?? '')));
        $isPureResidential = (str_contains($landUse, 'kediaman') || str_contains($landUse, 'perumahan') || str_contains($landUse, 'rumah'))
            && ! str_contains($landUse, 'bercampur')
            && ! str_contains($landUse, 'perniagaan')
            && ! str_contains($landUse, 'industri');
        $isSmallResidential = $isPureResidential && $units !== null && $units >= 1 && $units <= 4;

        return $this->extensionQuote($nextSequence, $baseFee, $isSmallResidential);
    }

    public function recordPlanFee(User $actor, Application $application, array $input): void
    {
        $today = CarbonImmutable::now('Asia/Kuala_Lumpur')->toDateString();
        $data = Validator::make($input, [
            'plan_fee_amount' => ['required', 'numeric', 'min:0', 'max:999999999.99'],
            'plan_fee_paid_at' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.$today],
            'basis' => ['nullable', 'string', Rule::in(array_keys(self::BASIS_OPTIONS))],
        ], [], [
            'plan_fee_amount' => 'jumlah fi pelan (RM)',
            'plan_fee_paid_at' => 'tarikh bayaran pelan',
            'basis' => 'kategori pengiraan fi',
        ])->validateWithBag('pkmFee');

        DB::transaction(function () use ($actor, $application, $data): void {
            $pkm = PkmApplication::query()->whereKey($application->id)->lockForUpdate()->firstOrFail();
            $before = [
                'plan_fee_amount' => $pkm->plan_fee_amount !== null ? (string) $pkm->plan_fee_amount : null,
                'plan_fee_paid_at' => $pkm->plan_fee_paid_at?->toDateString(),
            ];

            $amount = round((float) $data['plan_fee_amount'], 2);
            $paidAt = filled($data['plan_fee_paid_at'] ?? null) ? $data['plan_fee_paid_at'] : null;

            $pkm->forceFill([
                'plan_fee_amount' => $amount,
                'plan_fee_paid_at' => $paidAt,
            ])->save();

            AuditLog::query()->create([
                'auditable_type' => Application::class,
                'auditable_id' => $application->id,
                'event' => 'pkm_plan_fee_recorded',
                'actor_id' => $actor->id,
                'before_values' => $before,
                'after_values' => [
                    'plan_fee_amount' => number_format($amount, 2, '.', ''),
                    'plan_fee_paid_at' => $paidAt,
                    'basis' => $data['basis'] ?? null,
                ],
                'ip_address' => request()?->ip(),
            ]);
        });
    }
}
