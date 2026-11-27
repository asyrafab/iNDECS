<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Application;
use App\Models\User;
use App\Services\BangunanLegacyMergeService;
use App\Services\BangunanLegacySyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

final class BangunanLegacyMergeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        app(BangunanLegacySyncService::class)->sync();
    }

    public function test_merge_is_additive_idempotent_audited_and_preserves_shared_file_records(): void
    {
        $merger = app(BangunanLegacyMergeService::class);
        $this->artisan('bangunan:merge-legacy', ['--dry-run' => true])->assertSuccessful();
        $this->assertDatabaseCount('core.applications', 0);
        $report = $merger->merge();
        $this->assertSame(4, $report['created']);
        $this->assertSame(1, $report['excluded']);
        $this->assertDatabaseCount('core.applications', 4);
        $this->assertDatabaseCount('bangunan.app_pb_legacy_records', 4);
        $this->assertDatabaseCount('bangunan.app_pb_legacy_ccc', 4);
        $this->assertDatabaseCount('core.stage_histories', 4);
        $this->assertDatabaseCount('core.audit_logs', 4);
        $this->assertDatabaseCount('core.parties', 11);
        $this->assertSame(0, Application::query()->whereNotNull('workflow_template_id')->count());
        $shared = Application::where('external_reference', 'MBSP/40/20-50/13(PR1)')->with(['legacyBuilding.ccc', 'applicationParties', 'lots', 'sites'])->get();
        $this->assertCount(2, $shared);
        $this->assertNotSame($shared[0]->application_reference, $shared[1]->application_reference);
        $this->assertSame('approved', $shared[1]->current_status->value); // approval date wins over raw B
        $this->assertCount(3, $shared[0]->lots);
        $this->assertNull($shared[0]->sites->first()->latitude);
        $this->assertSame('shared_file_review', $shared[0]->legacyBuilding->ccc->first()->link_status);
        $this->assertSame('Firma Arkitek Sintetik Perai', $shared[1]->applicationParties->where('role', 'consultant')->first()->submitted_snapshot['name']);
        $this->assertSame('Pemaju Bestari Sintetik Sdn. Bhd.', $shared[0]->applicationParties->where('role', 'owner')->first()->submitted_snapshot['name']);
        $shared[0]->update(['title' => 'Tajuk yang disahkan pegawai']);
        $rerun = $merger->merge();
        $this->assertSame(0, $rerun['created']);
        $this->assertSame(4, $rerun['skipped']);
        $this->assertSame(0, $rerun['changed_sources']);
        $this->assertSame(0, $rerun['ccc_changed_sources']);
        $this->assertSame('Tajuk yang disahkan pegawai', $shared[0]->fresh()->title);
        $this->assertDatabaseCount('core.audit_logs', 4);
        $this->assertDatabaseCount('bangunan.legacy_permohonan', 5);
    }

    public function test_main_register_search_detail_and_export_use_merged_data_under_existing_permissions(): void
    {
        app(BangunanLegacyMergeService::class)->merge();
        $officer = User::factory()->create(['department_id' => 'JBANG', 'role' => 'building_officer', 'district' => 'Seberang Perai Tengah']);
        $application = Application::whereHas('legacyBuilding', fn ($q) => $q->where('legacy_pmn_id', 36298))->firstOrFail();
        foreach (['20253317', 'Firma Arkitek Sintetik', '1269', 'JALAN KUBANG ULU'] as $search) {
            $this->actingAs($officer)->get(route('bangunan.index', ['search' => $search]))->assertOk()->assertSee($application->application_reference);
        }
        $this->get(route('bangunan.show', $application))->assertOk()->assertSee('Butiran rekod warisan digabung')->assertSee('Firma Arkitek Sintetik Perai')->assertSee('Pemilik tanah')->assertSee('Fail dikongsi');
        $foreign = User::factory()->create(['department_id' => 'JBANG', 'role' => 'building_officer', 'district' => 'Seberang Perai Utara']);
        $this->actingAs($foreign)->get(route('bangunan.show', $application))->assertForbidden();
        $this->get(route('bangunan.index'))->assertOk()->assertDontSee($application->application_reference);
        $this->actingAs($officer)->post(route('bangunan.transition', $application), ['action' => 'start_document_verification', 'row_version' => 1])->assertSessionHasErrors('workflow');
    }

    public function test_unknown_category_stops_before_writing_and_source_changes_never_overwrite(): void
    {
        DB::table('bangunan.legacy_permohonan')->where('pmn_id', 36312)->update(['sk_kategori' => 'Belum disahkan']);
        try {
            app(BangunanLegacyMergeService::class)->merge();
            $this->fail('An unmapped category must stop the import.');
        } catch (RuntimeException) {
            $this->assertDatabaseCount('core.applications', 0);
        }
        DB::table('bangunan.legacy_permohonan')->where('pmn_id', 36312)->update(['sk_kategori' => 'KILANG SESEBUAH']);
        app(BangunanLegacyMergeService::class)->merge();
        DB::table('bangunan.legacy_permohonan')->where('pmn_id', 36312)->update(['pmn_tajuk' => 'Sumber berubah']);
        $report = app(BangunanLegacyMergeService::class)->merge();
        $this->assertSame(1, $report['changed_sources']);
        $this->assertSame(0, Application::where('title', 'Sumber berubah')->count());
    }

    public function test_unmatched_children_and_ccc_are_preserved_without_fabricated_parents(): void
    {
        DB::table('bangunan.legacy_perunding')->insert(['prd_id' => 123, 'prd_pmn_no_siri' => 'ORPHAN', 'prd_perunding' => 'Firma tanpa induk']);
        // The real source permits a missing serial even though the original scrubbed schema did not.
        DB::statement('ALTER TABLE bangunan.legacy_bangunan ALTER COLUMN bgn_pmn_no_siri DROP NOT NULL');
        DB::table('bangunan.legacy_bangunan')->insert(['bgn_id' => 123, 'bgn_pmn_no_siri' => null, 'sb_jenis_binaan' => 'Kumpulan tanpa induk']);
        DB::table('bangunan.legacy_ccc')->insert(['ccc_id' => 123, 'ccc_pmn_no_rujukan' => 'NO-PARENT']);
        $report = app(BangunanLegacyMergeService::class)->merge();
        $this->assertSame(2, $report['unmatched_children_created']);
        $this->assertDatabaseHas('bangunan.app_pb_legacy_unmatched', ['source_type' => 'perunding', 'source_id' => 123]);
        $this->assertDatabaseHas('bangunan.app_pb_legacy_unmatched', ['source_type' => 'bangunan', 'source_id' => 123, 'serial' => null]);
        $this->assertDatabaseHas('bangunan.app_pb_legacy_ccc', ['legacy_ccc_id' => 123, 'link_status' => 'unmatched']);
        $this->assertSame(0, app(BangunanLegacyMergeService::class)->merge()['unmatched_children_created']);
    }

    public function test_interrupted_merge_resumes_without_duplicate_records_or_history(): void
    {
        $template = DB::table('bangunan.legacy_permohonan')->where('pmn_id', 36312)->first();
        $rows = [];
        for ($number = 1; $number <= 205; $number++) {
            $rows[] = array_replace((array) $template, ['pmn_id' => 50000 + $number, 'pmn_no_siri' => 'RESUME-'.$number]);
        }
        DB::table('bangunan.legacy_permohonan')->insert($rows);
        try {
            app(BangunanLegacyMergeService::class)->merge(function (): void {
                throw new RuntimeException('Simulated interruption after committed batch.');
            });
            $this->fail('Expected interruption.');
        } catch (RuntimeException) {
            $this->assertDatabaseCount('core.applications', 200);
            $this->assertDatabaseCount('core.stage_histories', 200);
        }
        $report = app(BangunanLegacyMergeService::class)->merge();
        $this->assertSame(9, $report['created']);
        $this->assertSame(200, $report['skipped']);
        $this->assertDatabaseCount('core.applications', 209);
        $this->assertDatabaseCount('core.stage_histories', 209);
        $this->assertDatabaseCount('core.audit_logs', 209);
    }
}
