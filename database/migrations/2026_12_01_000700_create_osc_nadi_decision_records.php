<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('core.osc_hall_states', function (Blueprint $table): void {
            $table->unsignedInteger('presentation_revision')->nullable();
        });
        DB::table('core.osc_hall_states')->whereNotNull('item_id')->update(['presentation_revision' => DB::raw('revision')]);

        Schema::create('core.osc_nadi_proposals', function (Blueprint $table): void {
            $table->id();
            $table->foreignUlid('agenda_item_id')->constrained('core.osc_agenda_items')->restrictOnDelete();
            $table->foreignId('agenda_version_id')->constrained('core.osc_agenda_versions')->restrictOnDelete();
            $table->unsignedInteger('revision');
            $table->string('outcome', 32);
            $table->text('proposal')->nullable();
            $table->text('conditions')->nullable();
            $table->foreignId('saved_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('saved_at');
            $table->unique(['agenda_item_id', 'revision']);
        });
        Schema::create('core.osc_nadi_peraku', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('proposal_id')->constrained('core.osc_nadi_proposals')->restrictOnDelete();
            $table->unsignedInteger('presentation_revision');
            $table->foreignId('endorsed_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('endorsed_at');
            $table->unique(['proposal_id', 'presentation_revision']);
        });
        Schema::create('core.osc_nadi_decisions', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('agenda_item_id')->unique()->constrained('core.osc_agenda_items')->restrictOnDelete();
            $table->foreignId('peraku_id')->unique()->constrained('core.osc_nadi_peraku')->restrictOnDelete();
            $table->foreignId('confirmed_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('confirmed_at');
        });
    }

    public function down(): void
    {
        if (DB::table('core.osc_nadi_decisions')->exists()) {
            throw new RuntimeException('NADI decision records exist; use a data-preserving forward fix.');
        }

        Schema::dropIfExists('core.osc_nadi_decisions');
        Schema::dropIfExists('core.osc_nadi_peraku');
        Schema::dropIfExists('core.osc_nadi_proposals');
        Schema::table('core.osc_hall_states', fn (Blueprint $table) => $table->dropColumn('presentation_revision'));
    }
};
