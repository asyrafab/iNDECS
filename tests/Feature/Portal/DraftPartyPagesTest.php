<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Models\DraftParty;
use App\Services\Portal\DraftPartyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** PRC-001 Part 2 Task 3: the "Pihak terlibat" section, invitations on Fail saya, and role labels. */
final class DraftPartyPagesTest extends TestCase
{
    use BuildsTwoCompanyDraft, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLjupOfficerWorld();
        Notification::fake();
        $this->setUpTwoCompanies();
    }

    public function test_draft_page_shows_parties_section_with_invite_form_for_registering_side(): void
    {
        $page = $this->actingAs($this->pspHandler)->get(route('portal.drafts.edit', $this->draft))->assertOk();

        $page->assertSee('Pihak terlibat')->assertSee(route('portal.drafts.parties.invite', $this->draft), false);
    }

    public function test_invite_by_form_and_errors_shown(): void
    {
        $this->actingAs($this->pspHandler)->post(route('portal.drafts.parties.invite', $this->draft), ['ssm_number' => '202001012345'])
            ->assertRedirect()->assertSessionHasErrorsIn('parties', 'ssm_number');
        $this->actingAs($this->pspHandler)->post(route('portal.drafts.parties.invite', $this->draft), ['ssm_number' => '202001054321'])
            ->assertRedirect(route('portal.drafts.edit', $this->draft).'#pihak');

        $this->actingAs($this->pspHandler)->get(route('portal.drafts.edit', $this->draft))->assertSee('Pemaju')->assertSee('Dijemput')
            ->assertSee(route('portal.drafts.parties.withdraw', $this->draft), false);
    }

    public function test_assigned_side_sees_parties_without_invite_or_withdraw_controls(): void
    {
        $this->assignOtherParty();

        $page = $this->actingAs($this->devHandler)->get(route('portal.drafts.edit', $this->draft))->assertOk();

        $page->assertSee('Pihak terlibat')->assertSee('Perunding')
            ->assertDontSee(route('portal.drafts.parties.invite', $this->draft), false)
            ->assertDontSee(route('portal.drafts.parties.withdraw', $this->draft), false);
    }

    public function test_board_shows_pending_invitation_with_accept_and_decline_to_invited_admin(): void
    {
        $party = app(DraftPartyService::class)->invite($this->pspHandler, $this->draft, '202001054321');

        $board = $this->actingAs($this->devAdmin)->get(route('portal.home'))->assertOk();
        $board->assertSee('Jemputan')->assertSee('Lampu jalan Taman Uji')
            ->assertSee(route('portal.parties.accept', $party->id), false)->assertSee(route('portal.parties.decline', $party->id), false);
        $this->actingAs($this->devMember)->get(route('portal.home'))->assertDontSee(route('portal.parties.accept', $party->id), false);

        $this->actingAs($this->devAdmin)->post(route('portal.parties.accept', $party->id))
            ->assertRedirect(route('portal.drafts.edit', $this->draft));
        $this->actingAs($this->devAdmin)->get(route('portal.drafts.edit', $this->draft))->assertOk();
    }

    public function test_decline_by_form_returns_to_board(): void
    {
        $party = app(DraftPartyService::class)->invite($this->pspHandler, $this->draft, '202001054321');

        $this->actingAs($this->devAdmin)->post(route('portal.parties.decline', $party->id))->assertRedirect(route('portal.home'));

        $this->assertSame('declined', DraftParty::query()->findOrFail($party->id)->status);
    }

    public function test_board_labels_role_per_draft(): void
    {
        $this->assignOtherParty();

        $this->actingAs($this->pspHandler)->get(route('portal.home'))->assertSee('Didaftar oleh syarikat anda');
        $this->actingAs($this->devHandler)->get(route('portal.home'))->assertSee('Ditugaskan kepada syarikat anda');
    }
}
