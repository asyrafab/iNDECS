<?php

declare(strict_types=1);

namespace Tests\Feature\Intake;

use App\Models\ApplicantDraft;
use App\Services\Precheck\DraftPrefiller;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** Guided start: files dropped during AMIRA's questions carry the answers given so far. */
final class IntakeDropTest extends TestCase
{
    use BuildsIntake, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->seedIntakeCatalogues();
        $this->cleanScanner();
        Queue::fake();
    }

    private function drop(array $fields): ApplicantDraft
    {
        $user = $this->applicant();
        $this->actingAs($user)->postJson(route('portal.drafts.drop'), $fields + ['files' => [UploadedFile::fake()->createWithContent('menara.pdf', "%PDF-1.4\n%%EOF\n")]])->assertOk();

        return ApplicantDraft::query()->ownedBy($user)->sole();
    }

    public function test_answers_become_confirmed_details(): void
    {
        $draft = $this->drop(['answers' => ['work_type' => 'tambahan', 'building_category' => 'teres', 'storeys' => '3', 'site_conditions' => ['lereng_bukit']]]);
        $this->assertNull($draft->application_type_id);
        // Particulars live in the department table chosen by the type; until then the answers wait on the draft.
        $this->assertEquals(['work_type' => 'tambahan', 'building_category' => 'teres', 'storeys' => 3, 'site_conditions' => ['lereng_bukit']], $draft->intake_answers); // jsonb reorders keys
        $this->post(route('portal.drafts.type.confirm', $draft), ['application_type_id' => 'TEL']);
        $draft = ApplicantDraft::query()->findOrFail($draft->id);
        $this->assertSame('tambahan', $draft->work_type);
        $this->assertSame('teres', $draft->building_category);
        $this->assertSame(3, $draft->storeys);
        $this->assertSame(['lereng_bukit'], $draft->site_conditions);
        $this->assertNull($draft->intake_answers);
        $snapshot = json_decode(DB::table('core.applicant_draft_revisions')->where('draft_id', $draft->id)->orderByDesc('version')->value('snapshot'), true);
        $this->assertSame(3, $snapshot['storeys']);
        $this->assertNull($draft->prefill_sources, 'answers are the PSP\'s own, not values read from documents');
    }

    public function test_typed_drop_saves_answers_as_details(): void
    {
        $draft = $this->drop(['application_type_id' => 'TEL', 'answers' => ['storeys' => '4', 'work_type' => 'baharu']]);
        $this->assertSame(4, $draft->storeys);
        $this->assertSame('baharu', $draft->work_type);
    }

    public function test_forged_answers_are_ignored(): void
    {
        $draft = $this->drop(['application_type_id' => 'TEL', 'answers' => ['work_type' => 'istana', 'storeys' => '0', 'site_conditions' => ['bulan'], 'title' => 'Diubah']]);
        $this->assertSame('TEL', $draft->application_type_id);
        $this->assertNull($draft->work_type);
        $this->assertNull($draft->storeys);
        $this->assertStringStartsWith('Draf baharu', $draft->title);
    }

    public function test_prefiller_does_not_overwrite_answers(): void
    {
        $draft = $this->drop(['application_type_id' => 'TEL', 'answers' => ['storeys' => '3']]);
        $file = $draft->documents()->sole();
        app(DraftPrefiller::class)->apply($file, ['storeys' => 5]);
        $this->assertSame(3, $draft->fresh()->storeys);
    }
}
