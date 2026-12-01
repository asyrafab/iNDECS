<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Enums\PaidCheckState;
use App\Models\ApplicantDraft;
use App\Models\ApplicantDraftDocument;
use App\Models\CheckPayment;
use App\Models\Company;
use App\Models\CompanyMember;
use App\Models\PaidCheckJourney;
use App\Models\User;
use App\Services\PaidCheck\PaidCheckJourneyService;
use App\Services\Portal\CompanyService;
use App\Services\Portal\DraftAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Kejuruteraan\BuildsHandedOverLjup;
use Tests\TestCase;

/** PRC-001 Part 1 Task 3: company drafts, handlers and the single draft access check. */
final class CompanyDraftAccessTest extends TestCase
{
    use BuildsHandedOverLjup, RefreshDatabase;

    private User $admin;

    private User $handler;

    private User $member;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLjupOfficerWorld();
        Notification::fake();
        $companies = app(CompanyService::class);
        $this->admin = $this->applicant('admin@psp.test', name: 'Pentadbir PSP');
        $this->company = $companies->register($this->admin, 'Perunding Ujian', '202001012345');
        $this->handler = $this->joined('handler@psp.test');
        $this->member = $this->joined('member@psp.test');
    }

    private function joined(string $email, string $ssm = '202001012345'): User
    {
        $user = $this->applicant($email);
        $row = app(CompanyService::class)->requestJoin($user, $ssm);
        $company = Company::query()->findOrFail($row->company_id);
        app(CompanyService::class)->approve(User::query()->findOrFail($company->activeAdmins()->value('user_id')), $row->id);

        return $user;
    }

    /** A company draft created through the portal by the handler. */
    private function companyDraft(): ApplicantDraft
    {
        $this->actingAs($this->handler)->post(route('portal.drafts.store'), ['company_role' => 'psp', 'application_type_id' => 'LJUP', 'title' => 'Lampu syarikat',
            'lighting_types' => ['BESI'], 'owner_name' => 'Pemaju X', 'lots' => [['lot_number' => '1', 'district' => 'Seberang Perai Tengah', 'mukim' => 'Mukim 6']]])
            ->assertRedirect();

        return ApplicantDraft::query()->latest('created_at')->firstOrFail();
    }

    public function test_member_draft_belongs_to_company_and_creator_is_handler(): void
    {
        $draft = $this->companyDraft();

        $this->assertSame($this->company->id, $draft->company_id);
        $this->assertTrue($draft->handlers()->where('user_id', $this->handler->id)->exists());
    }

    public function test_admin_opens_every_company_draft(): void
    {
        $draft = $this->companyDraft();

        $this->actingAs($this->admin)->get(route('portal.drafts.edit', $draft))->assertOk();
    }

    public function test_member_who_is_not_handler_gets_404_but_sees_title_on_board(): void
    {
        $draft = $this->companyDraft();

        $this->actingAs($this->member)->get(route('portal.drafts.edit', $draft))->assertNotFound();
        $this->actingAs($this->member)->get(route('portal.home'))->assertOk()->assertSee('Draf syarikat')->assertSee('Lampu syarikat');
    }

    public function test_only_admin_manages_handlers_and_handler_must_be_active_member(): void
    {
        $draft = $this->companyDraft();
        $outsider = $this->applicant('outsider@example.test');

        $this->actingAs($this->handler)->post(route('portal.drafts.handlers.store', $draft), ['user_id' => $this->member->id])->assertForbidden();
        $this->actingAs($this->admin)->post(route('portal.drafts.handlers.store', $draft), ['user_id' => $outsider->id])
            ->assertSessionHasErrors('user_id', null, 'handlers');
        $this->actingAs($this->admin)->post(route('portal.drafts.handlers.store', $draft), ['user_id' => $this->member->id])->assertRedirect();
        $this->actingAs($this->member)->get(route('portal.drafts.edit', $draft))->assertOk();

        $this->actingAs($this->admin)->delete(route('portal.drafts.handlers.destroy', [$draft, $this->member->id]))->assertRedirect();
        $this->actingAs($this->member)->get(route('portal.drafts.edit', $draft))->assertNotFound();
    }

    public function test_handler_can_edit_upload_and_pay(): void
    {
        $draft = $this->companyDraft();
        $this->ljupUpload($draft, 'pelan_lampu');
        $this->ljupUpload($draft, 'laporan_fotometrik');

        $this->actingAs($this->handler)->put(route('portal.drafts.update', $draft), ['application_type_id' => 'LJUP', 'title' => 'Tajuk baharu',
            'version' => $draft->fresh()->version, 'lighting_types' => ['BESI'], 'owner_name' => 'Pemaju X',
            'lots' => [['lot_number' => '1', 'district' => 'Seberang Perai Tengah', 'mukim' => 'Mukim 6']]])->assertRedirect();
        $this->assertSame('Tajuk baharu', $draft->fresh()->title);
        $this->actingAs($this->handler)->post(route('portal.drafts.payment.start', $draft), ['confirm_payment' => '1'])->assertRedirect();
        $this->assertTrue(CheckPayment::query()->where('draft_id', $draft->id)->exists());
    }

    public function test_paid_journey_works_for_company_handler(): void
    {
        $draft = $this->companyDraft();
        $this->ljupUpload($draft, 'pelan_lampu');
        $this->ljupUpload($draft, 'laporan_fotometrik');
        [$application, $journey] = $this->paidLjup($draft, handOver: false);

        app(PaidCheckJourneyService::class)->submitAsIs($this->admin, $journey);

        $this->assertSame(PaidCheckState::HandedOver, $journey->fresh()->state);
    }

    /** @return array<string, array{0: string, 1: string}> route name => method */
    public static function draftRoutes(): array
    {
        return [
            'edit' => ['portal.drafts.edit', 'get'], 'update' => ['portal.drafts.update', 'put'], 'destroy' => ['portal.drafts.destroy', 'delete'],
            'documents add' => ['portal.drafts.documents.add', 'post'], 'document store' => ['portal.drafts.documents.store:pelan_lampu', 'post'],
            'document remove' => ['portal.drafts.documents.remove:doc', 'delete'], 'document download' => ['portal.drafts.documents.download:doc', 'get'],
            'document assign' => ['portal.drafts.documents.assign:doc', 'post'], 'document confirm' => ['portal.drafts.documents.confirm:doc', 'post'],
            'checklist' => ['portal.drafts.checklist', 'get'], 'type confirm' => ['portal.drafts.type.confirm', 'post'],
            'payment start' => ['portal.drafts.payment.start', 'post'], 'check show' => ['portal.drafts.check', 'get'],
            'check document' => ['portal.drafts.check.document:doc', 'get'], 'check extend' => ['portal.drafts.check.extend', 'post'],
            'check amend' => ['portal.drafts.check.amend', 'post'], 'check submit' => ['portal.drafts.check.submit', 'post'],
            'letter download' => ['portal.letters.download:letter', 'get'], 'amira ask' => ['portal.drafts.amira.ask', 'post'],
            'amira thread' => ['portal.drafts.amira.thread', 'get'], 'handlers' => ['portal.drafts.handlers.store', 'post'],
            'move' => ['portal.drafts.move', 'post'],
        ];
    }

    #[DataProvider('draftRoutes')]
    public function test_member_of_another_company_gets_404_on_every_draft_route(string $route, string $method): void
    {
        $draft = $this->companyDraft();
        $document = $this->ljupUpload($draft, 'pelan_lampu');
        $this->ljupUpload($draft, 'laporan_fotometrik');
        $this->paidLjup($draft, handOver: false);
        $otherAdmin = $this->applicant('admin@pemaju.test');
        app(CompanyService::class)->register($otherAdmin, 'Pemaju Lain', '202001019999');

        [$name, $extra] = array_pad(explode(':', $route), 2, null);
        $params = ['draft' => $draft->id];
        if ($extra === 'doc') {
            $params['document'] = $document->id;
        } elseif ($extra === 'letter') {
            $params['letter'] = '01'.str_repeat('a', 24);
        } elseif ($extra !== null) {
            $params['code'] = $extra;
        }

        foreach ([$otherAdmin, $this->member] as $outsider) {
            $this->actingAs($outsider)->json(strtoupper($method), route($name, $params), ['version' => 1, 'user_id' => $outsider->id])
                ->assertNotFound();
        }
    }

    public function test_amira_message_with_foreign_draft_is_404(): void
    {
        $draft = $this->companyDraft();

        $this->actingAs($this->member)->postJson(route('portal.amira.messages'), ['draft_id' => $draft->id, 'kind' => 'opening',
            'request_id' => (string) Str::uuid()])->assertNotFound();
        $this->actingAs($this->member)->getJson(route('portal.amira.history', ['draft_id' => $draft->id]))->assertNotFound();
    }

    public function test_removed_or_suspended_member_loses_access_immediately(): void
    {
        $draft = $this->companyDraft();
        $this->actingAs($this->handler)->get(route('portal.drafts.edit', $draft))->assertOk();

        app(CompanyService::class)->remove($this->admin, CompanyMember::query()->where('user_id', $this->handler->id)->value('id'));
        $this->actingAs($this->handler)->get(route('portal.drafts.edit', $draft))->assertNotFound();

        Company::query()->update(['status' => 'suspended']);
        $this->actingAs($this->admin)->get(route('portal.drafts.edit', $draft))->assertNotFound();
    }

    public function test_personal_drafts_unchanged_and_invisible_to_company_admins(): void
    {
        $solo = $this->applicant('solo@example.test');
        $this->actingAs($solo)->post(route('portal.drafts.store'), ['application_type_id' => 'PKM', 'title' => 'Rumah saya'])->assertRedirect();
        $personal = ApplicantDraft::query()->where('user_id', $solo->id)->sole();

        $this->assertNull($personal->company_id);
        $this->actingAs($solo)->get(route('portal.drafts.edit', $personal))->assertOk();
        $this->actingAs($this->admin)->get(route('portal.drafts.edit', $personal))->assertNotFound();
    }

    public function test_move_personal_draft_into_company_before_payment_only(): void
    {
        $this->actingAs($this->member)->post(route('portal.company.leave'));
        $this->actingAs($this->member)->post(route('portal.drafts.store'), ['application_type_id' => 'PKM', 'title' => 'Draf peribadi'])->assertRedirect();
        $personal = ApplicantDraft::query()->where('title', 'Draf peribadi')->sole();
        $this->assertNull($personal->company_id);
        $this->member->refresh();
        $row = app(CompanyService::class)->requestJoin($this->member, '202001012345');
        app(CompanyService::class)->approve($this->admin, $row->id);

        $this->actingAs($this->member)->post(route('portal.drafts.move', $personal))->assertRedirect();
        $this->assertSame($this->company->id, $personal->fresh()->company_id);
        $this->assertTrue($personal->handlers()->where('user_id', $this->member->id)->exists());
        $this->actingAs($this->admin)->get(route('portal.drafts.edit', $personal))->assertOk();

        $paid = $this->readyLjupDraft($this->applicant('paid@example.test'));
        $this->paidLjup($paid, handOver: false);
        $owner = User::query()->findOrFail($paid->user_id);
        app(CompanyService::class)->approve($this->admin, app(CompanyService::class)->requestJoin($owner, '202001012345')->id);
        $this->actingAs($owner)->post(route('portal.drafts.move', $paid))->assertStatus(409);
    }

    public function test_draft_access_abilities(): void
    {
        $draft = $this->companyDraft();
        $access = app(DraftAccess::class);

        $this->assertTrue($access->can($this->handler, $draft, 'pay'));
        $this->assertFalse($access->can($this->handler, $draft, 'manage_handlers'));
        $this->assertTrue($access->can($this->admin, $draft, 'manage_handlers'));
        $this->assertFalse($access->can($this->member, $draft, 'view'));
        $this->assertSame([$this->admin->id, $this->handler->id], $access->holders($draft)->pluck('id')->sort()->values()->all());
    }

    public function test_existing_uploads_keep_uploader(): void
    {
        $draft = $this->companyDraft();
        $this->actingAs($this->admin)->get(route('portal.drafts.checklist', $draft))->assertOk();
        $this->assertSame(0, ApplicantDraftDocument::query()->where('draft_id', $draft->id)->count());
        $this->assertNull(PaidCheckJourney::query()->where('draft_id', $draft->id)->first());
    }
}
