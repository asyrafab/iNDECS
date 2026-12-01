<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Airs\Models\GeneratedReport;
use App\Models\AmiraConversation;
use App\Models\ApplicantDraftDocument;
use App\Models\ApplicationDocument;
use App\Models\AuditLog;
use App\Services\Amira\ContextBuilder;
use App\Services\Kejuruteraan\OfficerCheckPresenter;
use App\Services\Portal\DocumentSharing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/** PRC-001 Part 2 Task 5: the registering company keeps its own files private from the assigned company, everywhere. */
final class DocumentSharingTest extends TestCase
{
    use BuildsTwoCompanyDraft, RefreshDatabase;

    private ApplicantDraftDocument $private;

    private ApplicantDraftDocument $devFile;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLjupOfficerWorld();
        Notification::fake();
        $this->setUpTwoCompanies();
        $this->assignOtherParty();
        $this->private = $this->ljupUpload($this->draft, 'pelan_lampu', null,
            ['company_id' => $this->psp->id, 'original_name' => 'rahsia-perunding.pdf', 'uploaded_by' => $this->pspHandler->id]);
        $this->devFile = $this->ljupUpload($this->draft, 'laporan_fotometrik', null,
            ['company_id' => $this->dev->id, 'original_name' => 'fotometrik-pemaju.pdf', 'uploaded_by' => $this->devHandler->id]);
        app(DocumentSharing::class)->set($this->pspHandler, $this->private, false);
    }

    private function assertHttp(callable $call, int $status): void
    {
        try {
            $call();
            $this->fail("Expected HTTP {$status}.");
        } catch (HttpException $e) {
            $this->assertSame($status, $e->getStatusCode());
        }
    }

    public function test_private_file_hidden_from_assigned_checklist_and_polling_fragment(): void
    {
        foreach ([route('portal.drafts.edit', $this->draft), route('portal.drafts.checklist', $this->draft)] as $url) {
            $this->actingAs($this->devHandler)->get($url)->assertOk()
                ->assertDontSee('rahsia-perunding.pdf')->assertSee('Telah diisi oleh Perunding')->assertSee('fotometrik-pemaju.pdf');
        }
        $this->actingAs($this->pspHandler)->get(route('portal.drafts.edit', $this->draft))
            ->assertSee('rahsia-perunding.pdf')->assertSee('fotometrik-pemaju.pdf');
    }

    public function test_private_file_download_is_404_for_assigned(): void
    {
        $this->actingAs($this->devHandler)->get(route('portal.drafts.documents.download', [$this->draft, $this->private]))->assertNotFound();
        $this->actingAs($this->pspHandler)->get(route('portal.drafts.documents.download', [$this->draft, $this->private]))->assertOk();
    }

    public function test_private_tray_file_hidden_from_assigned(): void
    {
        $tray = $this->ljupUpload($this->draft, 'gambar_tapak', null, ['company_id' => $this->psp->id, 'original_name' => 'dulang-rahsia.pdf']);
        $tray->forceFill(['item_code' => null, 'document_type_id' => null, 'sequence' => 0])->save();
        app(DocumentSharing::class)->set($this->pspAdmin, $tray, false);

        $this->actingAs($this->devHandler)->get(route('portal.drafts.edit', $this->draft))->assertDontSee('dulang-rahsia.pdf');
        $this->actingAs($this->pspHandler)->get(route('portal.drafts.edit', $this->draft))->assertSee('dulang-rahsia.pdf');
    }

    public function test_assigned_files_are_always_shared_and_cannot_be_toggled(): void
    {
        $this->assertHttp(fn () => app(DocumentSharing::class)->set($this->devHandler, $this->devFile, false), 403);
        $this->assertHttp(fn () => app(DocumentSharing::class)->set($this->pspHandler, $this->devFile, false), 403);
        $this->actingAs($this->devHandler)->post(route('portal.drafts.documents.sharing', [$this->draft, $this->private]), ['shared' => '1'])->assertForbidden();

        $this->assertTrue($this->devFile->fresh()->shared);
        $this->assertFalse($this->private->fresh()->shared);
    }

    public function test_toggle_is_audited_and_shows_recall_warning(): void
    {
        $this->actingAs($this->pspHandler)->post(route('portal.drafts.documents.sharing', [$this->draft, $this->private]), ['shared' => '1'])
            ->assertRedirect(route('portal.drafts.edit', $this->draft).'#dokumen');

        $this->assertTrue($this->private->fresh()->shared);
        $events = AuditLog::query()->where('event', 'draft_document_sharing_changed')->orderBy('id')->get();
        $this->assertCount(2, $events);
        $this->assertSame(['shared' => true], $events->last()->after_values);
        $this->actingAs($this->pspHandler)->get(route('portal.drafts.edit', $this->draft))
            ->assertSee('Dikongsi dengan Pemaju')->assertSee('Menukar kepada peribadi tidak menarik balik salinan yang telah dimuat turun.')
            ->assertSee(route('portal.drafts.documents.sharing', [$this->draft, $this->private]), false);
    }

    public function test_sharing_carries_to_application_documents_and_later_toggles_follow(): void
    {
        [$application] = $this->paidLjup($this->draft, handOver: false);
        $copy = ApplicationDocument::query()->where('application_id', $application->id)->where('draft_document_id', $this->private->id)->sole();
        $this->assertFalse($copy->portal_shared);
        $this->assertSame($this->psp->id, $copy->portal_company_id);
        $devCopy = ApplicationDocument::query()->where('application_id', $application->id)->where('draft_document_id', $this->devFile->id)->sole();
        $this->assertTrue($devCopy->portal_shared);
        $this->assertSame($this->dev->id, $devCopy->portal_company_id);

        app(DocumentSharing::class)->set($this->pspHandler, $this->private->fresh(), true);

        $this->assertTrue($copy->fresh()->portal_shared);
    }

    public function test_airs_result_hides_private_evidence_and_document_route_from_assigned(): void
    {
        [$application] = $this->paidLjup($this->draft, handOver: false);
        $copy = ApplicationDocument::query()->where('application_id', $application->id)->where('draft_document_id', $this->private->id)->sole();
        $report = GeneratedReport::query()->latest('id')->firstOrFail();
        $json = $report->report_json;
        $json['sections'][] = ['title' => 'Ujian', 'findings' => [['title' => 'Bukti rahsia', 'status' => 'DITUNAIKAN',
            'evidence' => [['document' => 'rahsia-perunding.pdf', 'page' => 1, 'source_document_id' => $copy->id]]]]];
        $report->forceFill(['report_json' => $json])->save();
        $evidenceUrl = route('portal.drafts.check.document', [$this->draft, $copy->id]);

        $this->actingAs($this->devHandler)->get(route('portal.drafts.check', $this->draft))->assertOk()
            ->assertSee('Bukti rahsia')->assertDontSee($evidenceUrl, false)->assertDontSee('rahsia-perunding.pdf');
        $this->actingAs($this->pspHandler)->get(route('portal.drafts.check', $this->draft))->assertSee($evidenceUrl, false);
        $this->actingAs($this->devHandler)->get($evidenceUrl)->assertNotFound();
        $this->actingAs($this->pspHandler)->get($evidenceUrl)->assertOk();
    }

    public function test_amira_context_for_assigned_excludes_private_file(): void
    {
        $conversation = AmiraConversation::query()->create(['user_id' => $this->devHandler->id, 'draft_id' => $this->draft->id]);
        $conversation->messages()->create(['role' => 'psp', 'body' => 'Apa yang tinggal?']);

        $context = json_encode(app(ContextBuilder::class)->for($conversation->fresh()));

        $this->assertStringNotContainsString('rahsia-perunding.pdf', $context);
        $this->assertStringContainsString('fotometrik-pemaju.pdf', $context);
    }

    public function test_download_by_party_is_audited(): void
    {
        app(DocumentSharing::class)->set($this->pspHandler, $this->private, true);

        $this->actingAs($this->devHandler)->get(route('portal.drafts.documents.download', [$this->draft, $this->private]))->assertOk();
        $this->actingAs($this->devHandler)->get(route('portal.drafts.documents.download', [$this->draft, $this->devFile]))->assertOk();

        $this->assertSame(1, AuditLog::query()->where('event', 'draft_document_downloaded_by_party')->count());
    }

    public function test_assigned_side_sees_particulars_read_only_without_prefill_sources(): void
    {
        $this->draft->forceFill(['prefill_sources' => ['title' => ['document_id' => $this->private->id, 'name' => 'rahsia-perunding.pdf', 'preferred' => false]]])->save();

        $this->actingAs($this->devHandler)->get(route('portal.drafts.edit', $this->draft))->assertOk()
            ->assertDontSee('rahsia-perunding.pdf')->assertDontSee('Simpan draf')->assertSee('Butiran draf diisi oleh Perunding');
    }

    public function test_officer_view_unchanged_and_shows_uploader_company(): void
    {
        [$application] = $this->paidLjup($this->draft, handOver: true);

        $documents = app(OfficerCheckPresenter::class)->for($application)['checks'][0]['documents'];
        $private = collect($documents)->firstWhere('name', 'rahsia-perunding.pdf');
        $this->assertNotNull($private);
        $this->assertSame('Perunding', $private['company']);
        $this->actingAs($this->engineer())->get(route('kejuruteraan.show', $application))->assertOk()
            ->assertSee('rahsia-perunding.pdf')->assertSee('Perunding');
    }

    public function test_personal_draft_has_no_sharing_controls(): void
    {
        $solo = $this->applicant('solo@example.test');
        $draft = $this->ljupDraft($solo);
        $file = $this->ljupUpload($draft, 'pelan_lampu');

        $this->actingAs($solo)->get(route('portal.drafts.edit', $draft))->assertOk()
            ->assertDontSee(route('portal.drafts.documents.sharing', [$draft, $file]), false)->assertDontSee('Peribadi');
    }
}
