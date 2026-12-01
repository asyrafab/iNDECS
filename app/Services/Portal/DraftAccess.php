<?php

declare(strict_types=1);

namespace App\Services\Portal;

use App\Models\ApplicantDraft;
use App\Models\ApplicantDraftDocument;
use App\Models\ApplicationDocument;
use App\Models\AuditLog;
use App\Models\CheckPayment;
use App\Models\Company;
use App\Models\CompanyMember;
use App\Models\DraftHandler;
use App\Models\DraftParty;
use App\Models\IssuedLetter;
use App\Models\OutputRelease;
use App\Models\PaidCheckJourney;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * PRC-001: the one place that decides who may open or act on an applicant draft.
 *
 * Personal draft (company_id null): its creator only, exactly as before companies existed.
 * Company draft, two sides (Part 2):
 * - registering (the draft's company): active admins and the handlers they assign; every ability;
 * - assigned (the company whose draft_parties row is active): its admins and handlers view and upload only.
 * Each company's admins manage only their own company's handlers.
 * Access is derived per request from the database, so removal, withdrawal or suspension takes effect immediately.
 */
final class DraftAccess
{
    public const ABILITIES = ['view', 'upload', 'edit', 'pay', 'manage_handlers', 'manage_parties'];

    public function can(User $user, ApplicantDraft $draft, string $ability): bool
    {
        if (! in_array($ability, self::ABILITIES, true)) {
            return false;
        }
        $context = $this->context($user, $draft);
        if ($context === null) {
            return false;
        }

        return match ($ability) {
            'view', 'upload' => true,
            'edit', 'pay' => in_array($context['side'], ['owner', 'registering'], true),
            'manage_parties' => $context['side'] === 'registering',
            'manage_handlers' => $context['side'] === 'owner' || $context['admin'],
        };
    }

    /** 'owner' (personal draft), 'registering', 'assigned', or null when the user cannot open the draft. */
    public function side(User $user, ApplicantDraft $draft): ?string
    {
        return $this->context($user, $draft)['side'] ?? null;
    }

    /** The company the user acts for on this draft; null for the owner of a personal draft or a stranger. */
    public function actingCompanyId(User $user, ApplicantDraft $draft): ?string
    {
        return $this->context($user, $draft)['company_id'] ?? null;
    }

    /** PRC-001 Part 2: the assigned company sees shared files and its own; everyone else who can open the draft sees all. */
    public function canSeeDocument(User $user, ApplicantDraftDocument $document): bool
    {
        $draft = $document->draft;
        $context = $draft === null ? null : $this->context($user, $draft);
        if ($context === null) {
            return false;
        }

        return $context['side'] !== 'assigned' || $document->shared || $document->company_id === $context['company_id'];
    }

    /** The same rule for a submitted application's documents, on the flags carried over from the draft. */
    public function canSeeApplicationDocument(User $user, ApplicantDraft $draft, ApplicationDocument $document): bool
    {
        $context = $this->context($user, $draft);
        if ($context === null) {
            return false;
        }

        return $context['side'] !== 'assigned' || $document->portal_shared || $document->portal_company_id === $context['company_id'];
    }

    /** The company whose assignment to the draft is active (accepted), if any. */
    public function assignedCompanyId(ApplicantDraft $draft): ?string
    {
        if ($draft->company_id === null) {
            return null;
        }

        return DraftParty::query()->where('draft_id', $draft->id)->where('status', 'active')->value('company_id');
    }

    /** @return array{side: string, company_id: ?string, admin: bool}|null */
    private function context(User $user, ApplicantDraft $draft): ?array
    {
        if ($draft->company_id === null) {
            return (int) $draft->user_id === (int) $user->id ? ['side' => 'owner', 'company_id' => null, 'admin' => true] : null;
        }
        $membership = $user->activeMembership();
        if ($membership === null) {
            return null;
        }
        $companyId = $membership->company_id;
        $side = match (true) {
            $companyId === $draft->company_id => 'registering',
            $companyId === $this->assignedCompanyId($draft) => 'assigned',
            default => null,
        };
        if ($side === null) {
            return null;
        }
        $admin = $membership->role === 'admin';
        if (! $admin && ! DraftHandler::query()->where('draft_id', $draft->id)->where('user_id', $user->id)->where('company_id', $companyId)->exists()) {
            return null;
        }

        return ['side' => $side, 'company_id' => $companyId, 'admin' => $admin];
    }

    /** 404 when the user cannot open the draft at all; 403 when they can open it but lack the ability. */
    public function authorize(User $user, ApplicantDraft $draft, string $ability): void
    {
        abort_unless($this->can($user, $draft, 'view'), 404);
        abort_unless($this->can($user, $draft, $ability), 403);
    }

    /**
     * Users who receive the issued-letter notice: the owner of a personal draft, otherwise the holding party's
     * admins and handlers (Part 2: the PSP holds the approved outputs).
     */
    public function holders(ApplicantDraft $draft): Collection
    {
        if ($draft->company_id === null) {
            return User::query()->whereKey($draft->user_id)->get();
        }

        return $this->companyPeople($draft, (string) $this->holdingCompanyId($draft));
    }

    /**
     * PRC-001: who holds issued letters and signed plans — the company in the PSP role on this draft (the registering
     * company when it chose PSP, otherwise the assigned party); without one, the registering company. A suspended
     * company has nobody to receive or release the outputs, so the active party holds them. Null for a personal draft.
     */
    public function holdingCompanyId(ApplicantDraft $draft): ?string
    {
        if ($draft->company_id === null) {
            return null;
        }
        $assigned = $this->assignedCompanyId($draft);
        $parties = array_values(array_filter([$draft->company_id, $assigned]));
        $status = Company::query()->whereIn('id', $parties)->pluck('status', 'id');
        $active = fn (?string $id): bool => $id !== null && ($status[$id] ?? null) === 'active';
        $psp = match ($draft->company_role) {
            'psp' => $draft->company_id,
            'developer' => $assigned,
            default => null,
        };
        if ($active($psp)) {
            return $psp;
        }
        foreach ($parties as $companyId) {
            if ($active($companyId)) {
                return $companyId;
            }
        }

        return $draft->company_id;
    }

    /** The active party on the draft that does not hold the outputs, if any. */
    public function otherPartyId(ApplicantDraft $draft): ?string
    {
        $assigned = $this->assignedCompanyId($draft);
        if ($assigned === null) {
            return null;
        }

        return $this->holdingCompanyId($draft) === $assigned ? $draft->company_id : $assigned;
    }

    /** The user is on the holding side: the owner of a personal draft, or the holding company's admin or handler. */
    public function holdsOutputs(User $user, ApplicantDraft $draft): bool
    {
        $context = $this->context($user, $draft);

        return $context !== null && ($context['side'] === 'owner' || $context['company_id'] === $this->holdingCompanyId($draft));
    }

    /** The holding side downloads; the other party only after this letter was released to its company. */
    public function canDownloadOutput(User $user, ApplicantDraft $draft, IssuedLetter $letter): bool
    {
        if ($this->holdsOutputs($user, $draft)) {
            return true;
        }
        $companyId = $this->actingCompanyId($user, $draft);

        return $companyId !== null
            && OutputRelease::query()->where('issued_letter_id', $letter->id)->where('released_to_company_id', $companyId)->exists();
    }

    /** One company's people on the draft: its active admins and its handlers who are still active members. */
    public function companyPeople(ApplicantDraft $draft, string $companyId): Collection
    {
        $active = CompanyMember::query()->where('company_id', $companyId)->where('status', 'active')
            ->whereHas('company', fn ($q) => $q->where('status', 'active'));
        $ids = (clone $active)->where('role', 'admin')->pluck('user_id')
            ->merge((clone $active)->whereIn('user_id', DraftHandler::query()->where('draft_id', $draft->id)
                ->where('company_id', $companyId)->select('user_id'))->pluck('user_id'))
            ->unique();

        return User::query()->whereIn('id', $ids)->orderBy('id')->get();
    }

    /** Titles of the company's drafts for any active member (opening them still needs access). */
    public function companyDraftTitles(User $user): Collection
    {
        $membership = $user->activeMembership();
        if ($membership === null) {
            return collect();
        }

        $drafts = ApplicantDraft::query()->where('company_id', $membership->company_id)->with('applicationType')
            ->orderByDesc('updated_at')->limit(100)->get(['id', 'title', 'application_type_id', 'updated_at', 'company_id']);
        // One query for the user's handler rows; admins open every company draft.
        $handled = $membership->role === 'admin' ? null
            : DraftHandler::query()->where('user_id', $user->id)->where('company_id', $membership->company_id)
                ->whereIn('draft_id', $drafts->modelKeys())->pluck('draft_id')->flip();

        return $drafts->map(fn (ApplicantDraft $d): array => ['id' => $d->id, 'title' => $d->title, 'type' => $d->applicationType?->name,
            'updated_at' => $d->updated_at, 'can_open' => $handled === null || $handled->has($d->id)]);
    }

    /** New drafts by an active company member belong to the company; the creator becomes the first handler. */
    public function attachNewDraft(User $creator, ApplicantDraft $draft, ?string $role = null): void
    {
        $membership = $creator->activeMembership();
        if ($membership === null) {
            return;
        }
        // The role is asked on the form; a draft started by dropping files asks it on its page instead.
        $draft->forceFill(['company_id' => $membership->company_id,
            'company_role' => array_key_exists((string) $role, ApplicantDraft::COMPANY_ROLES) ? $role : null])->save();
        $this->handler($draft, $creator->id, $creator->id, $membership->company_id);
    }

    /** An admin assigns a member of their own company (registering or assigned side) to handle the draft. */
    public function assignHandler(User $admin, ApplicantDraft $draft, int $userId): void
    {
        $this->authorize($admin, $draft, 'manage_handlers');
        $companyId = $this->actingCompanyId($admin, $draft);
        abort_if($companyId === null, 403);
        DB::transaction(function () use ($admin, $draft, $userId, $companyId): void {
            $member = CompanyMember::query()->where('company_id', $companyId)->where('user_id', $userId)
                ->where('status', 'active')->lockForUpdate()->first();
            if ($member === null) {
                throw ValidationException::withMessages(['user_id' => 'Pilih ahli aktif syarikat anda.'])->errorBag('handlers');
            }
            if (! DraftHandler::query()->where('draft_id', $draft->id)->where('user_id', $userId)->exists()) {
                $this->handler($draft, $userId, $admin->id, $companyId);
                $this->audit($draft, $admin, 'draft_handler_assigned', ['user_id' => $userId, 'company_id' => $companyId]);
            }
        });
    }

    public function removeHandler(User $admin, ApplicantDraft $draft, int $userId): void
    {
        $this->authorize($admin, $draft, 'manage_handlers');
        $companyId = $this->actingCompanyId($admin, $draft);
        abort_if($companyId === null, 403);
        $deleted = DraftHandler::query()->where('draft_id', $draft->id)->where('user_id', $userId)->where('company_id', $companyId)->delete();
        if ($deleted > 0) {
            $this->audit($draft, $admin, 'draft_handler_removed', ['user_id' => $userId, 'company_id' => $companyId]);
        }
    }

    /** The creator of a personal draft moves it into their company, before any payment. */
    public function moveToCompany(User $owner, ApplicantDraft $draft): void
    {
        DB::transaction(function () use ($owner, $draft): void {
            $locked = ApplicantDraft::query()->lockForUpdate()->findOrFail($draft->id);
            abort_unless($locked->company_id === null && (int) $locked->user_id === (int) $owner->id, 404);
            $membership = $owner->activeMembership();
            abort_if($membership === null, 409, 'Sertai syarikat dahulu sebelum memindahkan draf.');
            abort_if(CheckPayment::query()->where('draft_id', $locked->id)->whereIn('status', ['pending', 'paid'])->exists()
                || PaidCheckJourney::query()->where('draft_id', $locked->id)->exists(), 409, 'Draf tidak boleh dipindahkan selepas bayaran.');
            $locked->forceFill(['company_id' => $membership->company_id])->save();
            // Part 2: the files uploaded before the move are the company's own (so it can share or keep them private).
            ApplicantDraftDocument::query()->where('draft_id', $locked->id)->whereNull('company_id')->update(['company_id' => $membership->company_id]);
            $this->handler($locked, $owner->id, $owner->id, $membership->company_id);
            $this->audit($locked, $owner, 'draft_moved_to_company', ['company_id' => $membership->company_id]);
        });
    }

    private function handler(ApplicantDraft $draft, int $userId, int $assignedBy, string $companyId): void
    {
        DB::table('core.draft_handlers')->insertOrIgnore(['draft_id' => $draft->id, 'company_id' => $companyId, 'user_id' => $userId,
            'assigned_by' => $assignedBy, 'created_at' => now()]);
    }

    private function audit(ApplicantDraft $draft, User $actor, string $event, array $after): void
    {
        AuditLog::query()->create(['auditable_type' => ApplicantDraft::class, 'auditable_id' => $draft->id, 'actor_id' => $actor->id,
            'event' => $event, 'after_values' => $after, 'ip_address' => request()?->ip()]);
    }
}
