<?php

declare(strict_types=1);

namespace App\Http\Controllers\Osc;

use App\Http\Controllers\Controller;
use App\Models\Osc\Meeting;
use App\Services\Gis\VectorTileService;
use App\Services\Osc\AgendaPaperService;
use App\Services\Osc\LayoutImageService;
use App\Services\Osc\NadiPdfPages;
use App\Services\Osc\PublishedAgenda;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class NadiAgendaController extends Controller
{
    private const HEADERS = ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'];

    public function __construct(private readonly PublishedAgenda $agendas) {}

    public function index(Request $request, Meeting $meeting): JsonResponse
    {
        return response()->json([
            'meeting_id' => $meeting->id,
            'versions' => $this->agendas->versions($meeting, $request->user()),
        ], 200, self::HEADERS);
    }

    public function show(Request $request, Meeting $meeting, int $version): JsonResponse
    {
        [$agenda, $visible] = $this->agendas->open($meeting, $version, $request->user());
        $items = [];
        foreach ($agenda->items as $entry) {
            if (! in_array($entry['id'], $visible, true)) {
                continue;
            }

            $evidence = $agenda->evidence_manifest['items'][$entry['id']] ?? null;
            abort_unless(is_array($evidence), 409, 'Bahan agenda yang diterbitkan tidak lengkap.');
            $route = ['meeting' => $meeting->id, 'version' => $version, 'item' => $entry['id']];
            $items[] = $entry + [
                'paper' => $evidence['paper'] === null ? null : $evidence['paper'] + ['url' => route('nadi.agendas.paper', $route, false)],
                'plan' => $evidence['plan'] === null ? null : $evidence['plan'] + ['url' => route('nadi.agendas.plan', $route, false)],
                'map_url' => route('nadi.agendas.map', $route, false),
            ];
        }

        return response()->json([
            'schema_version' => $agenda->evidence_manifest['schema_version'],
            'meeting_id' => $meeting->id,
            'publication_id' => $agenda->id,
            'version' => $agenda->version,
            'published_at' => $agenda->published_at->toISOString(),
            'items' => $items,
        ], 200, self::HEADERS);
    }

    public function paper(Request $request, Meeting $meeting, int $version, string $item, AgendaPaperService $papers): StreamedResponse
    {
        [$agenda, $record, $evidence] = $this->agendas->item($meeting, $version, $item, $request->user());
        abort_if($evidence['paper'] === null, 404);

        return $papers->published($agenda, $record, $evidence['paper'], $request->user());
    }

    public function plan(Request $request, Meeting $meeting, int $version, string $item, LayoutImageService $plans): StreamedResponse
    {
        [$agenda, $record, $evidence] = $this->agendas->item($meeting, $version, $item, $request->user());
        abort_if($evidence['plan'] === null, 404);

        return $plans->published($agenda, $record, $evidence['plan'], $request->user());
    }

    public function page(Request $request, Meeting $meeting, int $version, string $item, int $page, AgendaPaperService $papers, NadiPdfPages $pdf): Response
    {
        $actor = $request->user();
        [$agenda, $record, $evidence] = $this->agendas->item($meeting, $version, $item, $actor);
        abort_if($evidence['paper'] === null, 404);
        $paper = $papers->publishedRecord($record, $evidence['paper']);
        [$image, $count] = $pdf->render($paper, $page, $actor);
        $papers->auditPublishedPage($agenda, $record, $paper, $page, $actor);

        return response($image, 200, self::HEADERS + ['Content-Type' => 'image/png', 'X-PDF-Pages' => (string) $count]);
    }

    public function map(Request $request, Meeting $meeting, int $version, string $item): JsonResponse
    {
        [$agenda, , $evidence] = $this->agendas->item($meeting, $version, $item, $request->user());
        $layers = [];
        foreach (collect($agenda->evidence_manifest['layers'])->sortBy('sort_order') as $layer) {
            $template = route('nadi.agendas.tile', [
                'meeting' => $meeting->id, 'version' => $version, 'item' => $item, 'layer' => $layer['id'],
                'z' => 0, 'x' => 0, 'y' => 0,
            ], false);
            $layers[] = $layer + ['tile_url_template' => str_replace('/0/0/0.pbf', '/{z}/{x}/{y}.pbf', $template)];
        }

        return response()->json($evidence['map'] + ['layers' => $layers], 200, self::HEADERS);
    }

    public function tile(Request $request, Meeting $meeting, int $version, string $item, string $layer, int $z, int $x, int $y, VectorTileService $tiles): Response
    {
        [$agenda] = $this->agendas->item($meeting, $version, $item, $request->user());
        $pin = collect($agenda->evidence_manifest['layers'])->firstWhere('id', $layer);
        abort_unless($pin !== null && VectorTileService::supportsCoordinates($layer, $z, $x, $y), 404);

        $snapshot = $pin['snapshot_id'];
        $available = DB::table('core.osc_agenda_gis_snapshots as pins')
            ->join('core.gis_layer_snapshots as snapshots', 'snapshots.id', '=', 'pins.snapshot_id')
            ->where('pins.agenda_version_id', $agenda->id)->where('pins.snapshot_id', $snapshot)
            ->where('snapshots.layer_id', $layer)->whereIn('snapshots.status', ['ready', 'superseded'])
            ->whereExists(fn ($query) => $query->selectRaw('1')->from('core.gis_features as f')->whereColumn('f.snapshot_id', 'snapshots.id'))
            ->exists();
        abort_unless($available, 409, 'Versi lapisan GIS agenda tidak tersedia.');

        return response($tiles->snapshotTile($layer, $snapshot, $pin['properties'], $z, $x, $y), 200,
            self::HEADERS + ['Content-Type' => 'application/vnd.mapbox-vector-tile']);
    }
}
