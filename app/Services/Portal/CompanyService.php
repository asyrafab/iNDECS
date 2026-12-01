<?php

declare(strict_types=1);

namespace App\Services\Portal;

use App\Models\AuditLog;
use App\Models\Company;
use App\Models\CompanyMember;
use App\Models\User;
use App\Notifications\Portal\CompanyJoinRequested;
use App\Notifications\Portal\CompanyMembershipDecided;
use App\Services\NotificationOutboxService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * PRC-001: company registration and membership. The first user becomes the admin; later users join only with
 * an active admin's approval. One pending-or-active membership per user; a company always keeps an admin.
 */
final class CompanyService
{
    public const LAST_ADMIN = 'Syarikat mesti mempunyai sekurang-kurangnya seorang pentadbir.';

    public function __construct(private readonly NotificationOutboxService $outbox) {}

    public function register(User $user, string $type, string $name, string $ssm): Company
    {
        $ssm = Company::normaliseSsm($ssm);
        $name = trim($name);
        if (! array_key_exists($type, Company::TYPE_LABELS)) {
            $this->fail('type', 'Pilih jenis syarikat: PSP atau Pemaju.');
        }
        if ($name === '' || mb_strlen($name) > 255) {
            $this->fail('name', 'Masukkan nama syarikat (maksimum 255 aksara).');
        }
        if (! Company::validSsm($ssm)) {
            $this->fail('ssm_number', 'Nombor SSM tidak sah. Gunakan 12 digit (contoh 202001012345) atau format lama (contoh 1234567-X).');
        }

        return DB::transaction(function () use ($user, $type, $name, $ssm): Company {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $this->assertNoMembership($user);
            $taken = 'Syarikat dengan nombor SSM ini sudah berdaftar. Mohon untuk menyertainya.';
            if (Company::query()->where('ssm_number', $ssm)->exists()) {
                $this->fail('ssm_number', $taken);
            }
            $company = new Company;
            try {
                // A savepoint: another registration for the same SSM may commit between the check and this insert.
                DB::transaction(fn () => $company->forceFill(['type' => $type, 'name' => $name, 'ssm_number' => $ssm,
                    'status' => 'active', 'created_by' => $user->id])->save());
            } catch (UniqueConstraintViolationException) {
                $this->fail('ssm_number', $taken);
            }
            $member = $this->member($company, $user, 'admin', 'active', $user->id);
            $this->audit($company, $user, 'company_registered', ['type' => $type, 'name' => $name, 'ssm_number' => $ssm, 'member_id' => $member->id]);

            return $company;
        });
    }

    public function requestJoin(User $user, string $ssm): CompanyMember
    {
        $ssm = Company::normaliseSsm($ssm);
        $member = DB::transaction(function () use ($user, $ssm): CompanyMember {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $this->assertNoMembership($user);
            $company = Company::query()->where('ssm_number', $ssm)->where('status', 'active')->first();
            if ($company === null) {
                $this->fail('ssm_number', 'Tiada syarikat aktif dengan nombor SSM ini.');
            }
            $member = $this->member($company, $user, 'member', 'pending', null);
            $this->audit($company, $user, 'company_join_requested', ['member_id' => $member->id]);
            foreach ($company->activeAdmins()->pluck('user_id') as $adminId) {
                $this->outbox->queue((int) $adminId, CompanyJoinRequested::class, ['memberId' => $member->id]);
            }

            return $member;
        });
        $this->send();

        return $member;
    }

    public function approve(User $admin, int $memberId): void
    {
        $this->decide($admin, $memberId, 'active', 'company_member_approved');
    }

    public function reject(User $admin, int $memberId): void
    {
        $this->decide($admin, $memberId, 'rejected', 'company_member_rejected');
    }

    public function remove(User $admin, int $memberId): void
    {
        DB::transaction(function () use ($admin, $memberId): void {
            [$company, $member] = $this->lockForAdmin($admin, $memberId);
            abort_unless($member->status === 'active', 409, 'Ahli ini tidak aktif.');
            $this->assertKeepsAdmin($company, $member);
            $member->forceFill(['status' => 'removed', 'decided_by' => $admin->id, 'decided_at' => now()])->save();
            $this->dropHandlerRows($company, (int) $member->user_id);
            $this->audit($company, $admin, 'company_member_removed', ['member_id' => $member->id, 'user_id' => $member->user_id]);
        });
    }

    public function setRole(User $admin, int $memberId, string $role): void
    {
        if (! in_array($role, ['admin', 'member'], true)) {
            $this->fail('role', 'Peranan tidak sah.');
        }
        DB::transaction(function () use ($admin, $memberId, $role): void {
            [$company, $member] = $this->lockForAdmin($admin, $memberId);
            abort_unless($member->status === 'active', 409, 'Ahli ini tidak aktif.');
            if ($role === 'member') {
                $this->assertKeepsAdmin($company, $member);
            }
            $before = $member->role;
            $member->forceFill(['role' => $role])->save();
            $this->audit($company, $admin, 'company_member_role_changed', ['member_id' => $member->id, 'from' => $before, 'to' => $role]);
        });
    }

    public function leave(User $user): void
    {
        DB::transaction(function () use ($user): void {
            // Company first, then its members: the order remove() and the other admin actions take (no deadlock).
            $companyId = CompanyMember::query()->where('user_id', $user->id)->whereIn('status', ['pending', 'active'])->value('company_id');
            if ($companyId === null) {
                $this->fail('company', 'Anda bukan ahli mana-mana syarikat.');
            }
            $company = Company::query()->lockForUpdate()->findOrFail($companyId);
            $member = $this->lockMembers($company)
                ->first(fn (CompanyMember $m): bool => (int) $m->user_id === (int) $user->id && in_array($m->status, ['pending', 'active'], true));
            if ($member === null) {
                $this->fail('company', 'Anda bukan ahli mana-mana syarikat.');
            }
            if ($member->status === 'active') {
                $this->assertKeepsAdmin($company, $member);
            }
            $member->forceFill(['status' => 'removed', 'decided_by' => $user->id, 'decided_at' => now()])->save();
            $this->dropHandlerRows($company, (int) $user->id);
            $this->audit($company, $user, 'company_member_left', ['member_id' => $member->id]);
        });
    }

    public function suspend(User $staff, string $companyId, string $reason): void
    {
        abort_unless($staff->role === 'system_admin', 403);
        if (trim($reason) === '') {
            $this->fail('reason', 'Nyatakan sebab penggantungan.');
        }
        DB::transaction(function () use ($staff, $companyId, $reason): void {
            $company = Company::query()->lockForUpdate()->findOrFail($companyId);
            $company->forceFill(['status' => 'suspended'])->save();
            $this->audit($company, $staff, 'company_suspended', ['reason' => trim($reason)]);
        });
    }

    public function reactivate(User $staff, string $companyId): void
    {
        abort_unless($staff->role === 'system_admin', 403);
        DB::transaction(function () use ($staff, $companyId): void {
            $company = Company::query()->lockForUpdate()->findOrFail($companyId);
            $company->forceFill(['status' => 'active'])->save();
            $this->audit($company, $staff, 'company_reactivated', []);
        });
    }

    /** MBSP resolves a dispute over who controls a company: promote a member, optionally demote the other admins. */
    public function transferAdmin(User $staff, string $companyId, int $userId, bool $demoteOthers): void
    {
        abort_unless($staff->role === 'system_admin', 403);
        DB::transaction(function () use ($staff, $companyId, $userId, $demoteOthers): void {
            $company = Company::query()->lockForUpdate()->findOrFail($companyId);
            $members = $this->lockMembers($company);
            $target = $members->first(fn (CompanyMember $m): bool => (int) $m->user_id === $userId && $m->status === 'active');
            if ($target === null) {
                $this->fail('user_id', 'Pilih ahli aktif syarikat ini.');
            }
            $target->forceFill(['role' => 'admin'])->save();
            $demoted = [];
            if ($demoteOthers) {
                foreach ($members as $other) {
                    if ($other->id !== $target->id && $other->role === 'admin' && $other->status === 'active') {
                        $other->forceFill(['role' => 'member'])->save();
                        $demoted[] = $other->user_id;
                    }
                }
            }
            $this->audit($company, $staff, 'company_admin_transferred', ['user_id' => $userId, 'demoted' => $demoted]);
        });
    }

    private function decide(User $admin, int $memberId, string $status, string $event): void
    {
        DB::transaction(function () use ($admin, $memberId, $status, $event): void {
            [$company, $member] = $this->lockForAdmin($admin, $memberId);
            abort_unless($member->status === 'pending', 409, 'Permohonan ini telah diputuskan.');
            $member->forceFill(['status' => $status, 'decided_by' => $admin->id, 'decided_at' => now()])->save();
            $this->audit($company, $admin, $event, ['member_id' => $member->id, 'user_id' => $member->user_id]);
            $this->outbox->queue((int) $member->user_id, CompanyMembershipDecided::class, ['memberId' => $member->id]);
        });
        $this->send();
    }

    /** @return array{0: Company, 1: CompanyMember} after locking the company and all its members. */
    private function lockForAdmin(User $admin, int $memberId): array
    {
        $target = CompanyMember::query()->findOrFail($memberId);
        $company = Company::query()->lockForUpdate()->findOrFail($target->company_id);
        $members = $this->lockMembers($company);
        $actor = $members->first(fn (CompanyMember $m): bool => (int) $m->user_id === (int) $admin->id && $m->status === 'active');
        abort_unless($company->isActive() && $actor !== null && $actor->isAdmin(), 403);

        return [$company, $members->firstOrFail(fn (CompanyMember $m): bool => $m->id === $memberId)];
    }

    private function lockMembers(Company $company)
    {
        return CompanyMember::query()->where('company_id', $company->id)->orderBy('id')->lockForUpdate()->get();
    }

    /** A member who leaves or is removed stops handling the company's drafts; rejoining does not restore them. */
    private function dropHandlerRows(Company $company, int $userId): void
    {
        DB::table('core.draft_handlers')->where('user_id', $userId)->where('company_id', $company->id)->delete();
    }

    private function assertKeepsAdmin(Company $company, CompanyMember $leaving): void
    {
        if ($leaving->role !== 'admin') {
            return;
        }
        $others = CompanyMember::query()->where('company_id', $company->id)->where('role', 'admin')
            ->where('status', 'active')->whereKeyNot($leaving->id)->count();
        if ($others === 0) {
            $this->fail('company', self::LAST_ADMIN);
        }
    }

    private function assertNoMembership(User $user): void
    {
        if (CompanyMember::query()->where('user_id', $user->id)->whereIn('status', ['pending', 'active'])->exists()) {
            $this->fail('company', 'Anda sudah menjadi ahli atau menunggu kelulusan sebuah syarikat. Seorang pengguna hanya boleh menyertai satu syarikat.');
        }
    }

    private function member(Company $company, User $user, string $role, string $status, ?int $decidedBy): CompanyMember
    {
        $member = new CompanyMember;
        $member->forceFill(['company_id' => $company->id, 'user_id' => $user->id, 'role' => $role, 'status' => $status,
            'requested_at' => now(), 'decided_by' => $decidedBy, 'decided_at' => $decidedBy ? now() : null])->save();

        return $member;
    }

    private function audit(Company $company, User $actor, string $event, array $after): void
    {
        AuditLog::query()->create(['auditable_type' => Company::class, 'auditable_id' => $company->id, 'actor_id' => $actor->id,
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

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message])->errorBag('company');
    }
}
