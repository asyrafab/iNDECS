<?php

declare(strict_types=1);

namespace App\Services\Portal;

use App\Models\ApplicantDraft;
use App\Models\AuditLog;
use App\Models\CheckPayment;
use App\Models\Company;
use App\Models\DraftParty;
use App\Models\PaidCheckJourney;
use App\Models\User;
use App\Notifications\Portal\DraftPartyDecided;
use App\Notifications\Portal\DraftPartyInvited;
use App\Notifications\Portal\DraftPartyWithdrawn;
use App\Services\NotificationOutboxService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * PRC-001 Part 2: the registering company assigns the other party (PSP <-> Pemaju) to a draft. The invited
 * company's admin accepts or declines; the registering side may withdraw. Every change happens before payment.
 */
final class DraftPartyService
{
    public const ONE_LIVE = 'Draf ini sudah mempunyai pihak yang ditugaskan.';

    public function __construct(private readonly NotificationOutboxService $outbox, private readonly DraftAccess $access) {}

    public function invite(User $actor, ApplicantDraft $draft, string $ssm): DraftParty
    {
        $this->access->authorize($actor, $draft, 'manage_parties');
        $ssm = Company::normaliseSsm($ssm);
        $party = DB::transaction(function () use ($actor, $draft, $ssm): DraftParty {
            $locked = ApplicantDraft::query()->lockForUpdate()->findOrFail($draft->id);
            abort_if(self::paymentStarted($locked), 409, 'Pihak lain hanya boleh ditugaskan sebelum bayaran.');
            if ($locked->company_role === null) {
                $this->fail(ApplicantDraft::NEED_ROLE);
            }
            $company = Company::query()->where('ssm_number', $ssm)->where('status', 'active')->first();
            if ($company === null) {
                $this->fail('Tiada syarikat aktif dengan nombor SSM ini.');
            }
            if ($company->id === $locked->company_id) {
                $this->fail('Pilih syarikat lain.');
            }
            if (DraftParty::query()->where('draft_id', $locked->id)->whereIn('status', DraftParty::LIVE)->exists()) {
                $this->fail(self::ONE_LIVE);
            }
            $party = new DraftParty;
            try {
                DB::transaction(fn () => $party->forceFill(['draft_id' => $locked->id, 'company_id' => $company->id,
                    'status' => 'invited', 'invited_by' => $actor->id])->save());
            } catch (UniqueConstraintViolationException) {
                $this->fail(self::ONE_LIVE);
            }
            $this->audit($locked, $actor, 'draft_party_invited', ['party_id' => $party->id, 'company_id' => $company->id]);
            foreach ($company->activeAdmins()->pluck('user_id') as $adminId) {
                $this->outbox->queue((int) $adminId, DraftPartyInvited::class, ['partyId' => $party->id]);
            }

            return $party;
        });
        $this->send();

        return $party;
    }

    /** The registering side says whether its company represents the PSP or the Pemaju, before payment and any other party. */
    public function setRole(User $actor, ApplicantDraft $draft, string $role): void
    {
        $this->access->authorize($actor, $draft, 'manage_parties');
        if (! array_key_exists($role, ApplicantDraft::COMPANY_ROLES)) {
            throw ValidationException::withMessages(['company_role' => 'Pilih PSP atau Pemaju.'])->errorBag('parties');
        }
        DB::transaction(function () use ($actor, $draft, $role): void {
            $locked = ApplicantDraft::query()->lockForUpdate()->findOrFail($draft->id);
            abort_if(self::paymentStarted($locked), 409, 'Peranan syarikat tidak boleh ditukar selepas bayaran.');
            // A live party would silently swap sides.
            abort_if(DraftParty::query()->where('draft_id', $locked->id)->whereIn('status', DraftParty::LIVE)->exists(), 409,
                'Tarik balik pihak yang ditugaskan sebelum menukar peranan syarikat.');
            $before = $locked->company_role;
            $locked->forceFill(['company_role' => $role])->save();
            $this->audit($locked, $actor, 'draft_company_role_set', ['from' => $before, 'to' => $role]);
        });
        $draft->company_role = $role;
    }

    public function accept(User $admin, int $partyId): DraftParty
    {
        return $this->decide($admin, $partyId, 'active', 'draft_party_accepted');
    }

    public function decline(User $admin, int $partyId): DraftParty
    {
        return $this->decide($admin, $partyId, 'declined', 'draft_party_declined');
    }

    public function withdraw(User $actor, ApplicantDraft $draft): void
    {
        $this->access->authorize($actor, $draft, 'manage_parties');
        DB::transaction(function () use ($actor, $draft): void {
            $locked = ApplicantDraft::query()->lockForUpdate()->findOrFail($draft->id);
            abort_if(self::paymentStarted($locked), 409, 'Pihak lain hanya boleh ditarik balik sebelum bayaran.');
            $party = DraftParty::query()->where('draft_id', $locked->id)->whereIn('status', DraftParty::LIVE)->lockForUpdate()->first();
            abort_if($party === null, 409, 'Tiada pihak untuk ditarik balik.');
            $before = $party->status;
            $party->forceFill(['status' => 'withdrawn', 'decided_by' => $actor->id, 'decided_at' => now()])->save();
            // The withdrawn company's handlers stop handling the draft; a later assignment starts afresh.
            DB::table('core.draft_handlers')->where('draft_id', $locked->id)->where('company_id', $party->company_id)->delete();
            $this->audit($locked, $actor, 'draft_party_withdrawn', ['party_id' => $party->id, 'company_id' => $party->company_id, 'from' => $before]);
            foreach (Company::query()->findOrFail($party->company_id)->activeAdmins()->pluck('user_id') as $adminId) {
                $this->outbox->queue((int) $adminId, DraftPartyWithdrawn::class, ['partyId' => $party->id]);
            }
        });
        $this->send();
    }

    /** Invitations waiting for this user's company, when the user is one of its active admins. */
    public function pendingFor(User $user): Collection
    {
        $membership = $user->activeMembership();
        if ($membership === null || ! $membership->isAdmin()) {
            return collect();
        }

        return DraftParty::query()->where('company_id', $membership->company_id)->where('status', 'invited')
            ->whereHas('draft')->with(['draft.company', 'draft.applicationType'])->orderBy('id')->get()
            // After payment the invitation can no longer be accepted, so it stops being a to-do.
            ->reject(fn (DraftParty $party) => self::paymentStarted($party->draft))->values();
    }

    /** A payment was started (pending or paid) or the paid check journey exists. */
    public static function paymentStarted(ApplicantDraft $draft): bool
    {
        return CheckPayment::query()->where('draft_id', $draft->id)->whereIn('status', ['pending', 'paid'])->exists()
            || PaidCheckJourney::query()->where('draft_id', $draft->id)->exists();
    }

    private function decide(User $admin, int $partyId, string $status, string $event): DraftParty
    {
        $party = DB::transaction(function () use ($admin, $partyId, $status, $event): DraftParty {
            // Draft first, then the party: the order withdraw() takes, so simultaneous clicks wait instead of deadlocking.
            $draftId = DraftParty::query()->whereKey($partyId)->value('draft_id');
            abort_if($draftId === null, 404);
            $draft = ApplicantDraft::query()->lockForUpdate()->findOrFail($draftId);
            $party = DraftParty::query()->lockForUpdate()->findOrFail($partyId);
            $membership = $admin->activeMembership();
            abort_unless($membership !== null && $membership->isAdmin() && $membership->company_id === $party->company_id, 404);
            abort_unless($party->status === 'invited', 409, 'Jemputan ini telah diputuskan.');
            if ($status === 'active') {
                abort_if(self::paymentStarted($draft), 409, 'Jemputan tidak boleh diterima selepas bayaran.');
            }
            $party->forceFill(['status' => $status, 'decided_by' => $admin->id, 'decided_at' => now()])->save();
            $this->audit($draft, $admin, $event, ['party_id' => $party->id, 'company_id' => $party->company_id]);
            foreach ($this->access->companyPeople($draft, (string) $draft->company_id) as $person) {
                $this->outbox->queue((int) $person->id, DraftPartyDecided::class, ['partyId' => $party->id]);
            }

            return $party;
        });
        $this->send();

        return $party;
    }

    private function audit(ApplicantDraft $draft, User $actor, string $event, array $after): void
    {
        AuditLog::query()->create(['auditable_type' => ApplicantDraft::class, 'auditable_id' => $draft->id, 'actor_id' => $actor->id,
            'event' => $event, 'after_values' => $after, 'ip_address' => request()?->ip()]);
    }

    private function send(): void
    {
        try {
            $this->outbox->sendDue();
        } catch (Throwable $e) {
            report($e); // the scheduled sweeper retries
        }
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['ssm_number' => $message])->errorBag('parties');
    }
}
