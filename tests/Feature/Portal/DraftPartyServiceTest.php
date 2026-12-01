<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Models\AuditLog;
use App\Models\DraftHandler;
use App\Models\NotificationOutbox;
use App\Notifications\Portal\DraftPartyDecided;
use App\Notifications\Portal\DraftPartyInvited;
use App\Notifications\Portal\DraftPartyWithdrawn;
use App\Services\Portal\DraftAccess;
use App\Services\Portal\DraftPartyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/** PRC-001 Part 2 Task 3: the registering company assigns the other party; its admin accepts or declines. */
final class DraftPartyServiceTest extends TestCase
{
    use BuildsTwoCompanyDraft, RefreshDatabase;

    private DraftPartyService $parties;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLjupOfficerWorld();
        Notification::fake();
        $this->setUpTwoCompanies();
        $this->parties = app(DraftPartyService::class);
    }

    private function assertValidation(callable $call, string $message): void
    {
        try {
            $call();
            $this->fail('Expected a validation error.');
        } catch (ValidationException $e) {
            $this->assertSame('parties', $e->errorBag);
            $this->assertSame($message, $e->errors()['ssm_number'][0] ?? null);
        }
    }

    private function assertHttp(callable $call, int $status): void
    {
        try {
            $call();
            $this->fail("Expected HTTP {$status}.");
        } catch (HttpException $e) {
            $this->assertSame($status, $e->getStatusCode());
        }
    }

    private function pay(): void
    {
        $this->ljupUpload($this->draft, 'pelan_lampu');
        $this->ljupUpload($this->draft, 'laporan_fotometrik');
        $this->paidLjup($this->draft, handOver: false);
    }

    private function outbox(string $class): array
    {
        return NotificationOutbox::query()->where('notification', $class)->orderBy('user_id')->pluck('user_id')->all();
    }

    public function test_invite_then_accept_makes_the_party_active(): void
    {
        $party = $this->parties->invite($this->pspHandler, $this->draft, '2020-0105 4321');
        $this->assertSame('invited', $party->status);
        $this->assertNull(app(DraftAccess::class)->assignedCompanyId($this->draft));

        $this->parties->accept($this->devAdmin, $party->id);

        $this->assertSame($this->dev->id, app(DraftAccess::class)->assignedCompanyId($this->draft));
        $this->assertSame(['draft_party_invited', 'draft_party_accepted'],
            AuditLog::query()->whereIn('event', ['draft_party_invited', 'draft_party_accepted'])->orderBy('id')->pluck('event')->all());
    }

    public function test_invite_requires_the_opposite_type(): void
    {
        $other = $this->applicant('admin@psp2.test');
        app(\App\Services\Portal\CompanyService::class)->register($other, 'psp', 'Perunding Dua', '202001099999');

        $this->assertValidation(fn () => $this->parties->invite($this->pspHandler, $this->draft, '202001099999'), 'Syarikat yang ditugaskan mestilah Pemaju.');
        $this->assertValidation(fn () => $this->parties->invite($this->pspHandler, $this->draft, '202001012345'), 'Pilih syarikat lain.');
        $this->assertValidation(fn () => $this->parties->invite($this->pspHandler, $this->draft, '209999999999'), 'Tiada syarikat aktif dengan nombor SSM ini.');
    }

    public function test_only_one_live_assignment(): void
    {
        $party = $this->parties->invite($this->pspHandler, $this->draft, '202001054321');
        $this->assertValidation(fn () => $this->parties->invite($this->pspAdmin, $this->draft, '202001054321'), 'Draf ini sudah mempunyai pihak yang ditugaskan.');

        $this->parties->decline($this->devAdmin, $party->id);
        $again = $this->parties->invite($this->pspAdmin, $this->draft, '202001054321');

        $this->assertSame('invited', $again->status);
    }

    public function test_invite_and_accept_refused_after_payment(): void
    {
        $party = $this->parties->invite($this->pspHandler, $this->draft, '202001054321');
        $this->pay();

        $this->assertHttp(fn () => $this->parties->accept($this->devAdmin, $party->id), 409);
        $this->assertSame('invited', $party->fresh()->status);
        $this->parties->decline($this->devAdmin, $party->id);
        $this->assertHttp(fn () => $this->parties->invite($this->pspHandler, $this->draft->fresh(), '202001054321'), 409);
    }

    public function test_only_invited_company_admin_can_accept(): void
    {
        $party = $this->parties->invite($this->pspHandler, $this->draft, '202001054321');

        $this->assertHttp(fn () => $this->parties->accept($this->devMember, $party->id), 404);
        $this->assertHttp(fn () => $this->parties->accept($this->pspAdmin, $party->id), 404);
        $this->parties->accept($this->devAdmin, $party->id);
        $this->assertHttp(fn () => $this->parties->decline($this->devAdmin, $party->id), 409);
    }

    public function test_assigned_side_cannot_invite_or_withdraw(): void
    {
        $this->assignOtherParty();

        $this->assertHttp(fn () => $this->parties->withdraw($this->devAdmin, $this->draft), 403);
        $this->assertHttp(fn () => $this->parties->invite($this->devAdmin, $this->draft, '202001012345'), 403);
    }

    public function test_withdraw_drops_assigned_handlers_and_access(): void
    {
        $party = $this->parties->invite($this->pspHandler, $this->draft, '202001054321');
        $this->parties->accept($this->devAdmin, $party->id);
        app(DraftAccess::class)->assignHandler($this->devAdmin, $this->draft, $this->devHandler->id);

        $this->parties->withdraw($this->pspHandler, $this->draft);

        $this->assertSame('withdrawn', $party->fresh()->status);
        $this->assertFalse(DraftHandler::query()->where('draft_id', $this->draft->id)->where('company_id', $this->dev->id)->exists());
        $this->assertTrue(DraftHandler::query()->where('draft_id', $this->draft->id)->where('user_id', $this->pspHandler->id)->exists());
        $this->actingAs($this->devHandler)->get(route('portal.drafts.edit', $this->draft))->assertNotFound();
        $this->assertTrue(AuditLog::query()->where('event', 'draft_party_withdrawn')->exists());
    }

    public function test_pending_invitation_can_be_withdrawn(): void
    {
        $party = $this->parties->invite($this->pspHandler, $this->draft, '202001054321');

        $this->parties->withdraw($this->pspAdmin, $this->draft);

        $this->assertSame('withdrawn', $party->fresh()->status);
        $this->assertHttp(fn () => $this->parties->accept($this->devAdmin, $party->id), 409);
    }

    public function test_personal_draft_cannot_invite(): void
    {
        $solo = $this->applicant('solo@example.test');
        $draft = $this->ljupDraft($solo);

        $this->assertHttp(fn () => $this->parties->invite($solo, $draft, '202001054321'), 403);
    }

    public function test_pending_for_lists_invitations_to_admins_only(): void
    {
        $this->parties->invite($this->pspHandler, $this->draft, '202001054321');

        $pending = $this->parties->pendingFor($this->devAdmin);
        $this->assertCount(1, $pending);
        $this->assertSame('Lampu jalan Taman Uji', $pending->first()->draft->title);
        $this->assertSame('Perunding', $pending->first()->draft->company->name);
        $this->assertCount(0, $this->parties->pendingFor($this->devMember));
        $this->assertCount(0, $this->parties->pendingFor($this->pspAdmin));
    }

    public function test_notifications_go_to_the_right_people(): void
    {
        $party = $this->parties->invite($this->pspHandler, $this->draft, '202001054321');
        $this->assertSame([$this->devAdmin->id], $this->outbox(DraftPartyInvited::class));

        $this->parties->accept($this->devAdmin, $party->id);
        $this->assertSame([$this->pspAdmin->id, $this->pspHandler->id], $this->outbox(DraftPartyDecided::class));

        $this->parties->withdraw($this->pspHandler, $this->draft);
        $this->assertSame([$this->devAdmin->id], $this->outbox(DraftPartyWithdrawn::class));
    }

    public function test_invitation_mail_shows_names_unescaped(): void
    {
        $this->psp->forceFill(['name' => 'Perunding & Rakan'])->save();
        $party = $this->parties->invite($this->pspHandler, $this->draft, '202001054321');

        $mail = (new DraftPartyInvited($party->id))->toMail($this->devAdmin);

        $this->assertStringContainsString('Perunding & Rakan', implode(' ', $mail->introLines));
        $this->assertStringNotContainsString('&amp;', implode(' ', $mail->introLines));
    }
}
