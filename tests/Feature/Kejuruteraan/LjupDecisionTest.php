<?php

declare(strict_types=1);

namespace Tests\Feature\Kejuruteraan;

use App\Models\Application;
use App\Models\ApplicationDecision;
use App\Models\ApplicationRecommendation;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\ApplicationRecommendationService;
use App\Services\Kejuruteraan\LjupParticulars;
use App\Services\Kejuruteraan\LjupRecommendationSource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\TestCase;

/** KEJ-001 Task 4: a separate delegated approver confirms or returns the latest LJUP recommendation. */
final class LjupDecisionTest extends TestCase
{
    use BuildsHandedOverLjup, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLjupOfficerWorld();
    }

    private function recommend(User $actor, Application $application, string $outcome = 'approve'): ApplicationRecommendation
    {
        $source = app(LjupRecommendationSource::class);
        $context = app(ApplicationRecommendationService::class)->context($actor, $application->id, $source);

        return app(ApplicationRecommendationService::class)->record($actor, $application->id, $source, [
            'expected_revision' => $context['revision'], 'source_hash' => $context['source_hash'], 'outcome' => $outcome,
            'reasons' => 'Pelan mematuhi piawaian.', 'conditions' => 'Tiang mengikut pelan.', 'evidence_references' => 'Pelan lampu, hlm 1.',
            'missing_document_explanation' => 'Tiada.', 'recipient' => "Perunding\nAlamat", 'subject' => 'Keputusan LJUP', 'letter_body' => 'Teks surat.',
        ]);
    }

    /** @return array{0: Application, 1: ApplicationRecommendation, 2: User} */
    private function recommended(string $outcome = 'approve'): array
    {
        [$application] = $this->paidLjup();

        return [$application, $this->recommend($this->engineer(), $application, $outcome), $this->engineer('kejuruteraan_ljup_approver')];
    }

    private function confirm(User $approver, Application $application, ApplicationRecommendation $recommendation, array $extra = [])
    {
        return $this->actingAs($approver)->post(route('kejuruteraan.decisions.confirm', $application),
            ['recommendation_id' => $recommendation->id, 'expected_revision' => $recommendation->revision] + $extra);
    }

    public function test_approver_confirms_latest_recommendation_and_pins_snapshot(): void
    {
        [$application, $recommendation, $approver] = $this->recommended();

        $this->confirm($approver, $application, $recommendation, ['note' => 'Disahkan.'])->assertRedirect()->assertSessionHasNoErrors();

        $decision = ApplicationDecision::query()->sole();
        $this->assertSame('confirmed', $decision->kind);
        $this->assertSame('approve', $decision->outcome);
        $this->assertSame($recommendation->id, $decision->recommendation_id);
        $this->assertSame($recommendation->revision, $decision->recommendation_revision);
        $this->assertSame($recommendation->source_hash, $decision->source_hash);
        $this->assertSame($recommendation->source_snapshot['accepted_submission_id'], $decision->accepted_submission_id);
        $this->assertSame($recommendation->source_snapshot['document_set_hash'], $decision->document_set_hash);
        $this->assertSame($approver->id, $decision->actor_id);
        $this->assertSame('Syarikat Ujian Lampu Sdn Bhd', $decision->particulars['owner']);
        $this->assertSame('101', $decision->particulars['lots'][0]['lot_number']);
        $this->assertTrue(AuditLog::query()->where('event', 'ljup_decision_confirmed')->where('actor_id', $approver->id)->exists());
        // Confirming is not issuing: no status change.
        $this->assertSame('technical_circulation', $application->fresh()->current_stage->value);
    }

    public function test_decisions_are_immutable(): void
    {
        [$application, $recommendation, $approver] = $this->recommended();
        $this->confirm($approver, $application, $recommendation);

        $this->expectException(LogicException::class);
        ApplicationDecision::query()->sole()->forceFill(['note' => 'ubah'])->save();
    }

    public function test_recommender_cannot_confirm_own_recommendation(): void
    {
        [$application] = $this->paidLjup();
        $approver = $this->engineer('kejuruteraan_ljup_approver');
        $recommendation = $this->recommend($approver, $application);

        $this->confirm($approver, $application, $recommendation)->assertForbidden();
        $this->assertSame(0, ApplicationDecision::query()->count());
    }

    public function test_officer_without_decide_cannot_confirm_or_see_actions(): void
    {
        [$application, $recommendation] = $this->recommended();
        $senior = $this->engineer('senior_engineering_officer');

        $this->confirm($senior, $application, $recommendation)->assertForbidden();
        $this->actingAs($senior)->get(route('kejuruteraan.show', $application))->assertOk()
            ->assertSee('Keputusan dan surat')->assertDontSee('Sahkan keputusan');
    }

    public function test_approver_sees_confirm_and_return_actions(): void
    {
        [$application, , $approver] = $this->recommended();

        $this->actingAs($approver)->get(route('kejuruteraan.show', $application))->assertOk()
            ->assertSee('Sahkan keputusan')->assertSee('Kembalikan kepada pegawai');
    }

    public function test_approver_from_other_district_cannot_see_record(): void
    {
        [$application, $recommendation] = $this->recommended();
        $approver = $this->engineer('kejuruteraan_ljup_approver', 'Seberang Perai Utara');

        $this->confirm($approver, $application, $recommendation)->assertNotFound();
    }

    public function test_stale_revision_conflicts(): void
    {
        [$application, $first, $approver] = $this->recommended();
        $this->recommend($this->engineer(), $application);

        $this->confirm($approver, $application, $first)->assertStatus(409);
        $this->assertSame(0, ApplicationDecision::query()->count());
    }

    public function test_changed_evidence_conflicts(): void
    {
        [$application, $recommendation, $approver] = $this->recommended();
        DB::table('core.applications')->where('id', $application->id)->increment('row_version');

        $this->confirm($approver, $application, $recommendation)->assertStatus(409);
    }

    public function test_confirm_requires_owner_and_lots(): void
    {
        [$application, $recommendation, $approver] = $this->recommended();
        DB::table('core.application_lots')->where('application_id', $application->id)->delete();

        $this->confirm($approver, $application, $recommendation)->assertSessionHasErrors('lots', null, 'decision');
        $this->assertSame(0, ApplicationDecision::query()->count());
    }

    public function test_confirm_requires_lots_in_seberang_perai(): void
    {
        [$application, $recommendation, $approver] = $this->recommended();
        DB::table('core.lots')->whereIn('id', DB::table('core.application_lots')->where('application_id', $application->id)->pluck('lot_id'))
            ->update(['district' => 'Kuala Lumpur']);

        $this->confirm($approver, $application, $recommendation)->assertSessionHasErrors('lots', null, 'decision');
    }

    public function test_return_records_note_and_blocks_second_decision(): void
    {
        [$application, $recommendation, $approver] = $this->recommended();

        $this->actingAs($approver)->post(route('kejuruteraan.decisions.return', $application),
            ['recommendation_id' => $recommendation->id, 'expected_revision' => 1, 'note' => ''])->assertSessionHasErrors('note', null, 'decision');
        $this->actingAs($approver)->post(route('kejuruteraan.decisions.return', $application),
            ['recommendation_id' => $recommendation->id, 'expected_revision' => 1, 'note' => 'Semak semula syarat.'])->assertRedirect();

        $decision = ApplicationDecision::query()->sole();
        $this->assertSame('returned', $decision->kind);
        $this->assertSame('Semak semula syarat.', $decision->note);
        $this->confirm($approver, $application, $recommendation)->assertStatus(409);
        $this->assertTrue(AuditLog::query()->where('event', 'ljup_decision_returned')->exists());
    }

    public function test_amend_outcome_can_be_confirmed(): void
    {
        [$application, $recommendation, $approver] = $this->recommended('amend');

        $this->confirm($approver, $application, $recommendation)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('amend', ApplicationDecision::query()->sole()->outcome);
    }

    public function test_particulars_correction_is_audited_and_locked_after_confirm(): void
    {
        [$application, $recommendation, $approver] = $this->recommended();
        $officer = $this->engineer();
        $payload = ['owner_name' => 'Pemaju Betul Bhd', 'lots' => [['lot_number' => '202', 'district' => 'Seberang Perai Tengah', 'mukim' => 'Mukim 7']]];

        $this->actingAs($officer)->post(route('kejuruteraan.particulars.update', $application), $payload)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('Pemaju Betul Bhd', app(LjupParticulars::class)->current($application)['owner']);
        $this->assertTrue(AuditLog::query()->where('event', 'ljup_particulars_linked')->where('actor_id', $officer->id)->exists());

        $this->actingAs($officer)->post(route('kejuruteraan.particulars.update', $application),
            ['owner_name' => 'X', 'lots' => [['lot_number' => '1', 'district' => 'Seberang Perai Tengah', 'mukim' => 'Bandar Butterworth']]])
            ->assertSessionHasErrors('lots.0.mukim', null, 'particulars');

        $this->confirm($approver, $application, $recommendation)->assertSessionHasNoErrors();
        $this->actingAs($officer)->post(route('kejuruteraan.particulars.update', $application), $payload)->assertStatus(409);
    }
}
