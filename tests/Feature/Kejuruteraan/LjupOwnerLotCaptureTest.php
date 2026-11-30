<?php

declare(strict_types=1);

namespace Tests\Feature\Kejuruteraan;

use App\Contracts\DocumentScanner;
use App\Models\ApplicantDraft;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\Kejuruteraan\LjupParticulars;
use App\Services\PaidCheck\PaidCheckJourneyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** KEJ-001: the owner and lots shown on the public verify page are captured on the LJUP form. */
final class LjupOwnerLotCaptureTest extends TestCase
{
    use BuildsHandedOverLjup, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLjupOfficerWorld();
        $this->app->instance(DocumentScanner::class, new class implements DocumentScanner
        {
            public function assertClean(string $path): void {}
        });
    }

    private function form(array $overrides = []): array
    {
        return array_replace(['application_type_id' => 'LJUP', 'title' => 'Lampu jalan Taman Uji', 'lighting_types' => ['BESI'],
            'owner_name' => 'Syarikat Taman Bukit Sdn Bhd',
            'lots' => [['lot_number' => '1234', 'district' => 'Seberang Perai Tengah', 'mukim' => 'Mukim 5']]], $overrides);
    }

    public function test_ljup_draft_requires_owner(): void
    {
        $this->actingAs($this->applicant())->post(route('portal.drafts.store'), $this->form(['owner_name' => '']))
            ->assertSessionHasErrors('owner_name');
    }

    public function test_ljup_draft_requires_a_lot(): void
    {
        $this->actingAs($this->applicant())->post(route('portal.drafts.store'), $this->form(['lots' => []]))
            ->assertSessionHasErrors('lots');
    }

    public function test_ljup_lot_mukim_must_be_in_its_seberang_perai_district(): void
    {
        $user = $this->applicant();
        $this->actingAs($user)->post(route('portal.drafts.store'), $this->form(['lots' => [['lot_number' => '1', 'district' => 'Seberang Perai Tengah', 'mukim' => 'Mukim 99']]]))
            ->assertSessionHasErrors('lots.0.mukim');
        $this->actingAs($user)->post(route('portal.drafts.store'), $this->form(['lots' => [['lot_number' => '1', 'district' => 'Kuala Lumpur', 'mukim' => 'Mukim 5']]]))
            ->assertSessionHasErrors('lots.0.district');
        $this->actingAs($user)->post(route('portal.drafts.store'), $this->form(['lots' => [['lot_number' => '1', 'district' => 'Seberang Perai Tengah', 'mukim' => 'Bandar Butterworth']]]))
            ->assertSessionHasErrors('lots.0.mukim');
    }

    public function test_valid_ljup_draft_saves_owner_and_lots(): void
    {
        $user = $this->applicant();
        $this->actingAs($user)->post(route('portal.drafts.store'), $this->form(['lots' => [['lot_number' => ' 1234 ', 'district' => 'Seberang Perai Tengah', 'mukim' => 'Mukim 5', 'extra' => 'x']]]))->assertSessionHasNoErrors();

        $draft = ApplicantDraft::query()->ownedBy($user)->sole();
        $this->assertSame('Syarikat Taman Bukit Sdn Bhd', $draft->owner_name);
        // Only the three lot fields are kept (jsonb does not keep key order).
        $this->assertEquals([['lot_number' => '1234', 'district' => 'Seberang Perai Tengah', 'mukim' => 'Mukim 5']], $draft->lots);
    }

    public function test_non_ljup_drafts_ignore_owner_and_lots(): void
    {
        $user = $this->applicant();
        $this->actingAs($user)->post(route('portal.drafts.store'), ['application_type_id' => 'PKM', 'title' => 'Rumah',
            'owner_name' => 'X', 'lots' => [['lot_number' => '1', 'district' => 'Nowhere', 'mukim' => 'Nowhere']]])->assertSessionHasNoErrors();

        $draft = ApplicantDraft::query()->ownedBy($user)->sole();
        $this->assertNull($draft->owner_name);
        $this->assertNull($draft->lots);
    }

    public function test_paid_journey_links_owner_party_and_lots(): void
    {
        [$application] = $this->paidLjup(handOver: false);

        $current = app(LjupParticulars::class)->current($application);
        $this->assertSame('Syarikat Ujian Lampu Sdn Bhd', $current['owner']);
        $this->assertSame([['lot_number' => '101', 'mukim' => 'Mukim 6', 'district' => 'Seberang Perai Tengah']], $current['lots']);
        $this->assertSame(1, $application->lots()->count());
        $this->assertSame(1, $application->parties()->wherePivot('role', 'owner')->count());
        $this->assertTrue(AuditLog::query()->where('event', 'ljup_particulars_linked')->where('auditable_id', $application->id)->exists());
    }

    public function test_relinking_replaces_owner_and_lots_and_reuses_existing_lot_rows(): void
    {
        [$application] = $this->paidLjup(handOver: false);
        [$other] = $this->paidLjup(handOver: false);
        $actor = User::factory()->create(['department_id' => 'JKEJ', 'role' => 'engineering_officer']);

        app(LjupParticulars::class)->link($application, 'Pemaju Baharu Bhd',
            [['lot_number' => '555', 'district' => 'Seberang Perai Utara', 'mukim' => 'Bandar Butterworth']], $actor->id);

        $current = app(LjupParticulars::class)->current($application->fresh());
        $this->assertSame('Pemaju Baharu Bhd', $current['owner']);
        $this->assertSame([['lot_number' => '555', 'mukim' => 'Bandar Butterworth', 'district' => 'Seberang Perai Utara']], $current['lots']);
        $this->assertSame(1, $application->parties()->wherePivot('role', 'owner')->count());
        // The other application still points at the shared lot 101 row.
        $this->assertSame(1, $other->lots()->where('lot_number', '101')->count());
    }

    public function test_amendment_relinks_particulars(): void
    {
        [$application, $journey] = $this->paidLjup(handOver: false);
        $draft = $journey->draft()->firstOrFail();
        $draft->forceFill(['owner_name' => 'Pemilik Pindaan Bhd'])->save();

        app(PaidCheckJourneyService::class)->submitAmendment(User::query()->findOrFail($draft->user_id), $journey->fresh());

        $this->assertSame('Pemilik Pindaan Bhd', app(LjupParticulars::class)->current($application->fresh())['owner']);
    }
}
