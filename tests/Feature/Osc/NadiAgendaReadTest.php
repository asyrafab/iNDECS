<?php

declare(strict_types=1);

namespace Tests\Feature\Osc;

use App\Contracts\DocumentScanner;
use App\Enums\Osc\TablingPurpose;
use App\Models\Gis\GisLayer;
use App\Models\Osc\AgendaItem;
use App\Models\Osc\AgendaVersion;
use App\Models\Osc\Meeting;
use App\Models\User;
use App\Services\Osc\AgendaPaperService;
use App\Services\Osc\AgendaService;
use App\Services\Osc\LayoutImageService;
use App\Services\Osc\MeetingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class NadiAgendaReadTest extends TestCase
{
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
        Storage::fake('local');
        $this->mock(DocumentScanner::class)->shouldReceive('assertClean')->zeroOrMoreTimes();
        $this->secretary = User::factory()->create(['role' => 'osc_secretary', 'department_id' => 'JPBD']);
        $this->chair = User::factory()->create(['role' => 'intake_officer', 'department_id' => 'JPBD']);
        $this->presenter = User::factory()->create(['role' => 'planning_officer', 'department_id' => 'JPBD']);
        $this->meeting = $this->meeting('Bil. 21/2026');
    }

    private function meeting(string $number): Meeting
    {
        return app(MeetingService::class)->create([
            'number' => $number, 'scheduled_at' => now()->addWeek(), 'venue' => 'Bilik OSC',
            'proposal_cutoff_at' => now()->addDays(2), 'paper_cutoff_at' => now()->addDays(4),
            'chair_id' => $this->chair->id, 'secretary_id' => $this->secretary->id,
        ], $this->secretary);
    }

    private function item(string $title, ?User $presenter = null, ?Meeting $meeting = null): AgendaItem
    {
        $agenda = app(AgendaService::class);
        $item = $agenda->proposeStandalone($meeting ?? $this->meeting, [
            'standalone_type' => 'Penamaan Jalan', 'title' => $title, 'purpose' => TablingPurpose::Permohonan,
            'presenter_id' => ($presenter ?? $this->presenter)->id, 'department_id' => 'JPBD',
        ], $this->secretary);

        return $agenda->accept($item, $item->row_version, $this->secretary);
    }

    private function publish(?Meeting $meeting = null): AgendaVersion
    {
        $meeting ??= $this->meeting;

        return app(AgendaService::class)->publish($meeting, $meeting->fresh()->row_version, $this->secretary);
    }

    private function url(string $name, array $parameters = []): string
    {
        return route('nadi.agendas.'.$name, $parameters + ['meeting' => $this->meeting->id], false);
    }

    public function test_published_paper_and_plan_serve_the_exact_bytes_and_geometry_from_each_version(): void
    {
        $item = $this->item('Item 07');
        $papers = app(AgendaPaperService::class);
        $layouts = app(LayoutImageService::class);
        $oldPdf = "%PDF-1.4\n%old\n%%EOF\n";
        $newPdf = "%PDF-1.4\n%new\n%%EOF\n";
        $paper = $papers->upload($item, UploadedFile::fake()->createWithContent('old.pdf', $oldPdf), $this->presenter);
        $oldPlan = $this->planBytes("\x80");
        $newPlan = $this->planBytes("\x40");
        $points = [
            ['pixel' => [0, 0], 'map' => [100.4000, 5.4020]],
            ['pixel' => [2, 0], 'map' => [100.4036, 5.4020]],
            ['pixel' => [0, 2], 'map' => [100.4000, 5.4002]],
        ];
        $layout = $layouts->place($item, UploadedFile::fake()->createWithContent('old.png', $oldPlan), $points, null, $this->presenter);
        $v1 = $this->publish();

        $papers->upload($item, UploadedFile::fake()->createWithContent('new.pdf', $newPdf), $this->presenter);
        $points[1]['map'] = [100.4045, 5.4020];
        $layouts->place($item, UploadedFile::fake()->createWithContent('new.png', $newPlan), $points, 1, $this->presenter);
        $this->publish();

        $this->actingAs($this->secretary)->getJson($this->url('index'))->assertOk()
            ->assertJsonPath('versions.0.version', 2)->assertJsonPath('versions.1.readable', true)
            ->assertJsonPath('versions.1.publication_id', $v1->id);
        $first = $this->actingAs($this->chair)->getJson($this->url('show', ['version' => 1]))->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')->assertJsonPath('publication_id', $v1->id)
            ->assertJsonPath('items.0.paper.sha256', $paper->sha256)
            ->assertJsonPath('items.0.plan.revision', 1)->json('items.0');
        $second = $this->getJson($this->url('show', ['version' => 2]))->assertOk()
            ->assertJsonPath('items.0.plan.revision', 2)->json('items.0');
        $this->assertNotSame($first['plan']['corners'], $second['plan']['corners']);
        $this->assertSame($oldPdf, $this->get($first['paper']['url'])->assertOk()->assertHeader('Content-Type', 'application/pdf')->streamedContent());
        $this->assertSame($newPdf, $this->get($second['paper']['url'])->assertOk()->streamedContent());
        $this->assertSame($oldPlan, $this->get($first['plan']['url'])->assertOk()->assertHeader('Content-Type', 'image/png')->streamedContent());
        $this->assertSame($newPlan, $this->get($second['plan']['url'])->assertOk()->streamedContent());
        $this->getJson($first['map_url'])->assertOk()->assertJsonPath('source', 'layout')
            ->assertJsonPath('geometry.coordinates.0.1', $first['plan']['corners'][1]);
        $this->assertDatabaseHas('audit_logs', ['event' => 'osc_published_layout_viewed', 'actor_id' => $this->chair->id, 'after_values->agenda_version_id' => $v1->id]);

        Storage::disk('local')->put($layout->path, 'tampered');
        Storage::disk('local')->delete($paper->path);
        $this->get($first['plan']['url'])->assertConflict();
        $this->get($first['paper']['url'])->assertConflict();
        $this->get($second['paper']['url'])->assertOk();
    }

    public function test_access_is_checked_for_the_selected_meeting_version_and_item_on_each_request(): void
    {
        $own = $this->item('Own item');
        $private = $this->item('Other item', $this->secretary);
        $otherMeeting = $this->meeting('Bil. 22/2026');
        $other = $this->item('Other meeting', $this->secretary, $otherMeeting);
        $this->publish();
        $this->publish($otherMeeting);
        $show = $this->url('show', ['version' => 1]);

        $this->get($show)->assertUnauthorized();
        $this->actingAs($this->presenter)->getJson($show)->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('items.0.id', $own->id);
        foreach (['paper', 'plan', 'map'] as $endpoint) {
            $this->get($this->url($endpoint, ['version' => 1, 'item' => $private->id]))->assertNotFound();
        }
        $tile = ['version' => 1, 'item' => $private->id, 'layer' => 'lots', 'z' => 16, 'x' => 100, 'y' => 100];
        $this->get($this->url('tile', $tile))->assertNotFound();
        $this->getJson($this->url('show', ['meeting' => $otherMeeting->id, 'version' => 1]))->assertForbidden();

        $this->actingAs($this->chair)->getJson($show)->assertOk()->assertJsonCount(2, 'items');
        $this->getJson($this->url('map', ['version' => 1, 'item' => $other->id]))->assertNotFound();
        $this->meeting->members()->where('user_id', $this->chair->id)->delete();
        $this->getJson($show)->assertForbidden();
        $this->getJson($this->url('map', ['version' => 1, 'item' => $own->id]))->assertForbidden();

        app(AgendaService::class)->returnToDepartment($own, $own->row_version, 'Tarik balik', $this->secretary);
        $this->publish();
        $this->actingAs($this->secretary)->getJson($show)->assertOk()->assertJsonCount(2, 'items');
        $this->getJson($this->url('map', ['version' => 2, 'item' => $own->id]))->assertNotFound();
    }

    public function test_legacy_publications_and_missing_pins_have_distinct_responses(): void
    {
        $item = $this->item('Item 07');
        $version = $this->publish();
        $version->update(['evidence_manifest' => null]);
        $this->publish();

        $this->actingAs($this->secretary)->getJson($this->url('index'))->assertOk()->assertJsonPath('versions.1.readable', false);
        $this->getJson($this->url('show', ['version' => 1]))->assertConflict();
        $this->getJson($this->url('show', ['version' => 3]))->assertNotFound();
        $this->getJson($this->url('show', ['version' => 2]))->assertOk()->assertJsonPath('items.0.paper', null)->assertJsonPath('items.0.plan', null);
        $this->get($this->url('paper', ['version' => 2, 'item' => $item->id]))->assertNotFound();
        $this->get($this->url('plan', ['version' => 2, 'item' => $item->id]))->assertNotFound();
        $this->getJson($this->url('map', ['version' => 2, 'item' => $item->id]))->assertOk()->assertJsonPath('geometry', null);
    }

    public function test_tiles_use_the_pinned_snapshot_and_attribute_list(): void
    {
        $item = $this->item('Item 07');
        $layer = GisLayer::query()->findOrFail('zoning');
        config(['gis.layers.zoning.properties' => ['gunatanah1']]);
        $old = $this->activateZoning($layer, 'Old zone');
        $this->publish();
        config(['gis.layers.zoning.properties' => ['gunatanah3']]);
        $new = $this->activateZoning($layer, 'New zone');
        $this->publish();

        $v1 = ['version' => 1, 'item' => $item->id];
        $v2 = ['version' => 2, 'item' => $item->id];
        $map = $this->actingAs($this->chair)->getJson($this->url('map', $v1))->assertOk()
            ->assertJsonPath('layers.0.snapshot_id', $old)->json('layers.0.tile_url_template');
        $this->getJson($this->url('map', $v2))->assertOk()->assertJsonPath('layers.0.snapshot_id', $new);

        $z = 16;
        $x = (int) floor((100.4002 + 180) / 360 * 2 ** $z);
        $y = (int) floor((1 - asinh(tan(deg2rad(5.4002))) / pi()) / 2 * 2 ** $z);
        $oldTile = $this->get(strtr($map, ['{z}' => $z, '{x}' => $x, '{y}' => $y]))->assertOk()
            ->assertHeader('Content-Type', 'application/vnd.mapbox-vector-tile')->getContent();
        $newUrl = $this->url('tile', $v2 + ['layer' => 'zoning', 'z' => $z, 'x' => $x, 'y' => $y]);
        $newTile = $this->get($newUrl)->assertOk()->getContent();
        $this->assertStringContainsString('Old zone', $oldTile);
        $this->assertStringNotContainsString('gunatanah3', $oldTile);
        $this->assertStringContainsString('gunatanah3', $newTile);
        $this->assertStringNotContainsString('Old zone', $newTile);

        DB::table('core.gis_features')->where('snapshot_id', $old)->delete();
        $this->get(strtr($map, ['{z}' => $z, '{x}' => $x, '{y}' => $y]))->assertConflict();
        $this->get($newUrl)->assertOk();
    }

    private function activateZoning(GisLayer $layer, string $label): int
    {
        if ($layer->active_snapshot_id !== null) {
            $layer->activeSnapshot()->update(['status' => 'superseded']);
        }
        $id = $layer->snapshots()->create(['status' => 'ready', 'feature_count' => 1])->id;
        $wkt = 'POLYGON((100.4 5.4,100.4005 5.4,100.4005 5.4005,100.4 5.4005,100.4 5.4))';
        DB::insert(
            'INSERT INTO core.gis_features (snapshot_id, attributes, geom, geom_web)
             VALUES (?, ?::jsonb, ST_GeomFromText(?, 4326), ST_Transform(ST_GeomFromText(?, 4326), 3857))',
            [$id, json_encode(['gunatanah1' => $label, 'gunatanah3' => 'Detail '.$label], JSON_THROW_ON_ERROR), $wkt, $wkt],
        );
        $layer->update(['active_snapshot_id' => $id]);

        return $id;
    }

    private function planBytes(string $colour): string
    {
        $chunk = fn (string $name, string $data): string => pack('N', strlen($data)).$name.$data.pack('N', crc32($name.$data));

        return "\x89PNG\r\n\x1a\n".$chunk('IHDR', pack('NNCCCCC', 2, 2, 8, 2, 0, 0, 0))
            .$chunk('IDAT', gzcompress(str_repeat("\0".str_repeat($colour, 6), 2))).$chunk('IEND', '');
    }
}
