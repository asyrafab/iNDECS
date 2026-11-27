<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Checklist\ChecklistSheet;
use App\Services\Intake\IntakeAnswers;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Guided start (ADR-414): the required-document checklist as a print page and as JSON for AMIRA's panel. */
final class PortalChecklistController extends Controller
{
    public function __construct(private readonly ChecklistSheet $sheets) {}

    public function show(Request $request, string $type): View
    {
        [$sheet, $answers] = $this->sheet($request, $type);

        return view('public.checklist', ['sheet' => $sheet, 'tailored' => $answers !== null]);
    }

    public function json(Request $request, string $type): JsonResponse
    {
        [$sheet, $answers] = $this->sheet($request, $type);
        $query = $answers === null ? [] : ['a' => 1] + IntakeAnswers::toQuery($answers);

        return response()->json($sheet + ['print_url' => route('portal.checklist', [$type, ...$query])]);
    }

    /** @return array{0: array, 1: ?array} */
    private function sheet(Request $request, string $type): array
    {
        $answers = $request->boolean('a') ? IntakeAnswers::clean($request->query()) : null;

        return [$this->sheets->for($type, $answers), $answers];
    }
}
