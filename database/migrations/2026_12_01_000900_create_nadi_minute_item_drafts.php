<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('core.osc_nadi_minute_item_drafts', function (Blueprint $table): void {
            $table->foreignUlid('agenda_item_id')->primary()->constrained('core.osc_agenda_items')->restrictOnDelete();
            $table->foreignId('agenda_version_id')->constrained('core.osc_agenda_versions')->restrictOnDelete();
            $table->unsignedInteger('revision');
            $table->text('discussion')->nullable();
            $table->jsonb('actions');
            $table->foreignId('updated_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('updated_at');
        });
    }

    public function down(): void
    {
        if (DB::table('core.osc_nadi_minute_item_drafts')->exists()) {
            throw new RuntimeException('NADI draft minutes exist; use a data-preserving forward fix.');
        }

        Schema::dropIfExists('core.osc_nadi_minute_item_drafts');
    }
};
