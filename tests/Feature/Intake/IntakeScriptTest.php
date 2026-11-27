<?php

declare(strict_types=1);

namespace Tests\Feature\Intake;

use App\Services\Intake\IntakeScript;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Guided start: AMIRA's scripted questions, resolved for the browser. */
final class IntakeScriptTest extends TestCase
{
    use BuildsIntake, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->seedIntakeCatalogues();
    }

    private function step(array $script, string $key): array
    {
        return collect($script['steps'])->firstWhere('key', $key);
    }

    public function test_building_branch_resolves_options(): void
    {
        $script = app(IntakeScript::class)->forView();
        $this->assertSame('branch', $script['steps'][0]['key']);
        $this->assertSame(['building', 'lighting', 'other'], array_column($this->step($script, 'branch')['options'], 'value'));
        $this->assertSame(array_keys(config('kaunter.work_types')), array_column($this->step($script, 'work_type')['options'], 'value'));
        $this->assertSame('building', $this->step($script, 'work_type')['when']);
        $this->assertSame(['1', '2', '3', '4', '5'], array_column($this->step($script, 'storeys')['options'], 'value'));
        $this->assertSame('number', $this->step($script, 'storeys')['input']);
        $this->assertTrue($this->step($script, 'site_conditions')['multiple']);
        $this->assertSame(['BESI', 'KONKRIT', 'SOLAR'], array_column($this->step($script, 'lighting_types')['options'], 'value'));
    }

    public function test_type_step_lists_only_catalogue_types_per_branch(): void
    {
        $byBranch = $this->step(app(IntakeScript::class)->forView(), 'application_type')['options_by_branch'];
        $this->assertEqualsCanonicalizing(['PB', 'TEL'], array_column($byBranch['building'], 'value'));
        $this->assertSame([], $byBranch['lighting'], 'LJUP has no published checklist in this test');
    }

    public function test_urls_are_given(): void
    {
        $urls = app(IntakeScript::class)->forView()['urls'];
        $this->assertSame(route('portal.intake.checklist', '__TYPE__'), $urls['checklist']);
        $this->assertSame(route('portal.drafts.drop'), $urls['drop']);
        $this->assertSame(route('portal.drafts.create'), $urls['create']);
    }

    public function test_home_panel_carries_the_script(): void
    {
        $this->actingAs($this->applicant())->get(route('portal.home'))->assertOk()
            ->assertSee('id="amira-intake-script"', false)->assertSee('data-amira-intake', false);
    }
}
