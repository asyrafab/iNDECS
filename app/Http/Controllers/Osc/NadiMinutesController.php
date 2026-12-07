<?php

declare(strict_types=1);

namespace App\Http\Controllers\Osc;

use App\Enums\Osc\MeetingStatus;
use App\Http\Controllers\Controller;
use App\Models\Osc\Meeting;
use App\Services\Osc\NadiMinutes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

final class NadiMinutesController extends Controller
{
    public function __construct(private readonly NadiMinutes $minutes) {}

    public function show(Request $request, Meeting $meeting): Response
    {
        abort_unless($this->minutes->canOpen($meeting, $request->user()), 403);
        $data = $request->validate(['item' => ['nullable', 'ulid']]);
        $agenda = $this->minutes->agenda($meeting);
        $item = $data['item'] ?? $agenda?->items[0]['id'] ?? null;
        abort_if($item !== null && $agenda === null, 404);
        $entry = $item === null ? null : $this->minutes->entry($agenda, $item);

        return response()->view('osc.nadi-minutes', [
            'meeting' => $meeting, 'agenda' => $agenda, 'entry' => $entry,
            'draft' => $item === null ? null : $this->minutes->draft($item),
            'decision' => $item === null ? null : $this->minutes->decision($meeting, $item),
            'locked' => $meeting->status === MeetingStatus::MinutesConfirmed,
        ], headers: ['Cache-Control' => 'private, no-store']);
    }

    public function update(Request $request, Meeting $meeting, string $item): RedirectResponse
    {
        abort_unless($this->minutes->canOpen($meeting, $request->user()), 403);
        $data = $request->validate([
            'draft_item_id' => ['sometimes', 'required', Rule::in([$item])],
            'agenda_version_id' => ['required', 'integer', 'min:1'],
            'expected_revision' => ['required', 'integer', 'between:0,2147483646'],
            'discussion' => ['nullable', 'string', 'max:16000', 'not_regex:/\x00/'],
            'actions' => ['sometimes', 'array', 'max:30'],
            'actions.*' => ['array:description,responsible_party,due_on'],
            'actions.*.description' => ['nullable', 'required_with:actions.*.responsible_party,actions.*.due_on', 'string', 'max:2000', 'not_regex:/\x00/'],
            'actions.*.responsible_party' => ['nullable', 'string', 'max:255', 'not_regex:/\x00/'],
            'actions.*.due_on' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $this->minutes->save($meeting, $request->user(), $item, $data);

        return redirect()->route('nadi.minutes.show', ['meeting' => $meeting, 'item' => $item])->with('status', 'Draf minit disimpan.');
    }

    public function decision(Request $request, Meeting $meeting, string $item): JsonResponse
    {
        abort_unless($this->minutes->canOpen($meeting, $request->user()), 403);
        $data = $request->validate(['agenda_version_id' => ['required', 'integer', 'min:1']]);
        $agenda = $this->minutes->agenda($meeting);
        abort_unless($agenda !== null && $agenda->id === (int) $data['agenda_version_id'], 409, 'Agenda telah berubah. Muat semula draf.');
        $this->minutes->entry($agenda, $item);

        return response()->json(['decision' => $this->minutes->decision($meeting, $item)], 200, ['Cache-Control' => 'private, no-store']);
    }
}
