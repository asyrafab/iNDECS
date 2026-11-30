<?php

declare(strict_types=1);

namespace Tests\Feature\Signing;

use App\Contracts\PdfSigner;
use App\Models\IssuedLetter;
use App\Models\SignedDocument;
use App\Services\Signing\VerificationCode;
use App\Services\Signing\VerificationPresenter;
use App\Support\Signing\SignatureRequest;
use App\Support\Signing\SignatureResult;
use App\Support\Signing\SigningFailed;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Kejuruteraan\BuildsIssuableLjup;
use Tests\TestCase;

/** KEJ-001 Task 6: the public verification page (anyone holding the code). */
final class VerifyPageTest extends TestCase
{
    use BuildsIssuableLjup, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLjupOfficerWorld();
        $this->approveTemplates();
        config(['signing.approved_plan_types.LJUP' => ['kej_ljup_pelan_lampu']]);
    }

    private function issued(string $outcome = 'approve'): IssuedLetter
    {
        [$application, $decision, $approver] = $this->confirmedLjup($outcome);
        DB::table('core.applications')->where('id', $application->id)->update(['description' => 'SENTINEL-ALAMAT No 9 Jalan Rahsia']);
        $this->actingAs($approver)->withSession(['auth.password_confirmed_at' => time()])
            ->post(route('kejuruteraan.letters.issue', [$application, $decision]));
        auth()->logout();

        return IssuedLetter::query()->latest('created_at')->firstOrFail();
    }

    public function test_letter_page_shows_record_fields_and_masked_names(): void
    {
        $letter = $this->issued();

        $this->get(route('verify.show', $letter->verification_code))->assertOk()
            ->assertSee('Surat keputusan')->assertSee($letter->reference_no)->assertSee($letter->application->application_reference)
            ->assertSee('Lulus')->assertSee('Aktif')->assertSee('Lot 101')->assertSee('Mukim 6')
            ->assertSee('Syarikat U. L. S. B.')->assertDontSee('Syarikat Ujian Lampu Sdn Bhd')
            ->assertSee('Jabatan Kejuruteraan, MBSP')->assertSee('pelan_lampu.pdf')
            ->assertSee('Pemohon U.')->assertDontSee('Pemohon Ujian');
    }

    public function test_page_never_shows_address_or_private_fields(): void
    {
        $letter = $this->issued();

        $page = $this->get(route('verify.show', $letter->verification_code))->assertOk()->getContent();
        $this->assertStringNotContainsString('SENTINEL-ALAMAT', $page);
        $this->assertStringNotContainsString('Perunding Ujian', $page); // recipient address block
        $this->assertStringNotContainsString('Teks surat keputusan', $page);
        $this->assertStringNotContainsString($letter->storage_path, $page);
        $this->assertStringNotContainsString('@example.test', $page);
    }

    public function test_plan_page_links_to_letter(): void
    {
        $letter = $this->issued();
        $plan = SignedDocument::query()->where('kind', 'approved_plan')->sole();

        $this->get(route('verify.show', $plan->verification_code))->assertOk()
            ->assertSee('Pelan diluluskan')->assertSee('pelan_lampu.pdf')->assertSee(route('verify.show', $letter->verification_code));
    }

    public function test_listed_file_explains_why_it_is_not_signed(): void
    {
        $this->issued();
        $listed = SignedDocument::query()->where('kind', 'listed')->firstOrFail();

        $this->get(route('verify.show', $listed->verification_code))->assertOk()
            ->assertSee('Fail disenaraikan')->assertSee('dokumen sokongan atau dokumen pihak lain');
    }

    public function test_pending_and_unknown_codes_render_the_same_not_found_page(): void
    {
        $this->flakySignerOnce();
        $letter = $this->issued();
        $this->assertSame('pending', $letter->state);

        $pending = $this->get(route('verify.show', $letter->verification_code))->assertNotFound()->assertSee('Kod tidak dijumpai');
        $unknown = $this->get(route('verify.show', 'ZZZZZZZZZZZZ'))->assertNotFound()->assertSee('Kod tidak dijumpai');
        $strip = fn (string $html, string $code): string => str_replace([$code, VerificationCode::format($code)], '', $html);
        $this->assertSame($strip($unknown->getContent(), 'ZZZZZZZZZZZZ'), $strip($pending->getContent(), $letter->verification_code));
    }

    public function test_revoked_and_superseded_status_labels(): void
    {
        $letter = $this->issued();
        $letter->forceFill(['status' => 'revoked', 'revoked_at' => now(), 'revoke_reason' => 'SEBAB-DALAMAN'])->save();

        $this->get(route('verify.show', $letter->verification_code))->assertOk()->assertSee('Dibatalkan')->assertDontSee('SEBAB-DALAMAN');
        $plan = SignedDocument::query()->where('kind', 'approved_plan')->sole();
        $this->get(route('verify.show', $plan->verification_code))->assertOk()->assertSee('Dibatalkan');

        $newer = $this->issued('reject');
        $letter->forceFill(['status' => 'superseded', 'superseded_by' => $newer->id])->save();
        $this->get(route('verify.show', $letter->verification_code))->assertOk()->assertSee('Digantikan')
            ->assertSee(route('verify.show', $newer->verification_code));
    }

    public function test_lookup_normalises_code(): void
    {
        $letter = $this->issued();
        $typed = strtolower(VerificationCode::format($letter->verification_code));

        $this->get(route('verify.index'))->assertOk()->assertSee('Sahkan dokumen');
        $this->post(route('verify.lookup'), ['code' => ' '.$typed.' '])->assertRedirect(route('verify.show', $letter->verification_code));
        $this->get(route('verify.show', $typed))->assertRedirect(route('verify.show', $letter->verification_code));
        $this->post(route('verify.lookup'), ['code' => ''])->assertSessionHasErrors('code');
    }

    public function test_hash_check_signed_unsigned_none(): void
    {
        $letter = $this->issued();
        $check = fn (string $hash) => $this->postJson(route('verify.hash', $letter->verification_code), ['sha256' => $hash]);

        $check($letter->signed_sha256)->assertOk()->assertExactJson(['result' => 'signed']);
        $check($letter->unsigned_sha256)->assertOk()->assertExactJson(['result' => 'unsigned']);
        $check(str_repeat('a', 64))->assertOk()->assertExactJson(['result' => 'none']);
        $check('not-a-hash')->assertStatus(422);
        $this->postJson(route('verify.hash', 'ZZZZZZZZZZZZ'), ['sha256' => str_repeat('a', 64)])->assertNotFound();
    }

    public function test_routes_are_throttled(): void
    {
        foreach (range(1, 30) as $ignored) {
            $this->get(route('verify.show', 'ZZZZZZZZZZZZ'));
        }
        $this->get(route('verify.show', 'ZZZZZZZZZZZZ'))->assertStatus(429);
    }

    public function test_mask(): void
    {
        $this->assertSame('Syarikat T. B. S. B.', VerificationPresenter::mask('Syarikat Taman Bukit Sdn Bhd'));
        $this->assertSame('Ali', VerificationPresenter::mask('Ali'));
        $this->assertSame('', VerificationPresenter::mask('  '));
        $this->assertSame('Tan A.', VerificationPresenter::mask('Tan  ah'));
    }

    private function flakySignerOnce(): void
    {
        $this->app->instance(PdfSigner::class, new class implements PdfSigner
        {
            public function sign(string $inputPath, string $outputPath, SignatureRequest $request): SignatureResult
            {
                throw new SigningFailed('down');
            }
        });
    }
}
