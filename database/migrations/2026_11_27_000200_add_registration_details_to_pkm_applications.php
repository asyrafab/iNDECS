<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Workshop PRC-002: add-on applications, Penyerahan Hak and officer-entered detail fields. */
return new class extends Migration
{
    private const COLUMNS = ['additional_applications', 'developer_form49_ref', 'developer_director_list', 'land_owner_type',
        'related_km_reference', 'related_km_status', 'assignor_name', 'assignee_name', 'development_charge_amount', 'development_charge_basis'];

    public function up(): void
    {
        Schema::table('perancang.app_pkm_applications', function (Blueprint $table): void {
            $table->jsonb('additional_applications')->nullable();
            $table->string('developer_form49_ref', 100)->nullable();
            $table->jsonb('developer_director_list')->nullable();
            $table->string('land_owner_type', 20)->nullable();
            $table->string('related_km_reference', 160)->nullable()->index();
            $table->string('related_km_status', 160)->nullable();
            $table->string('assignor_name', 255)->nullable();
            $table->string('assignee_name', 255)->nullable();
            $table->decimal('development_charge_amount', 14, 2)->nullable();
            $table->text('development_charge_basis')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('perancang.app_pkm_applications', function (Blueprint $table): void {
            $table->dropIndex(['related_km_reference']);
            $table->dropColumn(self::COLUMNS);
        });
    }
};
