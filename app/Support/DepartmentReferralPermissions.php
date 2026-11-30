<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Workshop Wave 3 (LSK-001) referral permissions. Idempotent: run by the migration (existing
 * databases) and at the end of DatabaseSeeder (fresh databases, where roles only exist after seeding).
 */
final class DepartmentReferralPermissions
{
    public const PERMISSIONS = [
        'core.referrals.send' => ['Hantar rujukan jabatan', 'Membenarkan pegawai merujuk permohonan kepada jabatan lain untuk ulasan.'],
        'core.referrals.respond' => ['Jawab rujukan jabatan', 'Membenarkan pegawai melihat, mengambil dan menjawab rujukan yang dihantar kepada jabatannya.'],
    ];

    /** role => [department_id|null, permissions] */
    public const GRANTS = [
        ['planning_officer', 'JPBD', ['core.referrals.send', 'core.referrals.respond']],
        ['senior_planning_officer', 'JPBD', ['core.referrals.send', 'core.referrals.respond']],
        ['building_officer', 'JBANG', ['core.referrals.send', 'core.referrals.respond']],
        ['senior_building_officer', 'JBANG', ['core.referrals.send', 'core.referrals.respond']],
        ['engineering_officer', 'JKEJ', ['core.referrals.send', 'core.referrals.respond']],
        ['senior_engineering_officer', 'JKEJ', ['core.referrals.send', 'core.referrals.respond']],
        ['landscape_officer', 'JLAND', ['core.referrals.send', 'core.referrals.respond']],
        ['senior_landscape_officer', 'JLAND', ['core.referrals.send', 'core.referrals.respond']],
        // OSC sends on behalf of the owning department (owner decision 2026-11-30).
        ['osc_secretary', null, ['core.referrals.send']],
        ['osc_steno', null, ['core.referrals.send']],
        ['system_admin', null, ['core.referrals.send', 'core.referrals.respond']],
    ];

    public static function apply(): void
    {
        $now = now();
        foreach (self::PERMISSIONS as $name => [$label, $description]) {
            DB::table('core.permissions')->updateOrInsert(['name' => $name],
                ['label' => $label, 'description' => $description, 'updated_at' => $now, 'created_at' => $now]);
        }
        $roles = DB::table('core.roles')->pluck('id')->all();
        foreach (self::GRANTS as [$role, $department, $permissions]) {
            if (! in_array($role, $roles, true)) {
                continue;
            }
            foreach ($permissions as $permission) {
                DB::table('core.role_permissions')->updateOrInsert(
                    ['role_id' => $role, 'permission_name' => $permission, 'department_id' => $department, 'application_type_id' => null],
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
