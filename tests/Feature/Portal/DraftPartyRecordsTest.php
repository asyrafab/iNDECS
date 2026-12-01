<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Models\ApplicantDraft;
use App\Models\Company;
use App\Models\DraftParty;
use App\Models\User;
use App\Services\Portal\CompanyService;
use App\Services\Portal\DraftAccess;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Kejuruteraan\BuildsHandedOverLjup;
use Tests\TestCase;

/** PRC-001 Part 2 Task 1: the assigned party, handler company, document sharing and release records. */
final class DraftPartyRecordsTest extends TestCase
{
    use BuildsHandedOverLjup, RefreshDatabase;

    private User $admin;

    private Company $psp;

    private Company $developer;

    private ApplicantDraft $draft;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLjupOfficerWorld();
        Notification::fake();
        $this->admin = $this->applicant('admin@psp.test');
        $this->psp = app(CompanyService::class)->register($this->admin, 'psp', 'Perunding', '202001012345');
        $this->developer = app(CompanyService::class)->register($this->applicant('admin@pemaju.test'), 'developer', 'Pemaju', '202001054321');
        $this->draft = $this->ljupDraft($this->admin);
        app(DraftAccess::class)->attachNewDraft($this->admin, $this->draft);
        $this->draft->refresh();
    }

    private function party(string $status): DraftParty
    {
        $party = new DraftParty;
        $party->forceFill(['draft_id' => $this->draft->id, 'company_id' => $this->developer->id, 'status' => $status,
            'invited_by' => $this->admin->id])->save();

        return $party;
    }

    public function test_one_live_assignment_per_draft(): void
    {
        $this->party('declined');
        $this->party('invited');

        $this->expectException(UniqueConstraintViolationException::class);
        $this->party('invited');
    }

    /** Rolls back this feature's three migrations by file: a count would shift as later migrations are added. */
    private function rollBackPartTwo(): void
    {
        Artisan::call('migrate:rollback', ['--path' => [
            'database/migrations/2026_12_01_000100_create_draft_parties.php',
            'database/migrations/2026_12_01_000200_add_sharing_to_documents.php',
            'database/migrations/2026_12_01_000300_create_output_releases.php',
        ]]);
    }

    public function test_backfill_sets_handler_and_document_company(): void
    {
        $this->rollBackPartTwo();
        $this->ljupUpload($this->draft, 'pelan_lampu');
        Artisan::call('migrate');

        $this->assertSame($this->psp->id, DB::table('core.draft_handlers')->where('draft_id', $this->draft->id)->value('company_id'));
        $document = DB::table('core.applicant_draft_documents')->where('draft_id', $this->draft->id)->sole();
        $this->assertSame($this->psp->id, $document->company_id);
        $this->assertTrue((bool) $document->shared);
    }

    public function test_rollback_drops_new_tables_and_columns(): void
    {
        $this->rollBackPartTwo();

        $this->assertFalse(Schema::hasTable('core.draft_parties'));
        $this->assertFalse(Schema::hasTable('core.output_releases'));
        $this->assertFalse(Schema::hasColumn('core.applicant_draft_documents', 'shared'));
        $this->assertFalse(Schema::hasColumn('core.draft_handlers', 'company_id'));
        $this->assertFalse(Schema::hasColumn('core.application_documents', 'portal_shared'));
        Artisan::call('migrate');
        $this->assertTrue(Schema::hasTable('core.draft_parties'));
    }
}
