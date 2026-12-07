<?php

declare(strict_types=1);

namespace App\Http\Controllers\Osc;

use App\Enums\Osc\NadiOutcome;
use App\Http\Controllers\Controller;
use App\Models\Osc\Meeting;
use App\Services\Osc\HallDecision;
use App\Services\Osc\NadiDecisionWriteBack;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class NadiDecisionController extends Controller
{
    public function show(Request $request, Meeting $meeting, HallDecision $decision): JsonResponse
    {
        return response()->json($decision->panel($meeting, $request->user()), 200, ['Cache-Control' => 'private, no-store']);
    }

    public function change(Request $request, Meeting $meeting, string $action, HallDecision $decision, NadiDecisionWriteBack $writeBack): JsonResponse
    {
        abort_unless($decision->mayOpenPanel($meeting, $request->user()), 403);
        $rules = [
            'item' => ['required', 'ulid'],
            'presentation_revision' => ['required', 'integer', 'between:1,2147483647'],
            'proposal_revision' => ['required', 'integer', 'between:0,2147483647'],
        ];
        if ($action === 'proposal') {
            $rules += [
                'outcome' => ['required', Rule::enum(NadiOutcome::class)],
                'text' => ['nullable', 'string', 'max:10000'],
                'conditions' => ['nullable', 'string', 'max:10000', 'required_if:outcome,approved_with_conditions', 'prohibited_unless:outcome,approved_with_conditions'],
            ];
        } elseif ($action === 'confirm') {
            $rules += ['peraku_id' => ['required', 'integer', 'min:1'], 'outcome' => ['required', Rule::enum(NadiOutcome::class)]];
        }

        $result = $decision->change($meeting, $request->user(), $action, $request->validate($rules));
        if (isset($result['decision_id'])) {
            $writeBack->deliver($result['decision_id']);
        }

        return response()->json($result, 200, ['Cache-Control' => 'private, no-store']);
    }
}
