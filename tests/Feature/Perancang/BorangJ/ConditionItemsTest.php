<?php

declare(strict_types=1);

namespace Tests\Feature\Perancang\BorangJ;

use App\Models\Application;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\Perancang\BorangJ\FollowupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Tests\Support\PkmPayload;
use Tests\TestCase;

final class ConditionItemsTest extends TestCase
{
    use PkmPayload;
    use RefreshDatabase;

    private User $planner;

    private Application $application;

    private string $followupId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        Notification::fake();
        Carbon::setTestNow(Carbon::parse('2026-09-17 10:00:00+08:00'));
        $this->planner = User::query()->where('email', 'pegawai@indecs.test')->firstOrFail();
        $this->actingAs($this->planner)->post(route('perancang.store'), $this->pkmPayload())->assertSessionHasNoErrors();
        $this->application = Application::query()->latest('created_at')->latest('id')->firstOrFail();
        $this->application->forceFill(['current_status' => 'in_review'])->save();
        $this->followupId = app(FollowupService::class)->startManual($this->planner, $this->application, [
            'source_meeting_on' => '2026-09-01', 'decision_text' => 'Patuhi syarat JPS.',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function service(): FollowupService
    {
        return app(FollowupService::class);
    }

    private function items()
    {
        return DB::table('perancang.pkm_condition_items')->where('followup_id', $this->followupId)->orderBy('position')->get();
    }

    private function state(): string
    {
        return (string) DB::table('perancang.pkm_condition_followups')->where('id', $this->followupId)->value('state');
    }

    private function twoItems(string $second = 'Syarat kedua.'): array
    {
        return [
            ['label' => 'A', 'text' => 'Patuhi syarat JPS.', 'parties' => [['party_type' => 'agency', 'party_code' => 'JPS']]],
            ['text' => $second, 'parties' => [['party_type' => 'pemaju', 'party_code' => 'PEMAJU'], ['party_type' => 'department', 'party_code' => 'JPBD']]],
        ];
    }

    public function test_marking_all_items_met_makes_followup_ready(): void
    {
        $this->service()->replaceItems($this->planner, $this->application, $this->twoItems());
        $items = $this->items();
        $this->assertCount(2, $items);
        $this->assertSame(3, DB::table('perancang.pkm_condition_item_parties')->whereIn('item_id', $items->pluck('id'))->count());

        $this->service()->markItem($this->planner, $this->application, $items[0]->id, 'dipatuhi');
        $this->assertSame('menunggu_maklumbalas', $this->state());
        $this->service()->markItem($this->planner, $this->application, $items[1]->id, 'tidak_berkaitan');

        $this->assertSame('sedia_diperaku', $this->state());
        $marked = $this->items()[1];
        $this->assertSame($this->planner->id, $marked->marked_by);
        $this->assertNotNull($marked->marked_at);
        $this->assertSame(1, AuditLog::query()->where('event', 'borang_j_items_replaced')->count());
        $this->assertSame(2, AuditLog::query()->where('event', 'borang_j_item_marked')->count());
    }

    public function test_marking_rejects_bad_status_and_foreign_item(): void
    {
        $item = $this->items()[0];
        try {
            $this->service()->markItem($this->planner, $this->application, $item->id, 'siap');
            $this->fail('Expected a ValidationException.');
        } catch (ValidationException $e) {
            $this->assertSame('borangj', $e->errorBag);
        }
        $this->expectException(ValidationException::class);
        $this->service()->markItem($this->planner, $this->application, 999999, 'dipatuhi');
    }

    public function test_unknown_party_code_is_rejected(): void
    {
        $items = [['text' => 'Syarat.', 'parties' => [['party_type' => 'agency', 'party_code' => 'XYZ']]]];
        try {
            $this->service()->replaceItems($this->planner, $this->application, $items);
            $this->fail('Expected a ValidationException.');
        } catch (ValidationException $e) {
            $this->assertSame('borangj', $e->errorBag);
            $this->assertArrayHasKey('items.0.parties.0.party_code', $e->errors());
        }
        $this->assertCount(1, $this->items());
    }

    public function test_party_code_must_match_its_type(): void
    {
        $items = [['text' => 'Syarat.', 'parties' => [['party_type' => 'department', 'party_code' => 'JPS']]]];
        $this->expectException(ValidationException::class);
        $this->service()->replaceItems($this->planner, $this->application, $items);
    }

    public function test_at_least_one_item_is_required(): void
    {
        $this->expectException(ValidationException::class);
        $this->service()->replaceItems($this->planner, $this->application, []);
    }

    public function test_editing_item_text_resets_its_status(): void
    {
        $this->service()->replaceItems($this->planner, $this->application, $this->twoItems());
        foreach ($this->items() as $item) {
            $this->service()->markItem($this->planner, $this->application, $item->id, 'dipatuhi');
        }
        $this->assertSame('sedia_diperaku', $this->state());

        $this->service()->replaceItems($this->planner, $this->application, $this->twoItems('Syarat kedua dipinda.'));

        $items = $this->items();
        $this->assertSame('dipatuhi', $items[0]->status);
        $this->assertSame('belum', $items[1]->status);
        $this->assertSame([1, 2], $items->pluck('position')->all());
        $this->assertSame('menunggu_maklumbalas', $this->state());
    }

    public function test_items_locked_after_close(): void
    {
        DB::table('perancang.pkm_condition_followups')->where('id', $this->followupId)->update(['state' => 'selesai']);

        $this->expectException(ValidationException::class);
        $this->service()->replaceItems($this->planner, $this->application, $this->twoItems());
    }

    public function test_marking_locked_after_close(): void
    {
        $item = $this->items()[0];
        DB::table('perancang.pkm_condition_followups')->where('id', $this->followupId)->update(['state' => 'selesai']);

        $this->expectException(ValidationException::class);
        $this->service()->markItem($this->planner, $this->application, $item->id, 'dipatuhi');
    }

    public function test_assessment_is_saved_and_audited(): void
    {
        $this->service()->updateAssessment($this->planner, $this->application, ['perancang_note' => 'Nota.', 'recommendation' => 'lulus', 'issue_type' => 'I05']);

        $row = DB::table('perancang.pkm_condition_followups')->where('id', $this->followupId)->first();
        $this->assertSame('Nota.', $row->perancang_note);
        $this->assertSame('lulus', $row->recommendation);
        $this->assertSame('I05', $row->issue_type);
        $this->assertSame(1, AuditLog::query()->where('event', 'borang_j_assessed')->count());
    }

    public function test_issue_type_must_exist(): void
    {
        try {
            $this->service()->updateAssessment($this->planner, $this->application, ['recommendation' => 'lulus', 'issue_type' => 'I99']);
            $this->fail('Expected a ValidationException.');
        } catch (ValidationException $e) {
            $this->assertSame('borangj', $e->errorBag);
            $this->assertArrayHasKey('issue_type', $e->errors());
        }
        $this->expectException(ValidationException::class);
        $this->service()->updateAssessment($this->planner, $this->application, ['recommendation' => 'mungkin']);
    }

    public function test_issue_types_config_has_eighteen_entries(): void
    {
        $types = $this->service()->issueTypes();
        $this->assertCount(18, $types);
        $this->assertSame(['I01', 'I18'], [array_key_first($types), array_key_last($types)]);
        $this->assertSame('', $types['I01']['guidance']);
        $this->assertNotSame('', $types['I03']['guidance']);
    }
}
