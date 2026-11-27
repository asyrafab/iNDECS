<?php

namespace App\Support;

use App\Services\Perancang\PkmDetailFields;
use Illuminate\Support\Facades\DB;

/**
 * Workshop Wave 2 permissions and placeholder timers. Idempotent: run by the migration (existing
 * databases) and by OscSeeder (fresh databases, where roles only exist after seeding).
 */
final class WorkshopWave2Permissions
{
    public const PERMISSIONS = [
        'osc.applications.view' => ['Daftar permohonan OSC', 'Membenarkan Unit OSC melihat dan memuat turun semua rekod permohonan pembangunan.'],
        'osc.applications.activate' => ['Aktifkan permohonan Pra-rundingan', 'Membenarkan Unit OSC mengaktifkan permohonan selepas pra-rundingan, menjana nombor fail dan menugaskan PIC.'],
        'perancang.settings.manage' => ['Tetapan Perancang', 'Membenarkan pengurusan giliran PIC mengikut daerah dan tempoh pemasa permohonan.'],
    ];

    /** role => [department_id|null, application_type_id|null, permissions] */
    public const GRANTS = [
        ['osc_secretary', null, null, ['osc.applications.view', 'osc.applications.activate']],
        ['osc_steno', null, null, ['osc.applications.view']],
        ['system_admin', null, null, ['osc.applications.view', 'osc.applications.activate', 'perancang.settings.manage']],
        ['senior_planning_officer', 'JPBD', 'PKM', ['perancang.settings.manage']],
    ];

    public static function apply(): void
    {
        $now = now();
        foreach (self::PERMISSIONS as $name => [$label, $description]) {
            DB::table('core.permissions')->updateOrInsert(['name' => $name],
                ['label' => $label, 'description' => $description, 'updated_at' => $now, 'created_at' => $now]);
        }
        $roles = DB::table('core.roles')->pluck('id')->all();
        foreach (self::GRANTS as [$role, $department, $type, $permissions]) {
            if (! in_array($role, $roles, true)) {
                continue;
            }
            foreach ($permissions as $permission) {
                DB::table('core.role_permissions')->updateOrInsert(
                    ['role_id' => $role, 'permission_name' => $permission, 'department_id' => $department, 'application_type_id' => $type],
                    ['updated_at' => $now, 'created_at' => $now],
                );
            }
        }
        // Placeholder working days, flagged unconfirmed until Perancang sets real values.
        $defaults = [];
        foreach (PkmDetailFields::CATEGORIES as $category) {
            $defaults[] = ['category', $category, $category, 60];
        }
        foreach (PkmDetailFields::ADDITIONAL_APPLICATIONS as $code => $label) {
            $defaults[] = ['addon', $code, $label, 30];
        }
        foreach ($defaults as [$scope, $code, $label, $days]) {
            if (! DB::table('perancang.timer_settings')->where(['scope' => $scope, 'code' => $code])->exists()) {
                DB::table('perancang.timer_settings')->insert(['scope' => $scope, 'code' => $code, 'label' => $label,
                    'working_days' => $days, 'is_confirmed' => false, 'created_at' => $now, 'updated_at' => $now]);
            }
        }
    }

    public static function remove(): void
    {
        DB::table('core.role_permissions')->whereIn('permission_name', array_keys(self::PERMISSIONS))->delete();
        DB::table('core.permissions')->whereIn('name', array_keys(self::PERMISSIONS))->delete();
    }
}
