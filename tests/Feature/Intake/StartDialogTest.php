<?php

declare(strict_types=1);

namespace Tests\Feature\Intake;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Guided start: "Permohonan baharu" opens with two choices; the type list stays available. */
final class StartDialogTest extends TestCase
{
    use BuildsIntake, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->seedIntakeCatalogues();
    }

    public function test_dialog_offers_two_choices_and_type_list(): void
    {
        $this->actingAs($this->applicant())->get(route('portal.home'))->assertOk()
            ->assertSee('Ya, saya ada semua dokumen')
            ->assertSee(e(route('portal.drafts.create', ['mula' => 'dokumen'])), false)
            ->assertSee('Saya tidak pasti')
            ->assertSee('data-amira-intake-start', false)
            ->assertSee('Saya tahu jenis permohonan')
            ->assertSee(e(route('portal.drafts.create', ['type' => 'TEL'])), false);
    }

    public function test_drop_zone_type_is_optional(): void
    {
        $this->actingAs($this->applicant())->get(route('portal.drafts.create', ['mula' => 'dokumen']))->assertOk()
            ->assertSee('Jenis permohonan (jika tahu)')
            ->assertSee('Jika tidak dipilih, sistem akan mencadangkan jenis daripada dokumen anda.')
            ->assertDontSee('<select name="application_type_id" required>', false);
    }

    public function test_drop_page_carries_answers_from_the_questions(): void
    {
        $this->actingAs($this->applicant())->get(route('portal.drafts.create', ['type' => 'PB', 'mula' => 'dokumen',
            'prefill' => ['application_type' => 'PB', 'work_type' => 'tambahan', 'storeys' => '3', 'site_conditions' => ['lereng_bukit']]]))->assertOk()
            ->assertSee('name="answers[work_type]" value="tambahan"', false)
            ->assertSee('name="answers[storeys]" value="3"', false)
            ->assertSee('name="answers[site_conditions][]" value="lereng_bukit"', false);
    }

    public function test_not_sure_works_without_javascript(): void
    {
        $this->actingAs($this->applicant())->get(route('portal.home'))->assertOk()
            ->assertSee(e(route('portal.home', ['mula' => 'amira'])), false);
    }
}
