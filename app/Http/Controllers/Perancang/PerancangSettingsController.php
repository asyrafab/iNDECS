<?php

namespace App\Http\Controllers\Perancang;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\Perancang\PicRotationService;
use App\Services\Perancang\RotationStaffRegistrar;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Workshop PRC-007 (ADR-433): district PIC rotation and working-day timer settings. */
class PerancangSettingsController extends Controller
{
    public const DISTRICTS = ['utara' => 'Seberang Perai Utara', 'tengah' => 'Seberang Perai Tengah', 'selatan' => 'Seberang Perai Selatan'];

    public function index(PicRotationService $rotation): View
    {
        $members = DB::table('perancang.pic_rotation_members')->orderBy('sort_order')->orderBy('id')->get()->groupBy('district');
        return view('perancang.settings.index', [
            'districts' => self::DISTRICTS,
            'members' => $members,
            'names' => User::query()->whereIn('id', $members->flatten()->pluck('user_id'))->pluck('name', 'id'),
            'next' => collect(self::DISTRICTS)->map(fn (string $district) => $rotation->preview($district)),
            'timers' => DB::table('perancang.timer_settings')->orderBy('scope')->orderBy('id')->get(),
        ]);
    }

    public function updateRotation(Request $request, string $key): RedirectResponse
    {
        abort_unless(isset(self::DISTRICTS[$key]), 404);
        $district = self::DISTRICTS[$key];
        $data = $request->validate([
            'members' => ['nullable', 'array', 'max:50'],
            // Existing members only need to exist, so officers who left JPBD can still be removed.
            'members.*.user_id' => ['required', 'integer', 'distinct', Rule::in(DB::table('perancang.pic_rotation_members')->where('district', $district)->pluck('user_id')->map(fn ($id) => (int) $id)->all())],
            'members.*.sort_order' => ['nullable', 'integer', 'min:0', 'max:999'],
            'members.*.is_active' => ['nullable', 'boolean'],
            'remove' => ['nullable', 'integer'],
        ], [], ['members.*.user_id' => 'pegawai']);

        $rows = collect($data['members'] ?? [])->map(fn ($row, $index) => ['user_id' => (int) $row['user_id'],
            'sort_order' => (int) ($row['sort_order'] ?? $index), 'is_active' => (bool) ($row['is_active'] ?? false)]);
        if (filled($data['remove'] ?? null)) {
            $rows = $rows->reject(fn (array $row) => $row['user_id'] === (int) $data['remove'])->values();
        }

        DB::transaction(function () use ($district, $rows, $request): void {
            $before = DB::table('perancang.pic_rotation_members')->where('district', $district)->orderBy('sort_order')
                ->get(['user_id', 'sort_order', 'is_active'])->map(fn ($row) => (array) $row)->all();
            $removed = collect($before)->pluck('user_id')->map(fn ($id) => (int) $id)->diff($rows->pluck('user_id'));
            $last = DB::table('perancang.pic_rotation_state')->where('district', $district)->lockForUpdate()->value('last_user_id');
            if ($last !== null && $removed->contains((int) $last)) {
                // Keep the rotation's place: point at the remaining member just before the removed one.
                $ordered = collect($before)->pluck('user_id')->map(fn ($id) => (int) $id)->values();
                $kept = $ordered->reject(fn ($id) => $removed->contains($id))->values();
                $position = $ordered->search((int) $last);
                $previous = $ordered->slice(0, $position)->reverse()->first(fn ($id) => $kept->contains($id)) ?? $kept->last();
                DB::table('perancang.pic_rotation_state')->where('district', $district)->update(['last_user_id' => $previous, 'updated_at' => now()]);
            }
            DB::table('perancang.pic_rotation_members')->where('district', $district)->whereNotIn('user_id', $rows->pluck('user_id'))->delete();
            foreach ($rows->sortBy('sort_order')->values() as $order => $row) {
                DB::table('perancang.pic_rotation_members')->updateOrInsert(['district' => $district, 'user_id' => $row['user_id']],
                    ['sort_order' => $order, 'is_active' => $row['is_active'], 'updated_at' => now(), 'created_at' => now()]);
            }
            AuditLog::query()->create(['auditable_type' => 'perancang.pic_rotation', 'auditable_id' => $district,
                'event' => 'pic_rotation_updated', 'actor_id' => $request->user()->id, 'before_values' => $before,
                'after_values' => $rows->sortBy('sort_order')->values()->all(), 'ip_address' => $request->ip()]);
        });

        return redirect()->route('perancang.settings.index')->with('success', "Giliran PIC {$district} dikemas kini.");
    }

    /** Semak: look the officer up in the MBSP staff directory and show who it is (no IC numbers). */
    public function lookupStaff(Request $request, RotationStaffRegistrar $registrar, string $key): RedirectResponse
    {
        abort_unless(isset(self::DISTRICTS[$key]), 404);
        $staffNumber = trim((string) $request->input('staff_number'));
        $lookup = $registrar->check($request->user(), self::DISTRICTS[$key], $staffNumber);

        return redirect()->route('perancang.settings.index')->with('staff_lookup', ['district' => $key, ...$lookup]);
    }

    /** Tambah ke giliran: checks MBSP again, registers the account when needed, then adds the officer. */
    public function addStaff(Request $request, RotationStaffRegistrar $registrar, string $key): RedirectResponse
    {
        abort_unless(isset(self::DISTRICTS[$key]), 404);
        $district = self::DISTRICTS[$key];
        $officer = $registrar->add($request->user(), $district, trim((string) $request->input('staff_number')), $request->ip(),
            $request->filled('email') ? (string) $request->input('email') : null);

        return redirect()->route('perancang.settings.index')->with('success', "{$officer->name} ditambah ke giliran PIC {$district}.");
    }

    public function updateTimers(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'timers' => ['required', 'array'],
            'timers.*.working_days' => ['required', 'integer', 'min:1', 'max:730'],
            'timers.*.is_confirmed' => ['nullable', 'boolean'],
        ], [], ['timers.*.working_days' => 'hari bekerja']);

        DB::transaction(function () use ($data, $request): void {
            $existing = DB::table('perancang.timer_settings')->whereIn('id', array_keys($data['timers']))->get()->keyBy('id');
            $changes = [];
            foreach ($data['timers'] as $id => $row) {
                $current = $existing->get((int) $id);
                if ($current === null) {
                    continue;
                }
                $values = ['working_days' => (int) $row['working_days'], 'is_confirmed' => (bool) ($row['is_confirmed'] ?? false)];
                if ((int) $current->working_days !== $values['working_days'] || (bool) $current->is_confirmed !== $values['is_confirmed']) {
                    DB::table('perancang.timer_settings')->where('id', $current->id)->update($values + ['updated_by' => $request->user()->id, 'updated_at' => now()]);
                    $changes[$current->scope.':'.$current->code] = ['dari' => (int) $current->working_days, 'kepada' => $values['working_days'], 'disahkan' => $values['is_confirmed']];
                }
            }
            if ($changes !== []) {
                AuditLog::query()->create(['auditable_type' => 'perancang.timer_settings', 'auditable_id' => 'pkm',
                    'event' => 'timer_settings_updated', 'actor_id' => $request->user()->id, 'after_values' => $changes, 'ip_address' => $request->ip()]);
            }
        });

        return redirect()->route('perancang.settings.index')->with('success', 'Tempoh pemasa dikemas kini. Permohonan yang sudah diaktifkan mengekalkan tarikh sasarannya.');
    }
}
