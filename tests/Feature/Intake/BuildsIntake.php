<?php

declare(strict_types=1);

namespace Tests\Feature\Intake;

use App\Contracts\DocumentScanner;
use App\Contracts\TextExtractor;
use App\Jobs\PrecheckDraftDocument;
use App\Models\ApplicantDraft;
use App\Models\ApplicantDraftDocument;
use App\Models\User;
use App\Services\BangunanDocumentCatalogueService;
use App\Services\Precheck\DraftDropService;
use App\Services\Precheck\ExtractedText;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Precheck\BuildsPrecheck;

/** Guided start (2026-11-19): two catalogues that differ by one distinctive item each. Requires $this->seed(). */
trait BuildsIntake
{
    use BuildsPrecheck;

    protected function seedIntakeCatalogues(): void
    {
        $admin = User::factory()->create(['department_id' => 'JBANG', 'role' => 'system_admin']);
        app(BangunanDocumentCatalogueService::class)->publish('TEL', ['version' => 0, 'source_reference' => 'Ujian TEL', 'items' => [
            ['code' => 'geran', 'name' => 'Geran tanah', 'is_required' => true, 'precheck_keywords' => ['HAKMILIK']],
            ['code' => 'menara', 'name' => 'Pelan menara', 'is_required' => true, 'precheck_keywords' => ['MENARA', 'ANTENA']],
            ['code' => 'pelan_struktur', 'name' => 'Pelan struktur', 'is_required' => true, 'conditions' => ['storeys_min' => 3]],
        ]], $admin);
        app(BangunanDocumentCatalogueService::class)->publish('PB', ['version' => 0, 'source_reference' => 'Ujian PB', 'items' => [
            ['code' => 'geran', 'name' => 'Geran tanah', 'is_required' => true, 'precheck_keywords' => ['HAKMILIK']],
            ['code' => 'pelan_bangunan', 'name' => 'Pelan bangunan', 'is_required' => true, 'precheck_keywords' => ['ARKITEK', 'PELAN BANGUNAN']],
        ]], $admin);
    }

    protected function cleanScanner(): void
    {
        $this->app->instance(DocumentScanner::class, new class implements DocumentScanner
        {
            public function assertClean(string $path): void {}
        });
    }

    protected function untypedDraft(User $owner, array $answers = []): ApplicantDraft
    {
        return app(DraftDropService::class)->createDraft($owner, null, $answers);
    }

    /** A dropped file waiting in the draft's inbox, as the drop service stores it. */
    protected function inboxFile(ApplicantDraft $draft, string $name, array $state = []): ApplicantDraftDocument
    {
        Storage::fake('local');
        $path = "drafts/{$draft->id}/inbox/".uniqid().'.pdf';
        Storage::disk('local')->put($path, "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n");
        $document = new ApplicantDraftDocument;
        $document->forceFill(array_replace(['draft_id' => $draft->id, 'item_code' => null, 'document_type_id' => null, 'sequence' => 0,
            'original_name' => $name, 'path' => $path, 'mime' => 'application/pdf', 'size_bytes' => 100,
            'sha256' => hash('sha256', uniqid('', true)), 'uploaded_by' => $draft->user_id,
            'precheck_status' => 'pending', 'scan_pending' => false], $state))->save();

        return $document;
    }

    protected function readFile(ApplicantDraftDocument $document, string $text): ApplicantDraftDocument
    {
        $fake = new class(new ExtractedText($text)) implements TextExtractor
        {
            public function __construct(private ExtractedText $result) {}

            public function extract(string $absolutePath, string $mime): ExtractedText
            {
                return $this->result;
            }
        };
        $this->app->instance(TextExtractor::class, $fake);
        (new PrecheckDraftDocument($document->id, true))->handle($fake);

        return $document->fresh();
    }
}
