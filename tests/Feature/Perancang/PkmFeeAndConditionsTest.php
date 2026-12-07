<?php

declare(strict_types=1);

namespace Tests\Feature\Perancang;

use App\Models\Application;
use App\Models\PkmCondition;
use App\Models\User;
use App\Services\Perancang\PkmFeeSchedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\PkmPayload;
use Tests\TestCase;

class PkmFeeAndConditionsTest extends TestCase
{
    use PkmPayload;
    use RefreshDatabase;

    private User $planner;

    private User $penolongPengarah;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        Carbon::setTestNow('2026-12-02 10:00:00');
        $this->planner = User::query()->where('email', 'pegawai@indecs.test')->firstOrFail();
        $this->penolongPengarah = User::factory()->create([
            'role' => 'penolong_pengarah',
            'department_id' => 'JPBD',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_fee_schedule_computes_statutory_residential_non_residential_and_jpn_2025_extension_rates(): void
    {
        $schedule = app(PkmFeeSchedule::class);

        // Primawangi sample: 43 residential units = 43 * RM 30 = RM 1,290.00
        $this->assertSame(1290.00, $schedule->residentialUnitsFee(43));

        // 250 residential units: (100 * 30) + (100 * 25) + (50 * 20) = 3000 + 2500 + 1000 = RM 6,500.00
        $this->assertSame(6500.00, $schedule->residentialUnitsFee(250));

        // Non-residential statutory block (RM 4 per 100 sqft or part thereof) vs exact proportional
        $this->assertSame(404.00, $schedule->nonResidentialFloorAreaFee(10001.0, true));
        $this->assertSame(5529.33, $schedule->nonResidentialFloorAreaFee(138233.19, false));

        // Penalty for unauthorised works (JPN Bil. 1/2025): 10x or min RM 2,000 (1 unit) / RM 10,000 (others)
        $penaltySingle = $schedule->calculatePlanFee([
            'basis' => 'kediaman_baharu',
            'units' => 1,
            'penalty_mode' => '1_unit_kediaman',
        ]);
        $this->assertSame(2000.00, $penaltySingle['amount']);

        $penaltyMulti = $schedule->calculatePlanFee([
            'basis' => 'kediaman_baharu',
            'units' => 10,
            'include_phasing' => true,
            'park_naming' => 'selepas_apdl',
            'penalty_mode' => 'lain_lain',
        ]);
        // 10 units = RM 300 -> 10x = RM 3,000 < min RM 10,000 -> RM 10,000 + RM 100 + RM 800 = RM 10,900
        $this->assertSame(10900.00, $penaltyMulti['amount']);

        // JPN Bil. 1/2025 KM extension fee schedule
        $ext1 = $schedule->extensionQuote(1, 25000.00, false);
        $this->assertSame(2500.00, $ext1['calculated_rm']); // 10% of 25,000 > RM 1,000

        $ext2 = $schedule->extensionQuote(2, 10000.00, false);
        $this->assertSame(3000.00, $ext2['calculated_rm']); // 20% of 10,000 = 2,000 < min RM 3,000

        $ext3 = $schedule->extensionQuote(3, 50000.00, false);
        $this->assertSame(15000.00, $ext3['calculated_rm']); // 30% of 50,000 > min RM 10,000
        $this->assertStringContainsString('jabatan teknikal', (string) $ext3['technical_referral_note']);

        // Small residential (<= 4 units) stays at RM 1,000 or 10% across extensions
        $ext3Small = $schedule->extensionQuote(3, 120.00, true);
        $this->assertSame(1000.00, $ext3Small['calculated_rm']);
    }

    public function test_officer_records_pkm_fee_and_extension_quote_renders_on_pkm_and_portal(): void
    {
        $this->actingAs($this->planner)->post(route('perancang.store'), $this->pkmPayload([
            'number_of_units' => 120,
            'additional_applications' => ['nama_taman_jalan'],
        ]))->assertSessionHasNoErrors();

        $application = Application::query()->latest('created_at')->latest('id')->firstOrFail();

        // Read-only Penolong Pengarah cannot record PKM fees
        $this->actingAs($this->penolongPengarah)->post(route('perancang.fee.update', $application), [
            'plan_fee_amount' => '3500.00',
        ])->assertForbidden();

        // Officer computes fee via schedule calculator (120 units = 100*30 + 20*25 = 3500 + Nama Taman sebelum APDL 200 = 3700)
        $this->actingAs($this->planner)->post(route('perancang.fee.update', $application), [
            'use_schedule_calculation' => '1',
            'basis' => 'kediaman_baharu',
            'calc_units' => 120,
            'park_naming' => 'sebelum_apdl',
            'plan_fee_paid_at' => '2026-12-01',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertDatabaseHas('perancang.app_pkm_applications', [
            'application_id' => $application->id,
            'plan_fee_amount' => '3700.00',
            'plan_fee_paid_at' => '2026-12-01',
        ]);
        $this->assertDatabaseHas('core.audit_logs', [
            'auditable_id' => $application->id,
            'event' => 'pkm_plan_fee_recorded',
        ]);

        // Record KM issue date and verify JPN Bil. 1/2025 extension 1 quote (min RM 1,000 vs 10% of 3,700 = RM 1,000.00)
        $this->actingAs($this->planner)->post(route('perancang.km.issue', $application), [
            'km_issued_on' => '2026-01-15',
        ])->assertSessionHasNoErrors();

        $this->actingAs($this->planner)->get(route('perancang.show', $application))
            ->assertOk()
            ->assertSee('RM 3,700.00')
            ->assertSee('JPN Bil. 1/2025')
            ->assertSee('RM 1,000.00');

        // Link portal developer and verify portal KM page shows JPN Bil. 1/2025 extension quote
        $developer = User::factory()->create([
            'account_type' => 'public',
            'role' => 'public_applicant',
            'department_id' => null,
            'staff_number' => null,
            'email_verified_at' => now(),
        ]);
        $this->actingAs($this->planner)->post(route('perancang.km.portal.grant', $application), [
            'email' => $developer->email,
        ])->assertSessionHasNoErrors();

        $this->actingAs($developer)->get(route('portal.km.show', $application))
            ->assertOk()
            ->assertSee('Kadar fi perlanjutan (JPN Bil. 1/2025)')
            ->assertSee('RM 1,000.00');
    }

    public function test_officer_manages_tunai_syarat_conditions_while_preserving_historical_brief_conditions(): void
    {
        $this->actingAs($this->planner)->post(route('perancang.store'), $this->pkmPayload())->assertSessionHasNoErrors();
        $application = Application::query()->latest('created_at')->latest('id')->firstOrFail();

        // Seed an immutable historical brief-extracted condition
        $briefCondition = PkmCondition::query()->create([
            'application_id' => $application->id,
            'source' => 'brief',
            'condition_number' => 1,
            'condition_text' => 'Syarat asal kertas kerja brif MJKP.',
        ]);

        // Penolong Pengarah cannot mutate conditions
        $this->actingAs($this->penolongPengarah)->post(route('perancang.conditions.catalogue', $application), [
            'codes' => ['TS-001'],
        ])->assertForbidden();

        // Officer adds standard Tunai Syarat clauses (deduplicating repeated codes on re-submit)
        $this->actingAs($this->planner)->post(route('perancang.conditions.catalogue', $application), [
            'codes' => ['TS-001', 'TS-003'],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->actingAs($this->planner)->post(route('perancang.conditions.catalogue', $application), [
            'codes' => ['TS-001'],
        ])->assertRedirect()->assertSessionHasNoErrors();

        // Officer adds a custom condition
        $this->actingAs($this->planner)->post(route('perancang.conditions.store', $application), [
            'condition_text' => 'Pemaju hendaklah menaik taraf persimpangan keluar masuk utama.',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $conditions = PkmCondition::query()->where('application_id', $application->id)->orderBy('condition_number')->get();
        $this->assertCount(4, $conditions);
        $this->assertSame([1, 2, 3, 4], $conditions->pluck('condition_number')->all());

        // Historical brief condition cannot be removed
        $this->actingAs($this->planner)->delete(route('perancang.conditions.destroy', [$application, $briefCondition]))
            ->assertSessionHasErrorsIn('pkmConditions', 'condition');
        $this->assertDatabaseHas('perancang.app_pkm_conditions', ['id' => $briefCondition->id]);

        // Officer-added Tunai Syarat condition can be removed and renumbers remaining rows sequentially
        $removable = $conditions->firstWhere('source', 'tunai_syarat');
        $this->actingAs($this->planner)->delete(route('perancang.conditions.destroy', [$application, $removable]))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $after = PkmCondition::query()->where('application_id', $application->id)->orderBy('condition_number')->get();
        $this->assertCount(3, $after);
        $this->assertSame([1, 2, 3], $after->pluck('condition_number')->all());
    }
}
