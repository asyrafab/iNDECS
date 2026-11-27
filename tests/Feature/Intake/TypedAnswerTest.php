<?php

declare(strict_types=1);

namespace Tests\Feature\Intake;

use App\Jobs\AnswerAmiraMessage;
use App\Models\AmiraConversation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** Guided start: a typed answer during AMIRA's questions tells her which question it answers. */
final class TypedAnswerTest extends TestCase
{
    use BuildsIntake, RefreshDatabase;

    protected function amiraConsentByDefault(): bool
    {
        return true;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->seedIntakeCatalogues();
        config(['amira.enabled' => true, 'amira.url' => 'http://127.0.0.1:8770', 'amira.token' => str_repeat('t', 64)]);
    }

    private function step(string $key = 'work_type'): array
    {
        return ['key' => $key, 'question' => 'Apakah jenis kerja yang dicadangkan?',
            'options' => [['value' => 'baharu', 'label' => 'Bangunan baharu'], ['value' => 'tambahan', 'label' => 'Tambahan / pembesaran']]];
    }

    private function askAndAnswer(array $step): ?array
    {
        Queue::fake();
        $user = $this->applicant();
        $this->actingAs($user)->postJson(route('portal.amira.ask'), ['question' => 'nak tambah satu bilik', 'intake_step' => $step])->assertCreated();
        Http::fake(['127.0.0.1:8770/api/v1/conversation' => Http::response(['data' => ['reply' => 'Baik.', 'source_ids' => [], 'proposal' => ['work_type' => 'tambahan'],
            'mentions_outcome' => false, 'model' => 'qwen', 'ai_generated' => true, 'official_decision' => false]])]);
        $conversation = AmiraConversation::query()->where('user_id', $user->id)->sole();
        app()->call([new AnswerAmiraMessage($conversation->id), 'handle']);
        $sent = null;
        Http::assertSent(function (Request $request) use (&$sent): bool {
            $sent = array_key_exists('intake_step', $request['context']) ? $request['context']['intake_step'] : 'missing';

            return true;
        });

        return $sent;
    }

    public function test_ask_with_intake_step_sends_it_to_amira(): void
    {
        $sent = $this->askAndAnswer($this->step());
        $this->assertSame('work_type', $sent['key']);
        $this->assertSame('tambahan', $sent['options'][1]['value']);
    }

    public function test_unknown_step_key_is_dropped(): void
    {
        $this->assertNull($this->askAndAnswer($this->step('password')));
    }

    public function test_reply_card_carries_the_proposal_for_the_questions(): void
    {
        $user = $this->applicant();
        $conversation = AmiraConversation::for($user, null);
        $conversation->messages()->create(['role' => 'psp', 'body' => 'tambah bilik']);
        $conversation->messages()->create(['role' => 'amira', 'body' => 'Baik.', 'proposal' => ['work_type' => 'tambahan']]);
        $this->actingAs($user)->get(route('portal.amira.thread'))->assertOk()->assertSee('data-amira-proposal=', false);
    }
}
