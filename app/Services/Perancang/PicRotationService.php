<?php

namespace App\Services\Perancang;

use App\Models\Application;
use App\Models\User;
use App\Services\CorePermissionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Workshop PRC-007 (ADR-433): each district has one or more PIC officers in order. Every activation
 * takes the officer after the one last assigned and wraps to the first after the last. Officers who
 * could not take the task (inactive, outside the district scope, no task permission) are skipped.
 */
class PicRotationService
{
    /**
     * Must run inside the caller's transaction: the district state row is locked until commit.
     *
     * @param  callable(User): bool|null  $accepts  final per-record check (e.g. task assignability)
     */
    public function next(string $district, ?Application $application = null, ?callable $accepts = null): User
    {
        DB::table('perancang.pic_rotation_state')->insertOrIgnore(['district' => $district, 'created_at' => now(), 'updated_at' => now()]);
        $state = DB::table('perancang.pic_rotation_state')->where('district', $district)->lockForUpdate()->first();

        $members = $this->eligible($district);
        if ($members === []) {
            throw ValidationException::withMessages(['district' => "Tiada pegawai PIC yang layak dalam giliran daerah {$district}. Kemaskini giliran PIC dalam Tetapan Perancang."]);
        }
        $start = $this->startIndex($district, $members, $state->last_user_id === null ? null : (int) $state->last_user_id);
        for ($offset = 0; $offset < count($members); $offset++) {
            $user = User::query()->find($members[($start + $offset) % count($members)]['user_id']);
            if ($user !== null && ($accepts === null || $accepts($user))) {
                DB::table('perancang.pic_rotation_state')->where('district', $district)->update(['last_user_id' => $user->id, 'updated_at' => now()]);

                return $user;
            }
        }

        throw ValidationException::withMessages(['district' => "Tiada pegawai dalam giliran daerah {$district} boleh menerima tugasan bagi rekod ini. Semak kebenaran tugasan dan daerah pegawai."]);
    }

    /** The officer the next activation in this district would receive (display only, no lock). */
    public function preview(string $district): ?User
    {
        $members = $this->eligible($district);
        if ($members === []) {
            return null;
        }
        $last = DB::table('perancang.pic_rotation_state')->where('district', $district)->value('last_user_id');

        return User::query()->find($members[$this->startIndex($district, $members, $last === null ? null : (int) $last)]['user_id']);
    }

    /** @return list<array{user_id: int, sort_order: int}> active members who can work PKM tasks in this district, in order */
    public function eligible(string $district): array
    {
        $rows = DB::table('perancang.pic_rotation_members')->where('district', $district)->where('is_active', true)
            ->orderBy('sort_order')->orderBy('id')->get(['user_id', 'sort_order']);
        $users = User::query()->whereIn('id', $rows->pluck('user_id'))->get()->keyBy('id');

        return $rows->filter(fn ($row) => ($user = $users->get($row->user_id)) !== null && $this->canServe($user, $district))
            ->map(fn ($row) => ['user_id' => (int) $row->user_id, 'sort_order' => (int) $row->sort_order])->values()->all();
    }

    /** Same rule the officer task queue uses (ADR-433 review): JPBD staff with PKM and task-work rights in this district. */
    public function canServe(User $user, string $district): bool
    {
        $permissions = app(CorePermissionService::class);

        return $user->is_active && $user->account_type === 'staff' && $user->department_id === 'JPBD'
            && (blank($user->district) || $user->district === $district)
            && $user->canPerformPkm('perancang.pkm.access')
            && $permissions->userCan($user, 'core.tasks.view', 'JPBD', 'PKM')
            && $permissions->userCan($user, 'core.tasks.work', 'JPBD', 'PKM');
    }

    /** Index of the member after the last one assigned, also when that officer has since left the rotation. */
    private function startIndex(string $district, array $members, ?int $lastUserId): int
    {
        if ($lastUserId === null) {
            return 0;
        }
        $ids = array_column($members, 'user_id');
        $position = array_search($lastUserId, $ids, true);
        if ($position !== false) {
            return ($position + 1) % count($ids);
        }
        $lastOrder = DB::table('perancang.pic_rotation_members')->where(['district' => $district, 'user_id' => $lastUserId])->value('sort_order');
        if ($lastOrder === null) {
            return 0;
        }
        foreach ($members as $index => $member) {
            if ($member['sort_order'] > (int) $lastOrder) {
                return $index;
            }
        }

        return 0;
    }
}
