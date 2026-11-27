<?php

declare(strict_types=1);

namespace Tests\Feature\Intake;

use App\Services\Checklist\ChecklistSheet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Guided start: the general and tailored required-document checklist, as data, JSON and a print page. */
final class ChecklistSheetTest extends TestCase
{
    use BuildsIntake, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->seedIntakeCatalogues();
    }

    private function item(array $sheet, string $code): ?array
    {
        return collect($sheet['items'])->firstWhere('code', $code);
    }

    public function test_general_lists_all_with_conditions(): void
    {
        $sheet = app(ChecklistSheet::class)->for('TEL', null);
        $this->assertSame('always', $this->item($sheet, 'geran')['status']);
        $this->assertSame('maybe', $this->item($sheet, 'pelan_struktur')['status']);
        $this->assertSame('Wajib jika: 3 tingkat ke atas', $this->item($sheet, 'pelan_struktur')['condition']);
        $this->assertSame(1, $sheet['catalogue']['version']);
        $this->assertSame('Ujian TEL', $sheet['catalogue']['source']);
    }

    public function test_tailored_three_storeys_applies(): void
    {
        $this->assertSame('applies', $this->item(app(ChecklistSheet::class)->for('TEL', ['storeys' => 3]), 'pelan_struktur')['status']);
    }

    public function test_tailored_two_storeys_leaves_it_out(): void
    {
        $this->assertNull($this->item(app(ChecklistSheet::class)->for('TEL', ['storeys' => 2]), 'pelan_struktur'));
    }

    public function test_skipped_storeys_marks_structure_plan_maybe(): void
    {
        $this->assertSame('maybe', $this->item(app(ChecklistSheet::class)->for('TEL', ['work_type' => 'baharu']), 'pelan_struktur')['status']);
    }

    public function test_unknown_type_404(): void
    {
        $this->actingAs($this->applicant())->get(route('portal.checklist', 'XX'))->assertNotFound();
    }

    public function test_type_without_catalogue_404(): void
    {
        $this->actingAs($this->applicant())->get(route('portal.checklist', 'PKM'))->assertNotFound();
    }

    public function test_print_page_shows_catalogue_and_print_button(): void
    {
        $this->actingAs($this->applicant())->get(route('portal.checklist', ['TEL', 'a' => 1, 'storeys' => 4]))->assertOk()
            ->assertSee('Senarai semak dokumen')->assertSee('Pelan struktur')->assertSee('Cetak / Simpan PDF')
            ->assertSee('Katalog versi 1')->assertSee('Ujian TEL')->assertDontSee('Mungkin diperlukan');
    }

    public function test_json_endpoint_returns_items_and_print_url(): void
    {
        $this->actingAs($this->applicant())->getJson(route('portal.intake.checklist', ['TEL', 'a' => 1, 'storeys' => '2', 'site_conditions' => 'tiada']))
            ->assertOk()
            ->assertJsonPath('type.id', 'TEL')
            ->assertJsonMissing(['code' => 'pelan_struktur'])
            ->assertJsonPath('print_url', route('portal.checklist', ['TEL', 'a' => 1, 'storeys' => 2, 'site_conditions' => 'tiada']));
    }

    public function test_forged_answers_are_ignored(): void
    {
        $this->actingAs($this->applicant())->getJson(route('portal.intake.checklist', ['TEL', 'a' => 1, 'storeys' => '999', 'work_type' => 'istana']))
            ->assertOk()->assertJsonPath('items.2.status', 'maybe');
    }

    public function test_home_download_dialog_links_checklist(): void
    {
        $this->actingAs($this->applicant())->get(route('portal.home'))->assertOk()->assertSee(route('portal.checklist', 'TEL'), false);
    }

    public function test_draft_page_links_tailored_checklist(): void
    {
        $user = $this->applicant();
        $draft = $this->telDraft($user, ['storeys' => 3]);
        $this->actingAs($user)->get(route('portal.drafts.edit', $draft))->assertOk()
            ->assertSee(e(route('portal.checklist', ['TEL', 'a' => 1, 'storeys' => 3])), false)->assertSee('Muat turun senarai semak');
    }
}
