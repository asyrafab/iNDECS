<?php

declare(strict_types=1);

namespace App\Http\Controllers\Osc;

use App\Http\Controllers\Controller;
use App\Models\Osc\Meeting;
use App\Services\Gis\MapConfig;
use App\Services\Osc\HallDecision;
use App\Services\Osc\HallPresentation;
use App\Services\Osc\NadiDecisionWriteBack;
use App\Services\Osc\NadiMinutes;
use App\Services\Osc\PublishedAgenda;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

final class NadiHallController extends Controller
{
    public function __construct(private readonly HallPresentation $hall, private readonly PublishedAgenda $agendas) {}

    public function show(Request $request, Meeting $meeting, HallDecision $decision, NadiMinutes $minutes, string $mode = 'peserta'): Response
    {
        $actor = $request->user();
        abort_unless($this->agendas->canReadMeeting($meeting, $actor), 403);
        abort_if($mode === 'kawalan' && ! $this->hall->canControl($meeting, $actor), 403);
        $canReviewDecision = $mode === 'peserta' && $decision->mayOpenPanel($meeting, $actor);

        return response()->view('osc.nadi-hall', [
            'meeting' => $meeting, 'mode' => $mode, 'canReviewDecision' => $canReviewDecision,
            'canDraftMinutes' => $mode !== 'dewan' && $minutes->canOpen($meeting, $actor),
            'config' => [
                'mode' => $mode,
                'stateUrl' => route('nadi.hall.state', $meeting, false),
                'agendasUrl' => route('nadi.agendas.index', $meeting, false),
                'regionBbox' => config('gis.region_bbox'),
                'imagery' => array_values(array_filter(MapConfig::imagery(), fn (array $source) => in_array($source['key'], ['street', 'imagery'], true))),
                'decisionUrl' => $canReviewDecision ? route('nadi.decision.show', $meeting, false) : null,
                'deliveriesUrl' => $mode === 'kawalan' ? route('nadi.decision.deliveries', $meeting, false) : null,
            ],
        ], headers: ['Cache-Control' => 'private, no-store']);
    }

    public function state(Request $request, Meeting $meeting): JsonResponse
    {
        return response()->json($this->hall->current($meeting, $request->user()), 200, ['Cache-Control' => 'private, no-store']);
    }

    public function deliveries(Request $request, Meeting $meeting, NadiDecisionWriteBack $writeBack): JsonResponse
    {
        abort_unless($this->hall->canControl($meeting, $request->user()), 403);

        return response()->json(['deliveries' => $writeBack->forAdoptedAgenda($meeting)], 200, ['Cache-Control' => 'private, no-store']);
    }

    public function update(Request $request, Meeting $meeting): JsonResponse
    {
        abort_unless($this->hall->canControl($meeting, $request->user()), 403);
        $data = $request->validate([
            'expected_revision' => ['required', 'integer', 'min:0', 'max:2147483646'],
            'version' => ['required', 'integer', 'between:1,999999999'],
            'item' => ['nullable', 'required_unless:view,waiting', 'prohibited_if:view,waiting', 'ulid'],
            'view' => ['required', Rule::in(['waiting', 'summary', 'paper', 'plan', 'map'])],
            'page' => ['required_if:view,paper', 'prohibited_unless:view,paper', 'nullable', 'integer', 'between:1,99999'],
            'camera' => ['required_if:view,map', 'prohibited_unless:view,map', 'nullable', 'array:lon,lat,zoom,basemap'],
            'camera.lon' => ['required_with:camera', 'numeric', 'between:-180,180'],
            'camera.lat' => ['required_with:camera', 'numeric', 'between:-85,85'],
            'camera.zoom' => ['required_with:camera', 'numeric', 'between:9,21'],
            'camera.basemap' => [Rule::in(['street', 'imagery', 'local'])],
        ]);
        $this->hall->update($meeting, $request->user(), $data);

        return $this->state($request, $meeting);
    }
}
