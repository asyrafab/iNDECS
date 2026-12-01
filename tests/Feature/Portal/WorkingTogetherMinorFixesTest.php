<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Models\DocumentRequirement;
use App\Models\DocumentType;
use App\Services\Portal\DocumentSharing;
use App\Services\Portal\DraftAccess;
use App\Services\Portal\DraftPartyService;
use App\Services\Precheck\DraftDocumentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** PRC-001 Part 2 deferred review minors: lock order, untyped panel, stale history, labels, suspended holder, same bytes. */
final class WorkingTogetherMinorFixesTest extends TestCase
{
    use BuildsTwoCompanyDraft, RefreshDatabase;

    private const PRIVATE_BYTES = "%PDF-1.4\n% rahsia\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n";

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLjupOfficerWorld();
        Notification::fake();
        $this->setUpTwoCompanies();
    }

    /** M-2: withdraw locks the draft then the party; accept and decline must take the same order. */
    public function test_party_decisions_lock_the_draft_before_the_party(): void
    {
        $party = app(DraftPartyService::class)->invite($this->pspHandler, $this->draft, '202001054321');

        DB::flushQueryLog();
        DB::enableQueryLog();
        app(DraftPartyService::class)->accept($this->devAdmin, $party->id);
        $locks = array_values(array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $q) => str_contains($q, 'for update')));
        DB::disableQueryLog();

        $this->assertNotEmpty($locks);
        $this->assertStringContainsString('applicant_drafts', $locks[0]);
        $this->assertSame('active', $party->fresh()->status);
    }

    /** M-4: the untyped draft's file list follows the same sharing rule as the checklist. */
    public function test_untyped_draft_panel_hides_the_other_companys_private_files(): void
    {
        $this->assignOtherParty();
        $this->draft->forceFill(['application_type_id' => null])->save();
        $this->ljupUpload($this->draft, 'pelan_lampu', null, ['item_code' => null, 'company_id' => $this->psp->id, 'shared' => false, 'original_name' => 'rahsia.pdf']);
        $this->ljupUpload($this->draft, 'gambar_tapak', null, ['item_code' => null, 'company_id' => $this->dev->id, 'original_name' => 'milik-pemaju.pdf']);

        $this->actingAs($this->devHandler)->get(route('portal.drafts.edit', $this->draft))->assertOk()
            ->assertSee('milik-pemaju.pdf')->assertDontSee('rahsia.pdf');
        $this->actingAs($this->pspHandler)->get(route('portal.drafts.edit', $this->draft))->assertOk()
            ->assertSee('milik-pemaju.pdf')->assertSee('rahsia.pdf');
    }

    /** M-5: dealing with one company's stale file clears only that company's history of the dropped item. */
    public function test_removing_a_stale_file_keeps_the_other_companys_history(): void
    {
        $this->assignOtherParty();
        $typeId = (int) DocumentType::query()->where('code', 'kej_ljup_gambar_tapak')->value('id');
        $state = fn (string $company, bool $old) => ['document_type_id' => $typeId, 'company_id' => $company, 'superseded_at' => $old ? now() : null];
        $myHistory = $this->ljupUpload($this->draft, 'item_lama', null, $state($this->dev->id, true));
        $theirHistory = $this->ljupUpload($this->draft, 'item_lama', null, $state($this->psp->id, true));
        $mine = $this->ljupUpload($this->draft, 'item_lama', null, $state($this->dev->id, false));

        app(DraftDocumentService::class)->remove($this->devHandler, $mine->fresh());

        $this->assertNull($mine->fresh());
        $this->assertNull($myHistory->fresh());
        $this->assertNotNull($theirHistory->fresh());
    }

    /** M-7: after a withdrawal the files the company left behind still carry its name. */
    public function test_files_of_a_withdrawn_company_keep_its_name(): void
    {
        $this->assignOtherParty();
        $this->ljupUpload($this->draft, 'gambar_tapak', null, ['company_id' => $this->dev->id]);
        app(DraftPartyService::class)->withdraw($this->pspAdmin, $this->draft);

        $sharing = app(DocumentSharing::class)->viewFor($this->pspHandler, $this->draft->fresh());

        $this->assertSame('Pemaju', $sharing['names'][$this->dev->id] ?? null);
        $this->assertNull($sharing['other']);
        $this->actingAs($this->pspHandler)->get(route('portal.drafts.edit', $this->draft))->assertOk()
            ->assertSee('Dimuat naik oleh Pemaju');
    }

    /** M-8: a suspended PSP cannot hold the outputs; the other, active party holds them instead. */
    public function test_a_suspended_psp_hands_holding_to_the_active_party(): void
    {
        $this->assignOtherParty();
        $access = app(DraftAccess::class);
        $this->assertSame($this->psp->id, $access->holdingCompanyId($this->draft->fresh()));

        $this->psp->forceFill(['status' => 'suspended'])->save();
        $draft = $this->draft->fresh();

        $this->assertSame($this->dev->id, $access->holdingCompanyId($draft));
        $this->assertTrue($access->holdsOutputs($this->devHandler, $draft));
        $this->assertContains($this->devAdmin->id, $access->holders($draft)->modelKeys());
        $this->assertSame($this->psp->id, $access->otherPartyId($draft));
    }

    /** M-9: bytes identical to a private file the uploader cannot see get the same answer as any other bytes. */
    public function test_same_bytes_as_a_hidden_single_file_get_the_usual_refusal(): void
    {
        $this->assignOtherParty();
        $this->ljupUpload($this->draft, 'pelan_lampu', self::PRIVATE_BYTES, ['company_id' => $this->psp->id, 'shared' => false]);

        try {
            app(DraftDocumentService::class)->upload($this->devHandler, $this->draft->fresh(), 'pelan_lampu',
                UploadedFile::fake()->createWithContent('salinan.pdf', self::PRIVATE_BYTES));
            $this->fail('The upload matched a private file the assigned company cannot see.');
        } catch (ValidationException $e) {
            $this->assertSame('Dokumen ini telah diisi oleh Perunding.', $e->errors()['file'][0]);
        }
    }

    /** M-9: in a multi-file item, a hidden private file with the same bytes does not block the upload. */
    public function test_same_bytes_as_a_hidden_multi_file_are_accepted(): void
    {
        $this->assignOtherParty();
        $typeId = (int) DocumentType::query()->where('code', 'kej_ljup_gambar_tapak')->value('id');
        DocumentRequirement::query()->where('document_type_id', $typeId)->update(['max_files' => 3]);
        $this->ljupUpload($this->draft, 'gambar_tapak', self::PRIVATE_BYTES, ['company_id' => $this->psp->id, 'shared' => false]);

        $document = app(DraftDocumentService::class)->upload($this->devHandler, $this->draft->fresh(), 'gambar_tapak',
            UploadedFile::fake()->createWithContent('salinan.pdf', self::PRIVATE_BYTES));

        $this->assertSame($this->dev->id, $document->fresh()->company_id);
    }
}
