<?php

namespace App\Services\Perancang;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Workshop PRC-007: each district has one or more PIC officers in order. Every activation takes
 * the officer after the one last assigned and wraps to the first after the last.
 */
class PicRotationService
{
    /** Must run inside the caller's transaction: the district state row is locked until commit. */
    public function next(string $district): User
    {
        DB::table('perancang.pic_rotation_state')->insertOrIgnore(['district' => $district, 'created_at' => now(), 'updated_at' => now()]);
        $state = DB::table('perancang.pic_rotation_state')->where('district', $district)->lockForUpdate()->first();

        $members = $this->eligible($district);
        if ($members === []) {
            throw ValidationException::withMessages(['district' => "Tiada pegawai PIC aktif ditetapkan bagi daerah {$district}. Kemaskini giliran PIC dalam Tetapan Perancang."]);
        }
        $ids = array_column($members, 'user_id');
        $position = $state->last_user_id === null ? false : array_search((int) $state->last_user_id, $ids, true);
        if ($position === false && $state->last_user_id !== null) {
            // The last officer left the rotation: continue from the member ordered after them.
            $lastOrder = DB::table('perancang.pic_rotation_members')->where(['district' => $district, 'user_id' => $state->last_user_id])->value('sort_order');
            $after = $lastOrder === null ? [] : array_keys(array_filter($members, fn ($m) => $m['sort_order'] > $lastOrder));
            $nextIndex = $after[0] ?? 0;
        } else {
            $nextIndex = $position === false ? 0 : ($position + 1) % count($ids);
        }
        $userId = $ids[$nextIndex];

        DB::table('perancang.pic_rotation_state')->where('district', $district)->update(['last_user_id' => $userId, 'updated_at' => now()]);

        return User::query()->findOrFail($userId);
    }

    /** @return list<array{user_id: int, sort_order: int}> active members who can still work PKM, in order */
    public function eligible(string $district): array
    {
        $rows = DB::table('perancang.pic_rotation_members')->where('district', $district)->where('is_active', true)
            ->orderBy('sort_order')->orderBy('id')->get(['user_id', 'sort_order']);
        $users = User::query()->whereIn('id', $rows->pluck('user_id'))->get()->keyBy('id');

        return $rows->filter(fn ($row) => ($user = $users->get($row->user_id)) !== null
            && $user->is_active && $user->account_type === 'staff' && $user->department_id === 'JPBD'
            && $user->canPerformPkm('perancang.pkm.access'))
            ->map(fn ($row) => ['user_id' => (int) $row->user_id, 'sort_order' => (int) $row->sort_order])->values()->all();
    }

    /** The officer the next activation in this district would receive (display only, no lock). */
    public function preview(string $district): ?User
    {
        $members = $this->eligible($district);
        if ($members === []) {
            return null;
        }
        $ids = array_column($members, 'user_id');
        $last = DB::table('perancang.pic_rotation_state')->where('district', $district)->value('last_user_id');
        $position = $last === null ? false : array_search((int) $last, $ids, true);

        return User::query()->find($ids[$position === false ? 0 : ($position + 1) % count($ids)]);
    }
}
