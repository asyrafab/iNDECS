<?php

declare(strict_types=1);

namespace Tests\Feature\Intake;

use App\Enums\PrecheckLabel;
use App\Models\ApplicantDraft;
use App\Services\PaidCheck\CheckPaymentService;
use App\Services\Precheck\DraftChecklist;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Guided start: drafts may begin without an application type; the PSP confirms the type later. */
final class UntypedDraftTest extends TestCase
{
    use BuildsIntake, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->seedIntakeCatalogues();
        $this->cleanScanner();
    }

    private function candidates(string $code, int $score, array $matched): array
    {
        return ['TEL' => ['code' => $code, 'score' => $score, 'runner' => 0, 'name_score' => 3, 'matched' => $matched],
            'PB' => ['code' => 'geran', 'score' => 0, 'runner' => 0, 'name_score' => 0, 'matched' => []]];
    }

    public function test_drop_without_type_creates_untyped_draft(): void
    {
        Queue::fake();
        $user = $this->applicant();
        $response = $this->actingAs($user)->post(route('portal.drafts.drop'), ['files' => [UploadedFile::fake()->createWithContent('menara.pdf', "%PDF-1.4\n%%EOF\n")]]);
        $draft = ApplicantDraft::query()->ownedBy($user)->sole();
        $response->assertRedirect(route('portal.drafts.edit', $draft).'#dokumen');
        $this->assertNull($draft->application_type_id);
        $this->assertSame(1, $draft->documents()->whereNull('item_code')->count());
    }

    public function test_home_board_renders(): void
    {
        $user = $this->applicant();
        $this->untypedDraft($user);
        $this->actingAs($user)->get(route('portal.home'))->assertOk()->assertSee('Jenis belum ditentukan');
    }

    public function test_draft_list_renders(): void
    {
        $user = $this->applicant();
        $this->untypedDraft($user);
        $this->actingAs($user)->get(route('portal.drafts.index'))->assertOk()->assertSee('Jenis belum ditentukan');
    }

    public function test_edit_page_renders_pending_type_with_suggestion(): void
    {
        $user = $this->applicant();
        $draft = $this->untypedDraft($user);
        $this->inboxFile($draft, 'menara.pdf', ['precheck_status' => 'done', 'type_candidates' => $this->candidates('menara', 9, ['MENARA'])]);
        $this->actingAs($user)->get(route('portal.drafts.edit', $draft))->assertOk()
            ->assertSee('Jenis permohonan belum ditentukan')
            ->assertSee('Dokumen anda paling sepadan dengan')
            ->assertSee(route('portal.drafts.type.confirm', $draft), false)
            ->assertSee('menara.pdf');
    }

    public function test_page_keeps_its_refresh_hook_after_files_are_read(): void
    {
        // The auto-refresh replaces the section with the fetched one found by data-precheck-url; it must always be there.
        $user = $this->applicant();
        $draft = $this->untypedDraft($user);
        $this->inboxFile($draft, 'geran.pdf', ['precheck_status' => 'done']);
        $this->actingAs($user)->get(route('portal.drafts.edit', $draft))->assertOk()
            ->assertSee('data-precheck-url="'.route('portal.drafts.edit', $draft).'"', false)
            ->assertDontSee('data-precheck-pending', false);
    }

    public function test_details_form_on_untyped_draft_keeps_type_for_confirm(): void
    {
        // Review fix: saving the title must not set the type behind DraftTypeService's back.
        $user = $this->applicant();
        $draft = $this->untypedDraft($user);
        $draft->forceFill(['intake_answers' => ['storeys' => 3]])->save();
        $this->actingAs($user)->get(route('portal.drafts.edit', $draft))->assertOk()
            ->assertSee('Jenis permohonan belum ditentukan. Tetapkan jenis di bahagian dokumen di bawah.');
        $this->put(route('portal.drafts.update', $draft), ['version' => $draft->version, 'application_type_id' => 'PB',
            'title' => 'Menara baharu Lot 9', 'storeys' => 5])->assertRedirect();
        $draft = ApplicantDraft::query()->findOrFail($draft->id);
        $this->assertNull($draft->application_type_id);
        $this->assertSame('Menara baharu Lot 9', $draft->title);
        $this->assertEquals(['storeys' => 3], $draft->intake_answers);
        $this->post(route('portal.drafts.type.confirm', $draft), ['application_type_id' => 'TEL'])->assertSessionHasNoErrors();
        $this->assertSame(3, $draft->fresh()->storeys);
    }

    public function test_payment_is_refused_for_untyped(): void
    {
        $user = $this->applicant();
        $draft = $this->untypedDraft($user);
        try {
            app(CheckPaymentService::class)->start($user, $draft, true);
            $this->fail('Payment started for an untyped draft.');
        } catch (ValidationException $exception) {
            $this->assertContains('Tetapkan jenis permohonan dahulu.', collect($exception->errors())->flatten()->all());
        }
    }

    public function test_confirm_sets_type_records_revision_and_places_files(): void
    {
        $user = $this->applicant();
        $draft = $this->untypedDraft($user);
        $file = $this->inboxFile($draft, 'menara.pdf', ['precheck_status' => 'done', 'readable' => true, 'text_chars' => 200,
            'type_candidates' => $this->candidates('menara', 9, ['MENARA'])]);
        $this->actingAs($user)->post(route('portal.drafts.type.confirm', $draft), ['application_type_id' => 'TEL'])
            ->assertRedirect(route('portal.drafts.edit', $draft).'#dokumen');
        $draft->refresh();
        $this->assertSame('TEL', $draft->application_type_id);
        $this->assertSame(2, $draft->version);
        $this->assertSame(2, DB::table('core.applicant_draft_revisions')->where('draft_id', $draft->id)->count());
        $this->assertSame('menara', $file->fresh()->item_code);
        $item = collect(app(DraftChecklist::class)->for($draft)['items'])->firstWhere('code', 'menara');
        $this->assertSame(PrecheckLabel::Attached, $item['label'], 'kept keywords give the proper label without re-reading');
    }

    public function test_confirm_by_other_user_is_404(): void
    {
        $draft = $this->untypedDraft($this->applicant('pemilik@example.test'));
        $this->actingAs($this->applicant('lain@example.test'))->post(route('portal.drafts.type.confirm', $draft), ['application_type_id' => 'TEL'])->assertNotFound();
    }

    public function test_confirm_twice_is_refused(): void
    {
        $user = $this->applicant();
        $draft = $this->untypedDraft($user);
        $this->actingAs($user)->post(route('portal.drafts.type.confirm', $draft), ['application_type_id' => 'TEL']);
        $this->post(route('portal.drafts.type.confirm', $draft), ['application_type_id' => 'PB'])->assertSessionHasErrors('application_type_id');
        $this->assertSame('TEL', $draft->fresh()->application_type_id);
    }

    public function test_type_without_catalogue_is_refused(): void
    {
        $user = $this->applicant();
        $draft = $this->untypedDraft($user);
        $this->actingAs($user)->post(route('portal.drafts.type.confirm', $draft), ['application_type_id' => 'PKM'])->assertSessionHasErrors('application_type_id');
    }

    public function test_pending_file_places_itself_after_type_is_confirmed(): void
    {
        $user = $this->applicant();
        $draft = $this->untypedDraft($user);
        $file = $this->inboxFile($draft, 'menara.pdf');
        $this->actingAs($user)->post(route('portal.drafts.type.confirm', $draft), ['application_type_id' => 'TEL']);
        $this->assertNull($file->fresh()->item_code, 'still being read');
        $this->assertSame('menara', $this->readFile($file, 'PELAN MENARA ANTENA')->item_code);
    }
}
