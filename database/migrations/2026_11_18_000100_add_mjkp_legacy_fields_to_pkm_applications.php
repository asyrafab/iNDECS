<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @var array<string, string>
     */
    private const MJKP_DOCUMENT_TYPES = [
        'pkm_mjkp_doc' => 'Kertas Kerja / Dokumen Permohonan (MJKP)',
        'pkm_mjkp_plan' => 'Pelan Susun Atur / Cadangan (MJKP)',
        'pkm_mjkp_pelan_tapak_scan' => 'Pelan Tapak Imbasan (MJKP)',
        'pkm_mjkp_pecah_semp_scan' => 'Pelan Pecah Sempadan Imbasan (MJKP)',
        'pkm_mjkp_kerja_tanah_scan' => 'Pelan Kerja Tanah Imbasan (MJKP)',
        'pkm_mjkp_bangunan_scan' => 'Pelan Bangunan Imbasan (MJKP)',
        'pkm_mjkp_gambar_1' => 'Gambar Tapak 1 (MJKP)',
        'pkm_mjkp_gambar_2' => 'Gambar Tapak 2 (MJKP)',
        'pkm_mjkp_gambar_3' => 'Gambar Tapak 3 (MJKP)',
        'pkm_mjkp_gambar_4' => 'Gambar Tapak 4 (MJKP)',
        'pkm_mjkp_gambar_5' => 'Gambar Tapak 5 (MJKP)',
    ];

    public function up(): void
    {
        DB::statement('ALTER TABLE core.applications ALTER COLUMN title TYPE text');

        Schema::table('core.sites', function (Blueprint $table): void {
            $table->decimal('longitude', 10, 7)->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
        });
        DB::statement('ALTER TABLE core.sites ADD COLUMN IF NOT EXISTS location geometry(Point, 4326)');
        DB::statement('CREATE INDEX IF NOT EXISTS sites_location_gist ON core.sites USING GIST (location)');

        Schema::table('perancang.app_pkm_applications', function (Blueprint $table): void {
            $table->integer('legacy_mjkp_id')->nullable()->unique();
            $table->string('legacy_status_code', 20)->nullable()->index();
            $table->text('legacy_status_kini')->nullable();
            $table->string('legacy_kategori', 50)->nullable()->index();
            $table->string('legacy_keluasan', 100)->nullable();
            $table->string('legacy_no_fail', 100)->nullable();
            $table->string('legacy_fail_m', 255)->nullable();
            $table->double('legacy_xid')->nullable();
            $table->double('legacy_yid')->nullable();
            $table->jsonb('legacy_payload')->nullable();
        });

        $now = now();
        foreach (self::MJKP_DOCUMENT_TYPES as $code => $name) {
            DB::table('core.document_types')->updateOrInsert(
                ['code' => $code],
                [
                    'name' => $name,
                    'description' => 'Lampiran diimport daripada pangkalan data Kertas_kerja MJKP.',
                    'allowed_extensions' => 'pdf,jpg,jpeg,png,gif,tif,tiff,webp,bmp',
                    'max_file_size_kb' => 102400,
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
            );
        }
    }

    public function down(): void
    {
        if (DB::table('perancang.app_pkm_applications')->whereNotNull('legacy_mjkp_id')->exists()) {
            throw new RuntimeException('Imported MJKP PKM data exists; use a data-preserving forward fix.');
        }

        DB::table('core.document_types')->whereIn('code', array_keys(self::MJKP_DOCUMENT_TYPES))->delete();

        DB::statement('DROP INDEX IF EXISTS core.sites_location_gist');
        DB::statement('ALTER TABLE core.sites DROP COLUMN IF EXISTS location');
        Schema::table('core.sites', function (Blueprint $table): void {
            $table->dropColumn(['longitude', 'latitude']);
        });

        Schema::table('perancang.app_pkm_applications', function (Blueprint $table): void {
            $table->dropColumn([
                'legacy_mjkp_id',
                'legacy_status_code',
                'legacy_status_kini',
                'legacy_kategori',
                'legacy_keluasan',
                'legacy_no_fail',
                'legacy_fail_m',
                'legacy_xid',
                'legacy_yid',
                'legacy_payload',
            ]);
        });
    }
};
