<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('core.osc_agenda_versions', function (Blueprint $table): void {
            $table->jsonb('evidence_manifest')->nullable();
        });

        Schema::create('core.osc_agenda_gis_snapshots', function (Blueprint $table): void {
            $table->foreignId('agenda_version_id')->constrained('core.osc_agenda_versions')->cascadeOnDelete();
            $table->foreignId('snapshot_id')->constrained('core.gis_layer_snapshots')->restrictOnDelete();
            $table->primary(['agenda_version_id', 'snapshot_id']);
            $table->index('snapshot_id');
        });
    }

    public function down(): void
    {
        if (DB::table('core.osc_agenda_versions')->whereNotNull('evidence_manifest')->exists()) {
            throw new RuntimeException('Published agenda evidence exists; use a data-preserving forward fix.');
        }

        Schema::dropIfExists('core.osc_agenda_gis_snapshots');
        Schema::table('core.osc_agenda_versions', function (Blueprint $table): void {
            $table->dropColumn('evidence_manifest');
        });
    }
};
