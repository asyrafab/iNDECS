<?php

namespace Tests\Feature\Perancang\BorangJ;

use App\Models\Application;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\PkmPayload;
use Tests\TestCase;

/** Borang J condition follow-up: schema guarantees (one open follow-up per application, status checks). */
class BorangJSchemaTest extends TestCase
{
    use PkmPayload;
    use RefreshDatabase;

    private User $planner;

    private Application $application;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed();
        $this->planner = User::query()->where('email', 'pegawai@indecs.test')->firstOrFail();
        $this->actingAs($this->planner)->post(route('perancang.store'), $this->pkmPayload())->assertSessionHasNoErrors();
        $this->application = Application::query()->latest('created_at')->firstOrFail();
    }

    private function insertFollowup(string $state = 'menunggu_maklumbalas'): string
    {
        $id = (string) Str::ulid();
        DB::table('perancang.pkm_condition_followups')->insert([
            'id' => $id, 'application_id' => $this->application->id, 'source' => 'manual', 'source_meeting_on' => '2026-11-26',
            'decision_text' => 'Lulus bersyarat.', 'deadline_on' => '2027-03-21', 'state' => $state,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    public function test_second_open_followup_for_same_application_is_rejected(): void
    {
        $first = $this->insertFollowup();

        try {
            // A nested transaction is a savepoint, so the failed insert does not abort the test's outer transaction.
            DB::transaction(fn () => $this->insertFollowup());
            $this->fail('A second open follow-up was accepted.');
        } catch (QueryException) {
            // expected
        }

        DB::table('perancang.pkm_condition_followups')->where('id', $first)->update(['state' => 'selesai']);

        $this->assertNotEmpty($this->insertFollowup());
    }

    public function test_item_status_check_rejects_unknown_value(): void
    {
        $followup = $this->insertFollowup();

        $this->expectException(QueryException::class);
        DB::table('perancang.pkm_condition_items')->insert([
            'followup_id' => $followup, 'position' => 1, 'text' => 'Syarat 1', 'status' => 'siap',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
