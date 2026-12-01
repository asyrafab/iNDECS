<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Models\ApplicantDraftDocument;
use App\Services\Precheck\DraftDocumentPlacer;
use App\Services\Precheck\DraftDocumentService;
use App\Services\Precheck\DraftDropService;
use App\Services\Precheck\DraftPrefiller;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/** PRC-001 Part 2 Task 4: the assigned company uploads, but never displaces or removes the registering company's files. */
final class AssignedPartyUploadTest extends TestCase
{
    use BuildsTwoCompanyDraft, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLjupOfficerWorld();
        Notification::fake();
        $this->setUpTwoCompanies();
        $this->assignOtherParty();
    }

    private function pdf(string $marker): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($marker.'.pdf', "%PDF-1.4\n% {$marker}\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n");
    }

    private function upload($user, string $code, string $marker): ApplicantDraftDocument
    {
        return app(DraftDocumentService::class)->upload($user, $this->draft->fresh(), $code, $this->pdf($marker));
    }

    public function test_assigned_upload_is_stamped_with_its_company_and_shared(): void
    {
        $document = $this->upload($this->devHandler, 'gambar_tapak', 'pemaju');

        $this->assertSame($this->dev->id, $document->fresh()->company_id);
        $this->assertTrue($document->fresh()->shared);
        $this->assertSame($this->devHandler->id, $document->fresh()->uploaded_by);
        $this->assertSame($this->psp->id, $this->upload($this->pspHandler, 'pelan_lampu', 'perunding')->fresh()->company_id);
    }

    public function test_drop_is_stamped_with_the_uploaders_company(): void
    {
        app(DraftDropService::class)->accept($this->devHandler, $this->draft->fresh(), $this->pdf('jatuh'));

        $this->assertSame($this->dev->id, ApplicantDraftDocument::query()->where('draft_id', $this->draft->id)->sole()->company_id);
    }

    public function test_assigned_cannot_replace_registering_file_in_single_file_item(): void
    {
        $registering = $this->upload($this->pspHandler, 'pelan_lampu', 'perunding');

        try {
            $this->upload($this->devHandler, 'pelan_lampu', 'pemaju');
            $this->fail('The assigned company replaced the registering company\'s file.');
        } catch (ValidationException $e) {
            $this->assertSame('Dokumen ini telah diisi oleh Perunding.', $e->errors()['file'][0]);
        }
        $this->assertNull($registering->fresh()->superseded_at);
        $this->assertSame(1, ApplicantDraftDocument::query()->where('draft_id', $this->draft->id)->count());
    }

    public function test_registering_upload_supersedes_assigned_file(): void
    {
        $assigned = $this->upload($this->devHandler, 'pelan_lampu', 'pemaju');

        $this->upload($this->pspHandler, 'pelan_lampu', 'perunding');

        $this->assertNotNull($assigned->fresh()->superseded_at);
    }

    public function test_assigned_replaces_its_own_file(): void
    {
        $first = $this->upload($this->devHandler, 'pelan_lampu', 'pemaju-1');

        $this->upload($this->devAdmin, 'pelan_lampu', 'pemaju-2');

        $this->assertNotNull($first->fresh()->superseded_at);
    }

    public function test_assigned_cannot_remove_or_place_registering_files(): void
    {
        app(DraftDropService::class)->accept($this->pspHandler, $this->draft->fresh(), $this->pdf('dulang'));
        $tray = ApplicantDraftDocument::query()->where('draft_id', $this->draft->id)->sole();
        $tray->forceFill(['scan_pending' => false])->save();

        $this->actingAs($this->devHandler)->delete(route('portal.drafts.documents.remove', [$this->draft, $tray]))->assertForbidden();
        $this->actingAs($this->devHandler)->post(route('portal.drafts.documents.assign', [$this->draft, $tray]), ['item_code' => 'gambar_tapak'])->assertForbidden();
        $this->assertNotNull($tray->fresh());
        $this->assertNull($tray->fresh()->item_code);
    }

    public function test_registering_can_remove_assigned_tray_file(): void
    {
        app(DraftDropService::class)->accept($this->devHandler, $this->draft->fresh(), $this->pdf('dulang-pemaju'));
        $tray = ApplicantDraftDocument::query()->where('draft_id', $this->draft->id)->sole();

        $this->actingAs($this->pspHandler)->delete(route('portal.drafts.documents.remove', [$this->draft, $tray]))->assertRedirect();

        $this->assertNull($tray->fresh());
    }

    public function test_manual_place_by_assigned_cannot_displace_registering_file(): void
    {
        $this->upload($this->pspHandler, 'pelan_lampu', 'perunding');
        app(DraftDropService::class)->accept($this->devHandler, $this->draft->fresh(), $this->pdf('pemaju-dulang'));
        $tray = ApplicantDraftDocument::query()->where('draft_id', $this->draft->id)->whereNull('item_code')->sole();

        $this->expectException(ValidationException::class);
        app(DraftDocumentPlacer::class)->place($tray, 'pelan_lampu', 'manual');
    }

    public function test_auto_place_never_displaces_registering_file_for_assigned_drop(): void
    {
        $registering = $this->ljupUpload($this->draft, 'pelan_lampu', null, ['company_id' => $this->psp->id, 'sort_source' => 'auto', 'sort_score' => 1, 'confirmed_at' => null]);
        app(DraftDropService::class)->accept($this->devHandler, $this->draft->fresh(), $this->pdf('pemaju-auto'));
        $drop = ApplicantDraftDocument::query()->where('draft_id', $this->draft->id)->whereNull('item_code')->sole();

        $placed = app(DraftDocumentPlacer::class)->autoPlace($drop, [['code' => 'pelan_lampu', 'score' => 99, 'name_score' => 5]]);

        $this->assertFalse($placed);
        $this->assertSame('pelan_lampu', $registering->fresh()->item_code);
        $this->assertNull($drop->fresh()->item_code);
    }

    public function test_assigned_upload_refused_outside_editable_window(): void
    {
        $this->ljupUpload($this->draft, 'pelan_lampu', null, ['company_id' => $this->psp->id]);
        $this->ljupUpload($this->draft, 'laporan_fotometrik', null, ['company_id' => $this->psp->id]);
        $this->paidLjup($this->draft, handOver: true);

        try {
            $this->upload($this->devHandler, 'gambar_tapak', 'lewat');
            $this->fail('Upload accepted after the draft was locked.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
            $this->assertSame('Draf dikunci semasa semakan AIRS.', $e->getMessage());
        }
    }

    public function test_prefill_ignores_assigned_company_documents(): void
    {
        $document = $this->upload($this->devHandler, 'gambar_tapak', 'prefill');
        $this->draft->forceFill(['title_provisional' => true])->save();

        $this->assertFalse(app(DraftPrefiller::class)->apply($document->fresh(), ['title' => 'Tajuk Pemaju']));
        $this->assertSame('Lampu jalan Taman Uji', $this->draft->fresh()->title);
    }
}
