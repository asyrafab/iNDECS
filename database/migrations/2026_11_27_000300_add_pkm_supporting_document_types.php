<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Workshop PRC-002 "Maklumat tambahan": optional PKM supporting documents. */
return new class extends Migration
{
    public const TYPES = [
        ['code' => 'support_letter', 'name' => 'Surat Sokongan', 'description' => 'Surat sokongan agensi atau wakil rakyat bagi cadangan, jika ada.', 'order' => 70],
        ['code' => 'special_approval_letter', 'name' => 'Surat Kelulusan Perlingkungan Semula / Kelulusan Khas', 'description' => 'Kelulusan perlingkungan semula atau kelulusan khas Pihak Berkuasa Negeri yang berkaitan.', 'order' => 80],
        ['code' => 'impact_assessment', 'name' => 'Laporan SIA / TIA / EIA', 'description' => 'Laporan Penilaian Impak Sosial, Trafik atau Alam Sekitar yang berkaitan.', 'order' => 90],
        ['code' => 'water_supply_approval', 'name' => 'Ulasan / Kelulusan Enakmen Bekalan Air', 'description' => 'Ulasan atau kelulusan di bawah enakmen bekalan air, jika berkaitan.', 'order' => 100],
    ];

    public function up(): void
    {
        $now = now();
        $hasPkm = DB::table('application_types')->where('id', 'PKM')->exists();
        foreach (self::TYPES as $type) {
            DB::table('document_types')->updateOrInsert(['code' => $type['code']], [
                'name' => $type['name'], 'description' => $type['description'], 'allowed_extensions' => 'pdf,jpg,jpeg,png',
                'max_file_size_kb' => 20480, 'is_active' => true, 'updated_at' => $now, 'created_at' => $now,
            ]);
            if (! $hasPkm) {
                continue; // fresh databases get the requirement from DatabaseSeeder
            }
            $typeId = DB::table('document_types')->where('code', $type['code'])->value('id');
            DB::table('document_requirements')->updateOrInsert(
                ['application_type_id' => 'PKM', 'permission_category' => null, 'permission_type' => null, 'document_type_id' => $typeId],
                ['is_required' => false, 'sort_order' => $type['order'], 'is_active' => true, 'updated_at' => $now, 'created_at' => $now],
            );
        }
    }

    public function down(): void
    {
        $ids = DB::table('document_types')->whereIn('code', array_column(self::TYPES, 'code'))->pluck('id');
        if (DB::table('application_documents')->whereIn('document_type_id', $ids)->exists()) {
            return; // keep the catalogue once documents use it
        }
        DB::table('document_requirements')->whereIn('document_type_id', $ids)->delete();
        DB::table('document_types')->whereIn('id', $ids)->delete();
    }
};
