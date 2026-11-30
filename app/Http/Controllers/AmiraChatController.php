<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\ApplicantDraft;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\Amira\ChatPanel;
use App\Services\Amira\ConversationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** The PSP's conversation with AMIRA in the Kaunter Maya panel (ADR-369). Owner-only; foreign drafts are 404. */
final class AmiraChatController extends Controller
{
    public function __construct(private readonly ConversationService $conversations, private readonly ChatPanel $panel) {}

    public function thread(Request $request, ?string $draft = null): Response
    {
        $chat = $this->panel->forPage($request->user(), $this->draft($request, $draft), $request->boolean('form')) ?? abort(404);

        return response()->view('partials.amira-thread', ['chat' => $chat]);
    }

    public function ask(Request $request, ?string $draft = null): Response|JsonResponse
    {
        $owned = $this->draft($request, $draft);
        abort_unless(config('amira.enabled'), 404);
        // The portal renders HTML errors by default; the chat box is a background request, so answer in JSON.
        try {
            $question = $request->input('question');
            if ($question !== null && ! is_string($question)) {
                throw ValidationException::withMessages(['question' => 'Soalan mesti berupa teks.']);
            }
            $this->conversations->ask($request->user(), $owned, (string) $question, $this->intakeStep($request->input('intake_step')));
        } catch (ConflictHttpException $exception) {
            return response()->json(['message' => $exception->getMessage()], 409);
        } catch (HttpException $exception) {
            // e.g. an unverified account: the PSP must see why, not a generic error.
            return response()->json(['message' => $exception->getMessage()], $exception->getStatusCode());
        } catch (ValidationException $exception) {
            return response()->json(['message' => collect($exception->errors())->flatten()->first(), 'errors' => $exception->errors()], 422);
        }

        return response()->view('partials.amira-thread', ['chat' => $this->panel->forPage($request->user(), $owned, $request->boolean('form'))], 201);
    }

    /** One-time agreement (ADR-369): recorded once with an audit entry; agreeing again keeps the first date. */
    public function consent(Request $request): RedirectResponse
    {
        $user = $request->user();
        if ($user->amira_consented_at === null) {
            $user->forceFill(['amira_consented_at' => now()])->save();
            AuditLog::query()->create(['auditable_type' => User::class, 'auditable_id' => (string) $user->id, 'event' => 'amira_consent_given',
                'actor_id' => $user->id, 'before_values' => null, 'after_values' => ['agreement' => 'amira-2026-11-06'], 'ip_address' => $request->ip()]);
        }

        return redirect()->back()->with('status', 'Terima kasih. AMIRA kini boleh membantu menggunakan maklumat akaun anda.');
    }

    /** Guided start (ADR-414): the question a typed answer is meant for; anything not from AMIRA's script is dropped. */
    private function intakeStep(mixed $step): ?array
    {
        $keys = array_column((array) config('kaunter.intake.steps', []), 'key');
        if (! is_array($step) || ! is_string($step['key'] ?? null) || ! in_array($step['key'], $keys, true)
            || ! is_string($step['question'] ?? null) || ! is_array($step['options'] ?? null)) {
            return null;
        }
        $options = [];
        foreach (array_slice(array_values($step['options']), 0, 60) as $option) {
            if (is_array($option) && is_scalar($option['value'] ?? null) && is_scalar($option['label'] ?? null)) {
                $options[] = ['value' => mb_substr((string) $option['value'], 0, 40), 'label' => mb_substr((string) $option['label'], 0, 255)];
            }
        }

        return ['key' => $step['key'], 'question' => mb_substr($step['question'], 0, 255), 'options' => $options];
    }

    private function draft(Request $request, ?string $draft): ?ApplicantDraft
    {
        return $draft === null ? null : ApplicantDraft::query()->accessibleBy($request->user())->findOrFail($draft);
    }
}
