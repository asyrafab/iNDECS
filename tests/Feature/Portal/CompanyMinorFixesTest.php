<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Models\Company;
use App\Models\CompanyMember;
use App\Notifications\Portal\CompanyJoinRequested;
use App\Notifications\Portal\CompanyMembershipDecided;
use App\Services\Portal\CompanyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** PRC-001 Part 1 deferred review minors: leave lock order, same-SSM race, mail escaping, handlers on untyped drafts. */
final class CompanyMinorFixesTest extends TestCase
{
    use BuildsTwoCompanyDraft, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLjupOfficerWorld();
        Notification::fake();
        $this->setUpTwoCompanies();
    }

    /** M-1: remove() locks the company then its members; leave() must take the same order. */
    public function test_leaving_locks_the_company_before_the_membership(): void
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        app(CompanyService::class)->leave($this->pspMember);
        $locks = array_values(array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $q) => str_contains($q, 'for update')));
        DB::disableQueryLog();

        $this->assertNotEmpty($locks);
        $this->assertStringContainsString('"companies"', $locks[0]);
        $this->assertNull($this->pspMember->fresh()->activeMembership());
    }

    /** M-3: a registration racing another one for the same SSM gets the usual message, not a server error. */
    public function test_same_ssm_registered_meanwhile_gives_the_usual_message(): void
    {
        $user = $this->applicant('baru@syarikat.test', name: 'Pengguna Baru');
        Company::creating(function (Company $company): void {
            // The other request commits between this request's check and its insert.
            DB::table('core.companies')->insert(['id' => (string) str()->ulid(), 'type' => 'psp', 'name' => 'Pantas',
                'ssm_number' => $company->ssm_number, 'status' => 'active', 'created_by' => $this->pspAdmin->id, 'created_at' => now(), 'updated_at' => now()]);
        });

        try {
            app(CompanyService::class)->register($user, 'psp', 'Lambat', '202101099999');
            $this->fail('No validation error.');
        } catch (ValidationException $e) {
            $this->assertSame('Syarikat dengan nombor SSM ini sudah berdaftar. Mohon untuk menyertainya.', $e->errors()['ssm_number'][0]);
        }
    }

    /** M-5: mail lines are escaped by the mail template; names must not be escaped twice. */
    public function test_company_mails_show_names_unescaped(): void
    {
        $this->psp->forceFill(['name' => 'Perunding & Rakan'])->save();
        $this->pspMember->forceFill(['name' => "O'Neil & Co"])->save();
        $member = CompanyMember::query()->where('user_id', $this->pspMember->id)->sole();

        $lines = implode(' ', (new CompanyJoinRequested($member->id))->toMail($this->pspAdmin)->introLines)
            .' '.implode(' ', (new CompanyMembershipDecided($member->id))->toMail($this->pspMember)->introLines);

        $this->assertStringContainsString("O'Neil & Co memohon untuk menyertai Perunding & Rakan", $lines);
        $this->assertStringContainsString('menyertai Perunding & Rakan telah', $lines);
        $this->assertStringNotContainsString('&amp;', $lines);
        $this->assertStringNotContainsString('&#039;', $lines);
    }

    /** M-6: who handles a company draft can be managed before its application type is set. */
    public function test_handlers_section_shows_on_untyped_company_drafts(): void
    {
        $this->draft->forceFill(['application_type_id' => null])->save();

        $this->actingAs($this->pspAdmin)->get(route('portal.drafts.edit', $this->draft))->assertOk()
            ->assertSee('Pengendali draf')->assertSee('Jenis permohonan belum ditentukan');
    }
}
