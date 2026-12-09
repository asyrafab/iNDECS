<?php

declare(strict_types=1);

namespace Tests\Feature\Osc;

use App\Contracts\DocumentScanner;
use App\Enums\Osc\MeetingStatus;
use App\Enums\Osc\TablingPurpose;
use App\Models\Application;
use App\Models\AuditLog;
use App\Models\Osc\AgendaItem;
use App\Models\Osc\ApplicationDecisionReceipt;
use App\Models\Osc\Meeting;
use App\Models\User;
use App\Services\Osc\AgendaPaperService;
use App\Services\Osc\AgendaService;
use App\Services\Osc\MeetingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\Support\PkmPayload;
use Tests\TestCase;

final class NadiHallTest extends TestCase
{
    use PkmPayload;
    use RefreshDatabase;

    private User $secretary;

    private User $chair;

    private User $presenter;

    private Meeting $meeting;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        Notification::fake();
        $this->secretary = User::factory()->create(['role' => 'osc_secretary', 'department_id' => 'JPBD']);
        $this->chair = User::factory()->create(['role' => 'intake_officer', 'department_id' => 'JPBD']);
        $this->presenter = User::factory()->create(['role' => 'planning_officer', 'department_id' => 'JPBD']);
        $this->meeting = app(MeetingService::class)->create([
            'number' => 'Bil. 21/2026', 'scheduled_at' => now()->addWeek(), 'venue' => 'Bilik OSC',
            'proposal_cutoff_at' => now()->addDays(2), 'paper_cutoff_at' => now()->addDays(4),
            'chair_id' => $this->chair->id, 'secretary_id' => $this->secretary->id,
        ], $this->secretary);
    }

    private function item(string $title, User $presenter): AgendaItem
    {
        $agenda = app(AgendaService::class);
        $item = $agenda->proposeStandalone($this->meeting, [
            'standalone_type' => 'Penamaan Jalan', 'title' => $title, 'purpose' => TablingPurpose::Permohonan,
            'presenter_id' => $presenter->id, 'department_id' => 'JPBD',
        ], $this->secretary);

        return $agenda->accept($item, $item->row_version, $this->secretary);
    }

    private function publish(): void
    {
        app(AgendaService::class)->publish($this->meeting, $this->meeting->fresh()->row_version, $this->secretary);
    }

    public function test_secretary_adopts_and_presents_one_revision_with_scoped_followers(): void
    {
        $own = $this->item('Perkara pertama', $this->presenter);
        $other = $this->item('Perkara kedua', $this->secretary);
        $this->publish();
        $state = route('nadi.hall.state', $this->meeting);
        $screen = fn (string $mode): string => route('nadi.hall.show', ['meeting' => $this->meeting, 'mode' => $mode]);

        $this->actingAs($this->secretary)->get($screen('kawalan'))->assertOk()->assertSee('Guna agenda');
        $this->get($screen('dewan'))->assertOk()->assertDontSee('Guna agenda')->assertDontSee('Kembali ke paparan dewan');
        $this->getJson($state)->assertOk()->assertJsonPath('revision', 0);
        $this->putJson($state, ['expected_revision' => 0, 'version' => 1, 'view' => 'waiting'])
            ->assertOk()->assertJsonPath('revision', 1)->assertJsonPath('item', null);

        $camera = ['lon' => 100.405, 'lat' => 5.39, 'zoom' => 17.25, 'basemap' => 'imagery'];
        $this->putJson($state, ['expected_revision' => 1, 'version' => 1, 'item' => $own->id, 'view' => 'map', 'camera' => $camera])
            ->assertOk()->assertJsonPath('revision', 2)->assertJsonPath('camera.zoom', 17.25);
        $this->putJson($state, ['expected_revision' => 1, 'version' => 1, 'item' => $other->id, 'view' => 'summary'])->assertConflict();
        $this->publish();
        $this->getJson($state)->assertOk()->assertJsonPath('version', 1)->assertJsonPath('item', $own->id);
        $this->putJson($state, ['expected_revision' => 2, 'version' => 2, 'view' => 'waiting'])->assertConflict();

        $this->actingAs($this->chair)->get($screen('peserta'))->assertOk()->assertSee('Kembali ke paparan dewan');
        $this->get($screen('kawalan'))->assertForbidden();
        $this->putJson($state, ['expected_revision' => 2, 'version' => 1, 'item' => $other->id, 'view' => 'summary'])->assertForbidden();
        $this->getJson($state)->assertOk()->assertJsonPath('camera.lon', 100.405)
            ->assertJsonPath('camera.lat', 5.39)->assertJsonPath('camera.basemap', 'imagery');

        $this->actingAs($this->secretary)->putJson($state, ['expected_revision' => 2, 'version' => 1, 'item' => $other->id, 'view' => 'summary'])
            ->assertOk()->assertJsonPath('revision', 3)->assertJsonPath('camera', null);
        $this->actingAs($this->presenter)->getJson($state)->assertOk()->assertJsonPath('item', null)
            ->assertJsonPath('view', 'waiting')->assertJsonPath('visible_items', [$own->id]);
        $this->assertDatabaseHas('audit_logs', ['event' => 'osc_hall_agenda_adopted', 'actor_id' => $this->secretary->id]);
        $this->assertDatabaseHas('audit_logs', ['event' => 'osc_hall_item_presented', 'after_values->item_id' => $other->id]);

        $this->meeting->update(['status' => MeetingStatus::Closed]);
        $this->actingAs($this->secretary)->putJson($state, ['expected_revision' => 3, 'version' => 1, 'item' => $own->id, 'view' => 'summary'])
            ->assertConflict();
    }

    public function test_followers_can_load_the_exact_pinned_page_and_invalid_pages_do_not_change_the_hall(): void
    {
        foreach (['pdfinfo', 'pdftoppm'] as $tool) {
            if ((new Process([config('nadi.'.$tool), '-v']))->run() !== 0) {
                $this->markTestSkipped('Poppler binaries are required for PDF page rendering.');
            }
        }
        $item = $this->item('Perkara pertama', $this->presenter);
        Storage::fake('local');
        $this->mock(DocumentScanner::class)->shouldReceive('assertClean')->once();
        app(AgendaPaperService::class)->upload($item, UploadedFile::fake()->createWithContent('pages.pdf', $this->twoPagePdf()), $this->presenter);
        $this->publish();
        $state = route('nadi.hall.state', $this->meeting);

        $this->actingAs($this->secretary)->putJson($state, ['expected_revision' => 0, 'version' => 1, 'view' => 'waiting'])->assertOk();
        $command = ['expected_revision' => 1, 'version' => 1, 'item' => $item->id, 'view' => 'paper'];
        $this->putJson($state, $command + ['page' => 3])->assertUnprocessable();
        $this->putJson($state, $command + ['page' => 2])->assertOk()->assertJsonPath('revision', 2)->assertJsonPath('page', 2);
        $this->actingAs($this->chair)->getJson($state)->assertOk()->assertJsonPath('page', 2);

        $url = fn (int $page): string => route('nadi.agendas.paper.page', ['meeting' => $this->meeting, 'version' => 1, 'item' => $item, 'page' => $page]);
        $page2 = $this->get($url(2))->assertOk()->assertHeader('X-PDF-Pages', '2')->assertHeader('Content-Type', 'image/png')->getContent();
        $page1 = $this->get($url(1))->assertOk()->getContent();
        $this->assertStringStartsWith("\x89PNG", $page2);
        $this->assertNotSame($page1, $page2);
        $this->get($url(3))->assertNotFound();
        $this->assertDatabaseHas('audit_logs', ['event' => 'osc_paper_viewed', 'after_values->page' => 2]);
    }

    private function twoPagePdf(): string
    {
        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R 4 0 R] /Count 2 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 100 100] /Contents 5 0 R >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 100 100] /Contents 6 0 R >>',
        ];
        foreach (['10 10 50 80 re f', '20 20 60 30 re f'] as $line) {
            $objects[] = '<< /Length '.strlen($line)." >>\nstream\n{$line}\nendstream";
        }
        $pdf = "%PDF-1.4\n";
        $offsets = "0000000000 65535 f \n";
        foreach ($objects as $index => $object) {
            $offsets .= sprintf("%010d 00000 n \n", strlen($pdf));
            $pdf .= ($index + 1)." 0 obj\n{$object}\nendobj\n";
        }

        return $pdf.'xref'."\n0 7\n{$offsets}trailer\n<< /Root 1 0 R /Size 7 >>\nstartxref\n".strlen($pdf)."\n%%EOF\n";
    }

    public function test_only_the_latest_endorsed_proposal_can_be_confirmed_and_confirmation_is_immutable(): void
    {
        $item = $this->item('Perkara pertama', $this->presenter);
        $other = $this->item('Perkara kedua', $this->secretary);
        $this->publish();
        $this->openForDecision($item);
        $panel = route('nadi.decision.show', $this->meeting);
        $packet = ['item' => $item->id, 'presentation_revision' => 2];
        $this->getJson($panel)->assertForbidden();

        $this->actingAs($this->chair)->get(route('nadi.hall.show', $this->meeting))->assertOk()->assertSee('data-chair-actions', false);
        $this->get(route('nadi.hall.show', ['meeting' => $this->meeting, 'mode' => 'dewan']))->assertOk()->assertDontSee('data-chair-actions', false);
        $this->getJson($panel)->assertOk()->assertJsonPath('can_propose', false)->assertJsonPath('can_decide', false)->assertJsonPath('peraku_id', null);
        $this->decision('confirm', $packet + ['proposal_revision' => 0, 'peraku_id' => 1, 'outcome' => 'approved'])->assertConflict();
        $this->decision('proposal', $packet + ['proposal_revision' => 0, 'outcome' => 'approved'])->assertForbidden();

        $initial = ['outcome' => 'approved_with_conditions', 'text' => 'Cadangan', 'conditions' => "Syarat asal.\nSemak pelan."];
        $this->actingAs($this->presenter)->getJson($panel)->assertOk()->assertJsonPath('can_propose', true)->assertJsonPath('can_decide', false);
        $this->decision('proposal', $packet + ['proposal_revision' => 0, 'outcome' => 'approved_with_conditions'])->assertUnprocessable();
        $this->decision('proposal', $packet + ['proposal_revision' => 0] + $initial)->assertOk()->assertJsonPath('proposal_revision', 1);
        $peraku1 = $this->decision('peraku', $packet + ['proposal_revision' => 1])->assertOk()->json('peraku_id');
        $this->decision('peraku', $packet + ['proposal_revision' => 1])->assertOk()->assertJsonPath('peraku_id', $peraku1);
        $this->decision('proposal', $packet + ['proposal_revision' => 1] + $initial)->assertOk()->assertJsonPath('proposal_revision', 1);
        $old = $packet + ['proposal_revision' => 1, 'peraku_id' => $peraku1, 'outcome' => 'approved_with_conditions'];
        $this->decision('confirm', $old)->assertForbidden();

        $this->actingAs($this->chair)->getJson($panel)->assertOk()->assertJsonPath('peraku_id', $peraku1)->assertJsonPath('can_decide', true);
        $this->decision('confirm', array_replace($old, ['outcome' => 'rejected']))->assertConflict();
        $new = array_replace($initial, ['conditions' => "Serahkan pelan baharu.\nSemak tapak."]);
        $this->actingAs($this->presenter)->decision('proposal', $packet + ['proposal_revision' => 1] + $new)
            ->assertOk()->assertJsonPath('proposal_revision', 2);
        $this->actingAs($this->chair)->getJson($panel)->assertOk()->assertJsonPath('peraku_id', null)->assertJsonPath('proposal.conditions', $new['conditions']);
        $this->decision('confirm', $old)->assertConflict();
        $this->decision('confirm', array_replace($old, ['proposal_revision' => 2]))->assertConflict();
        $this->actingAs($this->presenter)->decision('peraku', $packet + ['proposal_revision' => 1])->assertConflict();
        $peraku2 = $this->decision('peraku', $packet + ['proposal_revision' => 2])->assertOk()->json('peraku_id');

        $hall = route('nadi.hall.state', $this->meeting);
        $this->actingAs($this->secretary)->putJson($hall, ['expected_revision' => 2, 'version' => 1, 'item' => $item->id,
            'view' => 'map', 'camera' => ['lon' => 100.4, 'lat' => 5.4, 'zoom' => 17.5]])->assertOk()->assertJsonPath('decision.status', 'endorsed');
        $confirmation = array_replace($old, ['proposal_revision' => 2, 'peraku_id' => $peraku2]);
        $id = $this->actingAs($this->chair)->decision('confirm', $confirmation)->assertOk()->json('decision_id');
        $this->getJson($panel)->assertOk()->assertJsonPath('decision.id', $id)->assertJsonPath('decision.conditions', $new['conditions'])->assertJsonPath('can_decide', false);
        $this->decision('confirm', array_replace($confirmation, ['peraku_id' => $peraku1]))->assertConflict();
        $this->actingAs($this->presenter)->decision('proposal', $packet + ['proposal_revision' => 2, 'outcome' => 'rejected'])->assertConflict();

        $this->actingAs($this->secretary)->getJson($hall)->assertOk()->assertJsonPath('decision.outcome_label', 'Diluluskan dengan Syarat')
            ->assertJsonMissingPath('decision.conditions');
        $this->putJson($hall, ['expected_revision' => 3, 'version' => 1, 'item' => $other->id, 'view' => 'summary'])->assertOk();
        $this->actingAs($this->chair)->decision('confirm', $confirmation)->assertOk()->assertJsonPath('decision_id', $id);
        $this->assertDatabaseCount('core.osc_nadi_proposals', 2);
        $this->assertDatabaseCount('core.osc_nadi_peraku', 2);
        $this->assertDatabaseCount('core.osc_nadi_decisions', 1);
        $this->assertSame(1, AuditLog::query()->where('event', 'osc_nadi_decision_confirmed')->count());
        $this->assertDatabaseHas('core.osc_nadi_decision_deliveries', ['decision_id' => $id, 'status' => 'not_linked']);
        $this->assertDatabaseCount('core.osc_application_decision_receipts', 0);
    }

    public function test_switching_away_and_back_requires_a_new_peraku_for_the_same_proposal(): void
    {
        $item = $this->item('Perkara pertama', $this->presenter);
        $other = $this->item('Perkara kedua', $this->secretary);
        $this->publish();
        $this->openForDecision($item);
        $command = ['item' => $item->id, 'presentation_revision' => 2];
        $this->actingAs($this->presenter)->decision('proposal', $command + ['proposal_revision' => 0, 'outcome' => 'deferred'])->assertOk();
        $first = $this->decision('peraku', $command + ['proposal_revision' => 1])->assertOk()->json('peraku_id');

        $hall = route('nadi.hall.state', $this->meeting);
        $this->actingAs($this->secretary)->putJson($hall, ['expected_revision' => 2, 'version' => 1, 'item' => $other->id, 'view' => 'summary'])->assertOk();
        $this->putJson($hall, ['expected_revision' => 3, 'version' => 1, 'item' => $item->id, 'view' => 'summary'])
            ->assertOk()->assertJsonPath('decision.status', 'waiting');
        $confirm = $command + ['proposal_revision' => 1, 'peraku_id' => $first, 'outcome' => 'deferred'];
        $this->actingAs($this->chair)->decision('confirm', $confirm)->assertConflict();
        $confirm['presentation_revision'] = 4;
        $this->decision('confirm', $confirm)->assertConflict();
        $new = ['item' => $item->id, 'presentation_revision' => 4, 'proposal_revision' => 1];
        $confirm['peraku_id'] = $this->actingAs($this->presenter)->decision('peraku', $new)->assertOk()->json('peraku_id');
        $this->assertNotSame($first, $confirm['peraku_id']);
        $this->actingAs($this->chair)->decision('confirm', $confirm)->assertOk();
    }

    #[DataProvider('unconditionalOutcomes')]
    public function test_chair_can_confirm_each_remaining_outcome(string $outcome, string $label): void
    {
        $item = $this->item('Perkara pertama', $this->presenter);
        $this->publish();
        $this->openForDecision($item);
        $command = ['item' => $item->id, 'presentation_revision' => 2];
        $this->actingAs($this->presenter)->decision('proposal', $command + ['proposal_revision' => 0, 'outcome' => $outcome])->assertOk();
        $peraku = $this->decision('peraku', $command + ['proposal_revision' => 1])->assertOk()->json('peraku_id');
        $this->actingAs($this->chair)->decision('confirm', $command + ['proposal_revision' => 1, 'outcome' => $outcome, 'peraku_id' => $peraku])->assertOk();
        $this->getJson(route('nadi.hall.state', $this->meeting))->assertOk()->assertJsonPath('decision.outcome_label', $label);
    }

    public static function unconditionalOutcomes(): array
    {
        return [['approved', 'Diluluskan'], ['rejected', 'Tolak'], ['deferred', 'Tangguh']];
    }

    public function test_linked_pkm_decision_is_acknowledged_and_displayed_once_with_exact_conditions(): void
    {
        [$application, $item] = $this->linkedPkm();
        $this->publish();
        $this->openForDecision($item);
        $terms = "Kemukakan pelan saliran.\nPatuhi lebar minimum yang dipersetujui.";
        $confirmation = $this->endorsedPacket($item, $terms);
        $id = $this->actingAs($this->chair)->decision('confirm', $confirmation)->assertOk()->json('decision_id');
        $this->decision('confirm', $confirmation)->assertOk()->assertJsonPath('decision_id', $id);

        $receipt = ApplicationDecisionReceipt::findOrFail($id);
        $this->assertSame($terms, $receipt->conditions);
        $this->assertSame($application->id, $receipt->application_id);
        $this->assertSame($this->chair->id, $receipt->confirmed_by);
        $this->assertDatabaseCount('core.osc_application_decision_receipts', 1);
        $this->assertSame(1, AuditLog::query()->where('event', 'osc_nadi_decision_acknowledged')->count());
        // A conditional decision starts the Borang J follow-up, which returns the PKM for compliance.
        $this->assertSame('committee_meeting', $application->fresh()->current_stage->value);
        $this->assertSame('returned_for_amendment', $application->fresh()->current_status->value);
        $this->assertDatabaseCount('perancang.pkm_condition_followups', 1);

        $this->getJson(route('nadi.decision.deliveries', $this->meeting))->assertForbidden();
        $outsider = User::factory()->create(['role' => 'building_officer', 'department_id' => 'JBANG']);
        $this->actingAs($outsider)->get(route('perancang.show', $application))->assertForbidden();
        $this->actingAs($this->secretary)->getJson(route('nadi.decision.deliveries', $this->meeting))->assertOk()
            ->assertJsonPath('deliveries.0.status', 'acknowledged')->assertJsonPath('deliveries.0.decision_id', $id)
            ->assertJsonPath('deliveries.0.label', 'Disahkan oleh iNDECS');
        $this->getJson(route('nadi.hall.state', $this->meeting))->assertOk()->assertJsonMissingPath('decision.acknowledged_at');
        $this->get(route('nadi.hall.show', ['meeting' => $this->meeting, 'mode' => 'kawalan']))->assertOk()->assertSee('Penghantaran keputusan');
        $this->get(route('nadi.hall.show', ['meeting' => $this->meeting, 'mode' => 'dewan']))->assertOk()->assertDontSee('Penghantaran keputusan');
        $this->actingAs($this->presenter)->get(route('perancang.show', $application))->assertOk()
            ->assertSee('id="keputusan"', false)->assertSee('Diluluskan dengan Syarat')->assertSee($terms)->assertSee($id);
    }

    public function test_transient_delivery_failure_preserves_confirmation_and_scheduler_acknowledges_on_retry(): void
    {
        [$application, $item] = $this->linkedPkm();
        $other = $this->item('Perkara kedua', $this->secretary);
        $this->publish();
        $this->openForDecision($item);
        $confirmation = $this->endorsedPacket($item, 'Serahkan pelan baharu.');
        $event = 'eloquent.creating: '.ApplicationDecisionReceipt::class;
        Event::listen($event, fn () => throw new \RuntimeException('Simulated receipt unavailable'));
        try {
            $id = $this->actingAs($this->chair)->decision('confirm', $confirmation)->assertOk()->json('decision_id');
        } finally {
            Event::forget($event);
        }

        $this->assertDatabaseHas('core.osc_nadi_decisions', ['id' => $id]);
        $this->assertDatabaseHas('core.osc_nadi_decision_deliveries', ['decision_id' => $id, 'status' => 'pending', 'issue' => 'retry_scheduled']);
        $this->assertDatabaseCount('core.osc_application_decision_receipts', 0);
        $hall = route('nadi.hall.state', $this->meeting);
        $this->actingAs($this->secretary)->putJson($hall, ['expected_revision' => 2, 'version' => 1, 'item' => $other->id, 'view' => 'summary'])->assertOk();
        $deliveries = route('nadi.decision.deliveries', $this->meeting);
        $this->getJson($deliveries)->assertOk()->assertJsonPath('deliveries.0.status', 'pending');
        $this->travel(2)->minutes();
        $this->artisan('osc:nadi-deliver-decisions')->assertSuccessful();
        $this->artisan('osc:nadi-deliver-decisions')->assertSuccessful();
        $this->assertDatabaseHas('core.osc_application_decision_receipts', ['decision_id' => $id, 'application_id' => $application->id]);
        $this->assertDatabaseCount('core.osc_application_decision_receipts', 1);
        $this->getJson($deliveries)->assertOk()->assertJsonPath('deliveries.0.status', 'acknowledged');
    }

    public function test_changed_application_link_requires_reconciliation_before_acknowledgement(): void
    {
        [$application, $item] = $this->linkedPkm();
        $this->publish();
        $this->openForDecision($item);
        $confirmation = $this->endorsedPacket($item, 'Serahkan pelan baharu.');
        $reference = 'OSC/2026/0143';
        $this->post(route('perancang.store'), $this->pkmPayload(extra: ['external_reference' => $reference]))->assertSessionHasNoErrors();
        $differentApplication = Application::query()->where('external_reference', $reference)->firstOrFail();
        $item->update(['application_id' => $differentApplication->id]);
        $id = $this->actingAs($this->chair)->decision('confirm', $confirmation)->assertOk()->json('decision_id');
        $this->assertDatabaseMissing('core.osc_application_decision_receipts', ['decision_id' => $id]);
        $this->assertDatabaseHas('core.osc_nadi_decision_deliveries', ['decision_id' => $id, 'status' => 'needs_review', 'issue' => 'application_link_changed']);

        $item->update(['application_id' => $application->id]);
        $this->artisan('osc:nadi-deliver-decisions', ['--decision' => $id])->expectsOutput('acknowledged')->assertSuccessful();
        $this->assertDatabaseHas('core.osc_application_decision_receipts', ['decision_id' => $id, 'application_id' => $application->id]);
    }

    /** @return array{Application, AgendaItem} */
    private function linkedPkm(): array
    {
        $this->actingAs($this->presenter)->post(route('perancang.store'), $this->pkmPayload())->assertSessionHasNoErrors();
        $application = Application::query()->latest('created_at')->latest('id')->firstOrFail();
        $service = app(AgendaService::class);
        $item = $service->proposeLinked($this->meeting, $application, TablingPurpose::Permohonan, $this->presenter, $this->secretary);

        return [$application, $service->accept($item, $item->row_version, $this->secretary)];
    }

    private function endorsedPacket(AgendaItem $item, string $terms): array
    {
        $packet = ['item' => $item->id, 'presentation_revision' => 2];
        $proposed = ['outcome' => 'approved_with_conditions', 'conditions' => $terms, 'text' => 'Cadangan Perancang'];
        $this->actingAs($this->presenter)->decision('proposal', $packet + ['proposal_revision' => 0] + $proposed)->assertOk();
        $peraku = $this->decision('peraku', $packet + ['proposal_revision' => 1])->assertOk()->json('peraku_id');

        return $packet + ['proposal_revision' => 1, 'peraku_id' => $peraku, 'outcome' => $proposed['outcome']];
    }

    public function test_steno_can_draft_in_parallel_and_the_decision_always_comes_from_the_chair_record(): void
    {
        $steno = $this->assignSteno();
        $item = $this->item('Perkara pertama', $this->presenter);
        $other = $this->item('Perkara kedua', $this->secretary);
        $this->publish();
        $this->openForDecision($item);
        $agendaId = $this->meeting->versions()->firstOrFail()->id;
        $minutes = route('nadi.minutes.show', ['meeting' => $this->meeting, 'item' => $item->id]);
        $save = route('nadi.minutes.update', ['meeting' => $this->meeting, 'item' => $item->id]);
        $preview = route('nadi.minutes.decision', ['meeting' => $this->meeting, 'item' => $item->id, 'agenda_version_id' => $agendaId]);
        $terms = "Kemukakan pelan saliran.\nKekalkan akses sedia ada.";
        $confirmation = $this->endorsedPacket($item, $terms);

        $this->actingAs($steno)->get(route('nadi.hall.show', $this->meeting))->assertOk()->assertSee('Draf minit STENO');
        $this->get(route('nadi.hall.show', ['meeting' => $this->meeting, 'mode' => 'dewan']))->assertOk()->assertDontSee('Draf minit STENO');
        $this->get($minutes)->assertOk()->assertSee('Menunggu keputusan Pengerusi')->assertDontSee($terms);
        $this->getJson($preview)->assertOk()->assertExactJson(['decision' => null]);

        $input = ['agenda_version_id' => $agendaId, 'expected_revision' => 0, 'discussion' => 'JPS membangkitkan isu saliran.',
            'actions' => [
                ['description' => 'Semak pelan', 'responsible_party' => 'JPS · SPT', 'due_on' => '2026-12-18'],
                ['description' => 'Rujuk semula kepada pembentang'],
                ['description' => ''],
            ],
            'decision' => ['outcome_label' => 'Tolak', 'conditions' => 'Syarat hasutan ujian'],
        ];
        $this->put($save, $input)->assertRedirect($minutes)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('core.osc_nadi_minute_item_drafts', ['agenda_item_id' => $item->id, 'revision' => 1, 'updated_by' => $steno->id]);
        $this->assertDatabaseCount('core.osc_nadi_decisions', 0);

        $id = $this->actingAs($this->chair)->decision('confirm', $confirmation)->assertOk()->json('decision_id');
        $this->assertDatabaseHas('core.osc_nadi_decision_deliveries', ['decision_id' => $id, 'status' => 'not_linked']);
        $this->actingAs($this->secretary)->putJson(route('nadi.hall.state', $this->meeting), [
            'expected_revision' => 2, 'version' => 1, 'item' => $other->id, 'view' => 'summary',
        ])->assertOk();

        $this->actingAs($steno)->getJson($preview)->assertOk()->assertJsonPath('decision.id', $id)
            ->assertJsonPath('decision.outcome_label', 'Diluluskan dengan Syarat')->assertJsonPath('decision.conditions', $terms);
        $this->get($minutes)->assertOk()->assertSee($terms)->assertSee('Semak pelan')->assertSee('JPS · SPT')
            ->assertSee('2026-12-18')->assertSee('Rujuk semula kepada pembentang')->assertDontSee('Syarat hasutan ujian');
        $this->get(route('nadi.minutes.show', ['meeting' => $this->meeting, 'item' => $other->id]))->assertOk()->assertDontSee('JPS membangkitkan isu saliran.');
        $this->meeting->update(['status' => MeetingStatus::Closed]);
        $this->put($save, array_replace($input, ['expected_revision' => 1, 'discussion' => 'Ringkasan disemak.']))->assertRedirect($minutes);
        $this->get($minutes)->assertOk()->assertSee('Ringkasan disemak.')->assertSee($terms);
        $this->assertDatabaseCount('core.osc_nadi_decisions', 1);
        $this->assertSame(2, AuditLog::query()->where('event', 'osc_nadi_minute_draft_saved')->count());
    }

    public function test_draft_access_stale_edits_and_validation_are_enforced(): void
    {
        $steno = $this->assignSteno();
        $item = $this->item('Perkara pertama', $this->presenter);
        $this->publish();
        $index = route('nadi.minutes.show', $this->meeting);
        $this->actingAs($steno)->get($index)->assertOk()->assertSee('Setiausaha OSC belum menggunakan agenda');
        $this->openForDecision($item);
        $agenda = $this->meeting->versions()->firstOrFail();
        $other = $this->item('Perkara belum digunakan', $this->presenter);
        $this->publish();
        $newAgenda = $this->meeting->versions()->reorder()->latest('version')->firstOrFail();
        $save = route('nadi.minutes.update', ['meeting' => $this->meeting, 'item' => $item->id]);
        $preview = route('nadi.minutes.decision', ['meeting' => $this->meeting, 'item' => $item->id, 'agenda_version_id' => $agenda->id]);
        $input = ['agenda_version_id' => $agenda->id, 'expected_revision' => 0, 'discussion' => 'Ringkasan sebelum keputusan.'];

        $this->get($index)->assertForbidden();
        $this->actingAs($this->chair)->getJson($preview)->assertForbidden();
        $this->putJson($save, $input)->assertForbidden();
        $this->actingAs($steno)->get(route('nadi.minutes.show', ['meeting' => $this->meeting, 'item' => $other->id]))->assertNotFound();
        $this->putJson(route('nadi.minutes.update', ['meeting' => $this->meeting, 'item' => $other->id]), $input)->assertNotFound();
        $this->from($index)->put($save, array_replace($input, ['agenda_version_id' => $newAgenda->id]))->assertRedirect($index)->assertSessionHasErrors('draft');
        $this->from($index)->put($save, $input + ['draft_item_id' => $item->id, 'actions' => [['responsible_party' => 'JPS', 'due_on' => 'bad-date']]])
            ->assertRedirect($index)->assertSessionHasErrors(['actions.0.description', 'actions.0.due_on']);
        $this->get($index)->assertOk()->assertSee('JPS');
        $this->put($save, $input)->assertRedirect()->assertSessionHasNoErrors();
        $this->from($index)->put($save, array_replace($input, ['discussion' => 'Teks daripada tab lama.']))->assertRedirect($index)->assertSessionHasErrors('draft');
        $this->assertDatabaseHas('core.osc_nadi_minute_item_drafts', ['agenda_item_id' => $item->id, 'revision' => 1, 'discussion' => $input['discussion']]);

        $this->meeting->update(['status' => MeetingStatus::MinutesConfirmed]);
        $this->get($index)->assertOk()->assertSee('Minit mesyuarat telah disahkan.')->assertSee($input['discussion']);
        $this->putJson($save, array_replace($input, ['expected_revision' => 1]))->assertConflict();
    }

    private function assignSteno(): User
    {
        $steno = User::factory()->create(['role' => 'intake_officer', 'department_id' => 'JPBD']);
        $this->meeting = app(MeetingService::class)->setMembers($this->meeting, [
            'chair_id' => $this->chair->id, 'secretary_id' => $this->secretary->id, 'steno_id' => $steno->id,
        ], $this->meeting->row_version, $this->secretary);

        return $steno;
    }

    public function test_nadi_entry_sign_in_returns_to_the_requested_minutes_screen(): void
    {
        $steno = $this->assignSteno();
        $steno->forceFill(['staff_number' => '900001'])->save();
        $item = $this->item('Draf untuk semakan', $this->presenter);
        $this->publish();
        $this->openForDecision($item);
        $this->post(route('nadi.logout'))->assertRedirect(route('nadi.home'));

        $url = route('nadi.minutes.show', ['meeting' => $this->meeting, 'item' => $item->id]);
        $this->get(route('nadi.home'))->assertOk()->assertSee('by iNDECS')->assertSee('Log masuk kakitangan');
        $this->get($url)->assertRedirect(route('nadi.login'));
        $this->get(route('nadi.login'))->assertOk()->assertSee('ID pengguna atau emel')->assertSee(route('nadi.login.store'))->assertDontSee('by iNDECS');
        $this->post(route('nadi.login.store'), ['email' => '900001', 'password' => 'password'])->assertRedirect($url);
        $this->assertAuthenticatedAs($steno);
        $this->get(route('nadi.home'))->assertOk()->assertSee($this->meeting->number)->assertSee('Draf minit STENO')
            ->assertDontSee('Kawalan dewan')->assertDontSee('by iNDECS');
        $this->get($url)->assertOk()->assertSee('Draf untuk semakan')->assertDontSee('by iNDECS');
    }

    private function openForDecision(AgendaItem $item): void
    {
        $hall = route('nadi.hall.state', $this->meeting);
        $this->actingAs($this->secretary)->putJson($hall, ['expected_revision' => 0, 'version' => 1, 'view' => 'waiting'])->assertOk();
        $this->putJson($hall, ['expected_revision' => 1, 'version' => 1, 'item' => $item->id, 'view' => 'summary'])->assertOk();
    }

    private function decision(string $action, array $command): TestResponse
    {
        return $this->postJson(route('nadi.decision.change', ['meeting' => $this->meeting, 'action' => $action]), $command);
    }
}
