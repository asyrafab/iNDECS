<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * KEJ-001: the LJUP approver (ADR-392 separation of duties) and the LJUP issue workflow.
 * Idempotent: run by the migration (existing databases) and at the end of DatabaseSeeder.
 * The approver role is created but assigned to nobody; administrators assign it per officer.
 */
final class LjupDecisionPermissions
{
    public const PERMISSION = 'kejuruteraan.ljup.decide';

    public const ROLE = 'kejuruteraan_ljup_approver';

    /** [action, label, from_stage, from_status, to_stage, to_status] */
    public const TRANSITIONS = [
        ['ljup_issue_approval', 'Keluarkan surat kelulusan', 'technical_circulation', 'submitted', 'approval_issued', 'approved'],
        ['ljup_issue_approval', 'Keluarkan surat kelulusan', 'approval_issued', 'approved', 'approval_issued', 'approved'],
        ['ljup_issue_approval', 'Keluarkan surat kelulusan', 'decision', 'rejected', 'approval_issued', 'approved'],
        ['ljup_issue_refusal', 'Keluarkan surat penolakan', 'technical_circulation', 'submitted', 'decision', 'rejected'],
        ['ljup_issue_refusal', 'Keluarkan surat penolakan', 'approval_issued', 'approved', 'decision', 'rejected'],
        ['ljup_issue_refusal', 'Keluarkan surat penolakan', 'decision', 'rejected', 'decision', 'rejected'],
    ];

    public static function apply(): void
    {
        $now = now();
        DB::table('core.permissions')->updateOrInsert(['name' => self::PERMISSION], ['label' => 'Keputusan dan surat LJUP',
            'description' => 'Membenarkan pelulus mengesahkan syor LJUP, mengeluarkan dan membatalkan surat keputusan bertandatangan digital (KEJ-001).',
            'updated_at' => $now, 'created_at' => $now]);
        DB::table('core.roles')->insertOrIgnore(['id' => self::ROLE, 'label' => 'Pelulus LJUP', 'account_type' => 'staff',
            'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);

        $grants = [
            [self::ROLE, 'JKEJ', 'LJUP', [self::PERMISSION, 'kejuruteraan.ljup.access', 'kejuruteraan.ljup.review']],
            ['system_admin', null, null, [self::PERMISSION]],
        ];
        $roles = DB::table('core.roles')->pluck('id')->all();
        foreach ($grants as [$role, $department, $type, $permissions]) {
            if (! in_array($role, $roles, true)) {
                continue;
            }
            foreach ($permissions as $permission) {
                if (! DB::table('core.permissions')->where('name', $permission)->exists()) {
                    continue;
                }
                DB::table('core.role_permissions')->updateOrInsert(
                    ['role_id' => $role, 'permission_name' => $permission, 'department_id' => $department, 'application_type_id' => $type],
                    ['updated_at' => $now, 'created_at' => $now],
                );
            }
        }

        if (! DB::table('core.application_types')->where('id', 'LJUP')->exists()) {
            return;
        }
        // LJUP applications are created by the paid portal journey, never by staff registration: no staff route uses this
        // permission. Only system_admin holds it, because system_admin holds every permission.
        DB::table('core.permissions')->updateOrInsert(['name' => 'kejuruteraan.ljup.register'], ['label' => 'Daftar LJUP (portal sahaja)',
            'description' => 'Permohonan LJUP didaftarkan melalui portal pemohon; tiada laluan pendaftaran kakitangan.', 'updated_at' => $now, 'created_at' => $now]);
        if (in_array('system_admin', $roles, true)) {
            DB::table('core.role_permissions')->updateOrInsert(['role_id' => 'system_admin', 'permission_name' => 'kejuruteraan.ljup.register',
                'department_id' => null, 'application_type_id' => null], ['updated_at' => $now, 'created_at' => $now]);
        }
        DB::table('core.workflow_templates')->insertOrIgnore(['application_type_id' => 'LJUP', 'version' => 1,
            'initial_stage' => 'technical_check', 'initial_status' => 'in_review', 'registration_permission' => 'kejuruteraan.ljup.register',
            'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        $templateId = DB::table('core.workflow_templates')->where('application_type_id', 'LJUP')->where('version', 1)->value('id');
        foreach (self::TRANSITIONS as [$action, $label, $fromStage, $fromStatus, $toStage, $toStatus]) {
            DB::table('core.workflow_transitions')->updateOrInsert(
                ['workflow_template_id' => $templateId, 'action' => $action, 'from_stage' => $fromStage, 'from_status' => $fromStatus],
                ['label' => $label, 'to_stage' => $toStage, 'to_status' => $toStatus, 'permission_name' => self::PERMISSION,
                    'guard' => null, 'updated_at' => $now, 'created_at' => $now],
            );
        }
        DB::table('core.applications')->where('application_type_id', 'LJUP')->whereNull('workflow_template_id')
            ->update(['workflow_template_id' => $templateId]);
    }

    public static function remove(): void
    {
        // The LJUP template is ours: drop it so earlier rollbacks can delete the LJUP application type.
        $templateId = DB::table('core.workflow_templates')->where('application_type_id', 'LJUP')->where('version', 1)->value('id');
        if ($templateId !== null) {
            DB::table('core.applications')->where('workflow_template_id', $templateId)->update(['workflow_template_id' => null]);
            DB::table('core.workflow_transitions')->where('workflow_template_id', $templateId)->delete();
            DB::table('core.workflow_templates')->where('id', $templateId)->delete();
        }
        DB::table('core.role_permissions')->where('role_id', self::ROLE)->delete();
        DB::table('core.role_permissions')->whereIn('permission_name', [self::PERMISSION, 'kejuruteraan.ljup.register'])->delete();
        DB::table('core.permissions')->whereIn('name', [self::PERMISSION, 'kejuruteraan.ljup.register'])->delete();
    }
}
