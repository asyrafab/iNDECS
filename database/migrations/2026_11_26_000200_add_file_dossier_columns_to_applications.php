<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('core.applications', function (Blueprint $table): void {
            $table->string('base_file_reference', 120)->nullable()->index();
            $table->string('file_department_code', 10)->nullable();
            $table->string('file_series_code', 40)->nullable();
            $table->string('file_serial_number', 30)->nullable();
            $table->string('file_volume_code', 40)->nullable();
            $table->string('plan_enclosure_no', 40)->nullable();
            $table->string('submission_variant_kind', 40)->nullable();
            $table->foreignUlid('canonical_application_id')->nullable()->index()
                ->constrained('core.applications')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('core.applications', function (Blueprint $table): void {
            $table->dropForeign(['canonical_application_id']);
            $table->dropIndex(['canonical_application_id']);
            $table->dropIndex(['base_file_reference']);
            $table->dropColumn(['base_file_reference', 'file_department_code', 'file_series_code',
                'file_serial_number', 'file_volume_code', 'plan_enclosure_no',
                'submission_variant_kind', 'canonical_application_id']);
        });
    }
};
