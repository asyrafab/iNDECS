<?php

declare(strict_types=1);

namespace App\Http\Controllers\Perancang;

use App\Http\Controllers\Controller;
use App\Models\Application;
use App\Services\Perancang\BorangJ\FollowupService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Borang J condition follow-up on the PKM page. FollowupService validates; this controller authorises. */
final class BorangJController extends Controller
{
    public function __construct(private readonly FollowupService $followups) {}

    public function start(Request $request, Application $application): RedirectResponse
    {
        $this->authorizeFor($request, $application);
        $this->followups->startManual($request->user(), $application,
            $request->only(['source_meeting_on', 'source_meeting_number', 'agenda_number', 'decision_text']));

        return $this->back('Tindakan susulan Borang J dimulakan.');
    }

    /** Rows with blank text are dropped (removes an item); parties arrive as "type|code" checkbox values. */
    public function items(Request $request, Application $application): RedirectResponse
    {
        $this->authorizeFor($request, $application);
        $items = collect((array) $request->input('items', []))
            ->filter(fn ($item) => is_array($item) && trim((string) ($item['text'] ?? '')) !== '')
            ->map(fn (array $item) => [
                'label' => $item['label'] ?? null,
                'text' => (string) $item['text'],
                'parties' => collect((array) ($item['parties'] ?? []))->filter(fn ($value) => is_string($value) && str_contains($value, '|'))
                    ->map(function (string $value): array {
                        [$type, $code] = explode('|', $value, 2);

                        return ['party_type' => $type, 'party_code' => $code];
                    })->values()->all(),
            ])->values()->all();
        $this->followups->replaceItems($request->user(), $application, $items);

        return $this->back('Syarat Borang J dikemas kini.');
    }

    public function mark(Request $request, Application $application, int $item): RedirectResponse
    {
        $this->authorizeFor($request, $application);
        $this->followups->markItem($request->user(), $application, $item, (string) $request->input('status'));

        return $this->back('Status syarat dikemas kini.');
    }

    public function assess(Request $request, Application $application): RedirectResponse
    {
        $this->authorizeFor($request, $application);
        $this->followups->updateAssessment($request->user(), $application, $request->only(['perancang_note', 'recommendation', 'issue_type']));

        return $this->back('Penilaian Perancang disimpan.');
    }

    public function decide(Request $request, Application $application): RedirectResponse
    {
        $this->authorizeFor($request, $application);
        $this->followups->recordDecision($request->user(), $application,
            $request->only(['decision', 'decided_on', 'meeting_number', 'new_deadline_on', 'note']));

        return $this->back('Keputusan jawatankuasa direkodkan.');
    }

    public function withdraw(Request $request, Application $application): RedirectResponse
    {
        $this->authorizeFor($request, $application);
        $this->followups->recordDeveloperWithdrawal($request->user(), $application, $request->only(['letter_on', 'letter_reference']));

        return $this->back('Tarik balik oleh pemaju direkodkan.');
    }

    private function back(string $message): RedirectResponse
    {
        return back()->with('success', $message)->withFragment('borang-j');
    }

    /** PKM only; the officer must reach the application and hold the follow-up permission (perancang.km.amendment). */
    private function authorizeFor(Request $request, Application $application): void
    {
        abort_unless($application->application_type_id === 'PKM', 404);
        abort_unless($request->user()->canAccessApplication($application) && $request->user()->canPerformPkm('perancang.km.amendment'), 403);
    }
}
