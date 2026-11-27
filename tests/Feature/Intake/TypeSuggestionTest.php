<?php

declare(strict_types=1);

namespace Tests\Feature\Intake;

use App\Services\Precheck\DraftTypeSuggester;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Guided start: an untyped draft's files are ranked against every catalogue and a clear leader is suggested. */
final class TypeSuggestionTest extends TestCase
{
    use BuildsIntake, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->seedIntakeCatalogues();
        $this->cleanScanner();
    }

    public function test_job_stores_candidates_per_type_and_does_not_place(): void
    {
        $draft = $this->untypedDraft($this->applicant());
        $file = $this->readFile($this->inboxFile($draft, 'menara-antena.pdf'), 'PELAN MENARA ANTENA TELEKOMUNIKASI');
        $this->assertNull($file->item_code, 'an untyped draft has no checklist to place into');
        $this->assertSame('done', $file->precheck_status);
        $this->assertSame('menara', $file->type_candidates['TEL']['code']);
        $this->assertGreaterThan($file->type_candidates['PB']['score'], $file->type_candidates['TEL']['score']);
        $this->assertContains('MENARA', $file->type_candidates['TEL']['matched']);
    }

    public function test_suggests_clear_leader(): void
    {
        $draft = $this->untypedDraft($this->applicant());
        $this->readFile($this->inboxFile($draft, 'menara.pdf'), 'PELAN MENARA ANTENA');
        $this->readFile($this->inboxFile($draft, 'antena.pdf'), 'ANTENA DAN MENARA');
        $suggestion = app(DraftTypeSuggester::class)->suggest($draft->fresh());
        $this->assertSame('TEL', $suggestion['type']);
        $this->assertNotEmpty($suggestion['name']);
    }

    public function test_no_suggestion_when_close(): void
    {
        $draft = $this->untypedDraft($this->applicant());
        // Only the shared land-title item matches: both types score the same.
        $this->readFile($this->inboxFile($draft, 'geran.pdf'), 'SURAT HAKMILIK');
        $this->assertNull(app(DraftTypeSuggester::class)->suggest($draft->fresh()));
    }

    public function test_rejected_files_are_ignored(): void
    {
        $draft = $this->untypedDraft($this->applicant());
        $this->inboxFile($draft, 'menara.pdf', ['precheck_status' => 'done', 'rejected_reason' => 'Virus',
            'type_candidates' => ['TEL' => ['code' => 'menara', 'score' => 9, 'runner' => 0, 'name_score' => 3, 'matched' => ['MENARA']],
                'PB' => ['code' => 'geran', 'score' => 0, 'runner' => 0, 'name_score' => 0, 'matched' => []]]]);
        $this->assertNull(app(DraftTypeSuggester::class)->suggest($draft->fresh()));
    }
}
