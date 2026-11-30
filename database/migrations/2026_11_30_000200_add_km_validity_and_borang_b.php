<?php

use App\Support\KmValidityPermissions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Workshop PRC-003 Part 1: KM validity, extensions, Bangunan link to its PKM and Borang B. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('perancang.app_pkm_applications', function (Blueprint $table): void {
            $table->date('km_issued_on')->nullable();
            $table->timestampTz('km_permanent_at')->nullable();
            $table->foreignUlid('km_permanent_by_application_id')->nullable()->constrained('core.applications')->nullOnDelete();
            $table->index('approval_valid_until');
        });

        Schema::create('perancang.km_extensions', function (Blueprint $table): void {
            $table->id();
            $table->foreignUlid('application_id')->constrained('core.applications')->restrictOnDelete();
            $table->unsignedSmallInteger('sequence');
            $table->date('approved_on');
            $table->date('previous_valid_until');
            $table->date('new_valid_until');
            $table->string('letter_reference', 160);
            $table->string('source', 20)->default('pegawai');
            $table->text('notes')->nullable();
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->timestampsTz();
            $table->unique(['application_id', 'sequence']);
        });
        DB::statement('ALTER TABLE perancang.km_extensions ADD CONSTRAINT km_extensions_sequence_check CHECK (sequence BETWEEN 1 AND 4)');
        DB::statement("ALTER TABLE perancang.km_extensions ADD CONSTRAINT km_extensions_source_check CHECK (source IN ('pegawai', 'portal'))");

        Schema::table('bangunan.app_pb_applications', function (Blueprint $table): void {
            $table->foreignUlid('pkm_application_id')->nullable()->constrained('core.applications')->nullOnDelete();
            $table->date('borang_b_date')->nullable();
            $table->date('work_started_on')->nullable();
            $table->foreignId('borang_b_recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('borang_b_recorded_at')->nullable();
            $table->index('pkm_application_id');
        });

        KmValidityPermissions::apply();
    }

    public function down(): void
    {
        KmValidityPermissions::remove();
        Schema::table('bangunan.app_pb_applications', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('pkm_application_id');
            $table->dropConstrainedForeignId('borang_b_recorded_by');
            $table->dropColumn(['borang_b_date', 'work_started_on', 'borang_b_recorded_at']);
        });
        Schema::dropIfExists('perancang.km_extensions');
        Schema::table('perancang.app_pkm_applications', function (Blueprint $table): void {
            $table->dropIndex(['approval_valid_until']);
            $table->dropConstrainedForeignId('km_permanent_by_application_id');
            $table->dropColumn(['km_issued_on', 'km_permanent_at']);
        });
    }
};
