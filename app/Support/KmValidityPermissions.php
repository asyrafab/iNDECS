<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Workshop PRC-003 Part 1 permissions. Idempotent: run by the migration (existing databases) and
 * at the end of DatabaseSeeder (fresh databases, where roles only exist after seeding).
 */
final class KmValidityPermissions
{
    public const PERMISSIONS = [
        'perancang.km.validity' => ['Tempoh sah KM', 'Membenarkan pegawai merekod tarikh KM dikeluarkan dan perlanjutan tempoh KM.'],
        'perancang.km.extension.remove' => ['Buang perlanjutan KM', 'Membenarkan pegawai kanan membuang rekod perlanjutan KM terakhir yang salah.'],
        'bangunan.borang_b.record' => ['Borang B dan KM berkaitan', 'Membenarkan pegawai Bangunan memautkan pelan kepada PKM dan merekod Borang B serta kerja bermula.'],
        'perancang.km.amendment' => ['Lulus dengan pindaan', 'Membenarkan pegawai merekod keputusan lulus dengan pindaan, pematuhan pindaan dan keputusan jawatankuasa (PRC-008).'],
    ];

    /** role => [department_id|null, application_type_id|null, permissions] */
    public const GRANTS = [
        ['planning_officer', 'JPBD', 'PKM', ['perancang.km.validity', 'perancang.km.amendment']],
        ['senior_planning_officer', 'JPBD', 'PKM', ['perancang.km.validity', 'perancang.km.extension.remove', 'perancang.km.amendment']],
        ['building_officer', 'JBANG', null, ['bangunan.borang_b.record']],
        ['senior_building_officer', 'JBANG', null, ['bangunan.borang_b.record']],
        ['system_admin', null, null, ['perancang.km.validity', 'perancang.km.extension.remove', 'bangunan.borang_b.record', 'perancang.km.amendment']],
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
    }

    public static function remove(): void
    {
        DB::table('core.role_permissions')->whereIn('permission_name', array_keys(self::PERMISSIONS))->delete();
        DB::table('core.permissions')->whereIn('name', array_keys(self::PERMISSIONS))->delete();
    }
}
