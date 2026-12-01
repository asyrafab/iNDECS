<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Models\ApplicantDraft;
use App\Models\AuditLog;
use App\Services\PaidCheck\CheckPaymentService;
use App\Services\Portal\CompanyService;
use App\Services\Portal\DraftAccess;
use App\Services\Portal\DraftPartyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** PRC-001: a company is just a company; whether it acts as PSP or Pemaju is chosen on each draft. */
final class CompanyRolePerDraftTest extends TestCase
{
    use BuildsTwoCompanyDraft, RefreshDatabase;

    private const NEED_ROLE = 'Pilih sama ada syarikat anda mewakili PSP atau Pemaju dahulu.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLjupOfficerWorld();
        Notification::fake();
        $this->setUpTwoCompanies();
    }

    private function ljupForm(array $extra = []): array
    {
        return ['application_type_id' => 'LJUP', 'title' => 'Lampu jalan baharu', 'lighting_types' => ['BESI'],
            'owner_name' => 'Pemilik Ujian', 'lots' => [['lot_number' => '7', 'district' => 'Seberang Perai Tengah', 'mukim' => 'Mukim 6']], ...$extra];
    }

    public function test_companies_have_no_type(): void
    {
        $this->assertFalse(Schema::hasColumn('core.companies', 'type'));
        $company = app(CompanyService::class)->register($this->applicant('baru@firma.test', name: 'Baru'), 'Firma Dua Hala', '202001077777');
        $this->assertSame('Firma Dua Hala', $company->fresh()->name);

        $this->actingAs($this->applicant('lain@firma.test', name: 'Lain'))->get(route('portal.company'))->assertOk()
            ->assertSee('Daftar syarikat')->assertDontSee('Jenis syarikat');
    }

    public function test_starting_a_company_draft_records_the_chosen_role(): void
    {
        $this->actingAs($this->devHandler)->post(route('portal.drafts.store'), $this->ljupForm())
            ->assertSessionHasErrors('company_role');
        $this->actingAs($this->devHandler)->post(route('portal.drafts.store'), $this->ljupForm(['company_role' => 'psp']))->assertRedirect();

        $draft = ApplicantDraft::query()->where('title', 'Lampu jalan baharu')->sole();
        $this->assertSame($this->dev->id, $draft->company_id);
        $this->assertSame('psp', $draft->company_role); // the developer firm acts as PSP on this one
    }

    public function test_personal_drafts_are_never_asked(): void
    {
        $solo = $this->applicant('solo@contoh.test', name: 'Solo');
        $this->actingAs($solo)->get(route('portal.drafts.create'))->assertOk()->assertDontSee('Anda mewakili');
        $this->actingAs($solo)->post(route('portal.drafts.store'), $this->ljupForm())->assertRedirect();

        $this->assertNull(ApplicantDraft::query()->where('user_id', $solo->id)->sole()->company_role);
        $this->actingAs($this->pspHandler)->get(route('portal.drafts.create'))->assertOk()->assertSee('Anda mewakili');
    }

    public function test_a_draft_without_a_role_asks_for_it_and_blocks_inviting_and_paying(): void
    {
        $this->draft->forceFill(['company_role' => null])->save();

        $this->actingAs($this->pspHandler)->get(route('portal.drafts.edit', $this->draft))->assertOk()->assertSee('Anda mewakili');
        try {
            app(DraftPartyService::class)->invite($this->pspHandler, $this->draft->fresh(), '202001054321');
            $this->fail('Invited without a role.');
        } catch (ValidationException $e) {
            $this->assertSame(self::NEED_ROLE, $e->errors()['ssm_number'][0] ?? null);
        }
        try {
            app(CheckPaymentService::class)->start($this->pspHandler, $this->draft->fresh(), false);
            $this->fail('Payment started without a role.');
        } catch (ValidationException $e) {
            $this->assertSame(self::NEED_ROLE, $e->errors()['payment'][0] ?? null);
        }
    }

    public function test_the_registering_side_sets_the_role_until_another_party_is_involved(): void
    {
        $this->actingAs($this->pspHandler)->post(route('portal.drafts.role', $this->draft), ['company_role' => 'developer'])->assertRedirect();
        $this->assertSame('developer', $this->draft->fresh()->company_role);
        $this->assertSame(1, AuditLog::query()->where('event', 'draft_company_role_set')->count());

        $this->actingAs($this->pspHandler)->post(route('portal.drafts.role', $this->draft), ['company_role' => 'kontraktor'])
            ->assertSessionHasErrorsIn('parties', 'company_role');
        $this->assignOtherParty();
        $this->actingAs($this->devHandler)->post(route('portal.drafts.role', $this->draft), ['company_role' => 'psp'])->assertForbidden();
        $this->actingAs($this->pspHandler)->post(route('portal.drafts.role', $this->draft), ['company_role' => 'psp'])->assertStatus(409);
        $this->assertSame('developer', $this->draft->fresh()->company_role);
    }

    public function test_any_other_company_may_be_invited_and_the_panel_names_the_wanted_role(): void
    {
        $other = $this->applicant('admin@psp2.test', name: 'Admin Dua');
        app(CompanyService::class)->register($other, 'Perunding Dua', '202001099999');

        $this->actingAs($this->pspHandler)->get(route('portal.drafts.edit', $this->draft))->assertOk()->assertSee('Nombor SSM Pemaju');
        $party = app(DraftPartyService::class)->invite($this->pspHandler, $this->draft->fresh(), '202001099999');
        $this->assertSame('invited', $party->status);
        $this->actingAs($this->pspHandler)->get(route('portal.drafts.edit', $this->draft))->assertOk()
            ->assertSee('Perunding · PSP')->assertSee('Perunding Dua · Pemaju');
    }

    public function test_the_psp_role_holds_the_approved_outputs(): void
    {
        $access = app(DraftAccess::class);
        $this->draft->forceFill(['company_role' => 'developer'])->save();
        $this->assertSame($this->psp->id, $access->holdingCompanyId($this->draft->fresh())); // alone: the registering company

        $this->assignOtherParty();
        $this->assertSame($this->dev->id, $access->holdingCompanyId($this->draft->fresh())); // the other party is the PSP here

        $this->draft->forceFill(['company_role' => 'psp'])->save();
        $this->assertSame($this->psp->id, $access->holdingCompanyId($this->draft->fresh()));
    }
}
