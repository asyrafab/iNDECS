<?php

namespace Tests\Feature\Perancang;

use App\Contracts\DocumentScanner;
use App\Models\Application;
use App\Models\AuditLog;
use App\Models\OfficerTask;
use App\Models\PkmApplication;
use App\Models\User;
use App\Notifications\Perancang\KmExtensionDecided;
use App\Notifications\Perancang\KmExtensionRequested;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\Support\PkmPayload;
use Tests\TestCase;

/** Workshop PRC-003 Part 2: officer links a developer's portal account; the developer requests extensions online. */
class KmPortalExtensionTest extends TestCase
{
    use PkmPayload;
    use RefreshDatabase;

    private User $planner;

    private User $developer;

    private User $stranger;

    private Application $application;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed();
        Notification::fake();
        Storage::fake('local');
        Carbon::setTestNow('2026-11-30 10:00:00');
        $this->cleanScanner();
        $this->planner = User::query()->where('email', 'pegawai@indecs.test')->firstOrFail();
        $this->developer = $this->publicUser('Projek@Pemaju.test');
        $this->stranger = $this->publicUser('lain@contoh.test');

        $this->actingAs($this->planner)->post(route('perancang.store'), $this->pkmPayload())->assertSessionHasNoErrors();
        $this->application = Application::query()->latest('created_at')->firstOrFail();
        $this->application->forceFill(['base_file_reference' => 'MBSP/70/39/1', 'current_status' => 'approved', 'current_stage' => 'approval_issued',
            'assigned_to' => $this->planner->id])->save();
        $this->actingAs($this->planner)->post(route('perancang.km.issue', $this->application), ['km_issued_on' => '2026-01-15'])->assertSessionHasNoErrors();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function publicUser(string $email): User
    {
        return User::factory()->create(['email' => strtolower($email), 'account_type' => 'public', 'role' => 'public_applicant',
            'department_id' => null, 'staff_number' => null, 'email_verified_at' => now()]);
    }

    private function cleanScanner(): void
    {
        $this->app->instance(DocumentScanner::class, new class implements DocumentScanner
        {
            public function assertClean(string $path): void {}
        });
    }

    private function grant(string $email = 'projek@pemaju.test')
    {
        return $this->actingAs($this->planner)->post(route('perancang.km.portal.grant', $this->application), ['email' => $email]);
    }

    private function request(?User $as = null, ?UploadedFile $letter = null)
    {
        return $this->actingAs($as ?? $this->developer)->post(route('portal.km.request', $this->application), [
            'notes' => 'Kerja tanah tertangguh kerana musim hujan.',
            'letter' => $letter ?? UploadedFile::fake()->create('surat-permohonan.pdf', 120, 'application/pdf'),
        ]);
    }

    private function pending(): object
    {
        return DB::table('perancang.km_extension_requests')->where('application_id', $this->application->id)->latest('created_at')->first();
    }

    public function test_officer_links_a_portal_account_and_only_that_developer_sees_the_km(): void
    {
        $this->grant('nobody@contoh.test')->assertSessionHasErrors('email', null, 'km');
        $this->grant('pegawai@indecs.test')->assertSessionHasErrors('email', null, 'km');
        $this->grant('PROJEK@pemaju.test')->assertSessionHasNoErrors();
        $this->grant()->assertSessionHasErrors('email', null, 'km');
        $this->assertTrue(AuditLog::query()->where('event', 'km_portal_access_granted')->exists());

        $this->actingAs($this->developer)->get(route('portal.km.index'))->assertOk()->assertSee('MBSP/70/39/1');
        $this->actingAs($this->developer)->get(route('portal.km.show', $this->application))->assertOk()
            ->assertSee('14/01/2027')->assertSee('0 daripada 4')->assertSee('Mohon perlanjutan')->assertSee('kaunter');
        $this->actingAs($this->stranger)->get(route('portal.km.index'))->assertOk()->assertDontSee('MBSP/70/39/1');
        $this->actingAs($this->stranger)->get(route('portal.km.show', $this->application))->assertNotFound();
        $this->actingAs($this->planner)->get(route('perancang.show', $this->application))->assertSee('projek@pemaju.test');
    }

    public function test_removing_the_link_ends_access(): void
    {
        $this->grant();
        $access = DB::table('perancang.km_portal_access')->value('id');

        $this->actingAs($this->planner)->delete(route('perancang.km.portal.revoke', [$this->application, $access]))->assertSessionHasNoErrors();

        $this->actingAs($this->developer)->get(route('portal.km.show', $this->application))->assertNotFound();
        $this->request()->assertNotFound();
    }

    public function test_developer_requests_an_extension_and_the_pic_gets_a_task_and_email(): void
    {
        $this->grant();

        $this->request(null, UploadedFile::fake()->create('surat.exe', 10, 'application/octet-stream'))->assertSessionHasErrors('letter');
        $this->request()->assertSessionHasNoErrors()->assertRedirect(route('portal.km.show', $this->application));

        $request = $this->pending();
        $this->assertSame(['menunggu', $this->developer->id], [$request->status, (int) $request->user_id]);
        Storage::disk('local')->assertExists($request->letter_path);
        Notification::assertSentTo($this->planner, KmExtensionRequested::class);
        $this->assertTrue(OfficerTask::query()->where('application_id', $this->application->id)->where('assignee_id', $this->planner->id)->where('title', 'like', 'Permohonan perlanjutan KM%')->exists());
        $this->request()->assertSessionHasErrors('letter');
        $this->actingAs($this->developer)->get(route('portal.km.show', $this->application))->assertSee('Menunggu keputusan')->assertDontSee('name="letter"', false);
        $this->actingAs($this->stranger)->get(route('portal.km.letter', $request->id))->assertNotFound();
        $this->actingAs($this->developer)->get(route('portal.km.letter', $request->id))->assertOk();
    }

    public function test_an_infected_or_unscanned_letter_is_not_stored(): void
    {
        $this->grant();
        $this->app->instance(DocumentScanner::class, new class implements DocumentScanner
        {
            public function assertClean(string $path): void
            {
                throw ValidationException::withMessages(['document' => 'Pengimbas keselamatan tidak tersedia.']);
            }
        });

        $this->request()->assertSessionHasErrors('letter');

        $this->assertSame(0, DB::table('perancang.km_extension_requests')->count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_officer_approves_a_request_which_records_a_portal_extension(): void
    {
        $this->grant();
        $this->request();
        $request = $this->pending();

        $this->actingAs($this->planner)->get(route('perancang.show', $this->application))->assertSee('Permohonan perlanjutan dari portal')
            ->assertSee(route('perancang.km.requests.letter', $request->id), false);
        $this->actingAs($this->planner)->post(route('perancang.km.requests.approve', $request->id), ['approved_on' => '2026-11-30', 'letter_reference' => ''])
            ->assertSessionHasErrors('letter_reference', null, 'km');
        $this->actingAs($this->planner)->post(route('perancang.km.requests.approve', $request->id), ['approved_on' => '2026-11-30', 'letter_reference' => 'MBSP/70/39/1(9)'])
            ->assertSessionHasNoErrors();

        $this->assertSame('diluluskan', $this->pending()->status);
        $this->assertSame('2028-01-14', PkmApplication::query()->findOrFail($this->application->id)->approval_valid_until->toDateString());
        $this->assertSame('portal', DB::table('perancang.km_extensions')->where('application_id', $this->application->id)->value('source'));
        Notification::assertSentTo($this->developer, KmExtensionDecided::class);
        $this->actingAs($this->planner)->post(route('perancang.km.requests.reject', $request->id), ['decision_note' => 'Lewat'])->assertSessionHasErrors('request', null, 'km');
        $this->actingAs($this->developer)->get(route('portal.km.show', $this->application))->assertSee('14/01/2028')->assertSee('Diluluskan');
    }

    public function test_officer_rejects_with_a_reason_and_the_developer_may_withdraw_a_pending_request(): void
    {
        $this->grant();
        $this->request();
        $request = $this->pending();
        $this->actingAs($this->planner)->post(route('perancang.km.requests.reject', $request->id), ['decision_note' => ''])->assertSessionHasErrors('decision_note', null, 'km');
        $this->actingAs($this->planner)->post(route('perancang.km.requests.reject', $request->id), ['decision_note' => 'Surat tidak ditandatangani.'])->assertSessionHasNoErrors();
        $this->assertSame('ditolak', $this->pending()->status);
        Notification::assertSentTo($this->developer, KmExtensionDecided::class);
        $this->actingAs($this->developer)->get(route('portal.km.show', $this->application))->assertSee('Surat tidak ditandatangani.');

        $this->request()->assertSessionHasNoErrors();
        $second = DB::table('perancang.km_extension_requests')->where('status', 'menunggu')->sole();
        $this->actingAs($this->stranger)->post(route('portal.km.withdraw', $second->id))->assertNotFound();
        $this->actingAs($this->developer)->post(route('portal.km.withdraw', $second->id))->assertSessionHasNoErrors();
        $this->assertSame('ditarik_balik', DB::table('perancang.km_extension_requests')->where('id', $second->id)->value('status'));
    }

    public function test_no_request_when_the_km_is_untracked_permanent_or_fully_extended(): void
    {
        $this->grant();
        foreach (['2026-02-01', '2026-03-01', '2026-04-01', '2026-05-01'] as $date) {
            $this->actingAs($this->planner)->post(route('perancang.km.extend', $this->application), ['approved_on' => $date, 'letter_reference' => 'L'.$date]);
        }

        $this->request()->assertSessionHasErrors('letter');
        $this->actingAs($this->developer)->get(route('portal.km.show', $this->application))->assertSee('4 daripada 4')->assertDontSee('name="letter"', false);
    }

    public function test_staff_and_other_officers_cannot_use_the_portal_or_decide(): void
    {
        $this->grant();
        $this->request();
        $request = $this->pending();
        $intake = User::factory()->create(['role' => 'intake_officer', 'department_id' => 'JPBD']);

        $this->actingAs($this->planner)->get(route('portal.km.index'))->assertForbidden();
        $this->actingAs($intake)->post(route('perancang.km.requests.approve', $request->id), ['approved_on' => '2026-11-30', 'letter_reference' => 'X'])->assertForbidden();
        $this->actingAs($intake)->post(route('perancang.km.portal.grant', $this->application), ['email' => 'lain@contoh.test'])->assertForbidden();
    }
}
