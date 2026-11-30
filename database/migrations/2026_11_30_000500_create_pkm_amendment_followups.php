<?php

use App\Support\KmValidityPermissions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Workshop PRC-008: "Lulus dengan pindaan" follow-up through the next OSC meetings. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('perancang.pkm_amendment_followups', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('application_id')->constrained('core.applications')->restrictOnDelete();
            $table->date('decided_on');
            $table->string('meeting_number', 60)->nullable();
            $table->text('amendments');
            $table->foreignId('presenter_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->string('state', 30)->default('menunggu_mesyuarat');
            $table->unsignedSmallInteger('current_round')->default(1);
            $table->unsignedSmallInteger('max_rounds')->default(2);
            $table->text('manual_reason')->nullable();
            $table->date('complied_on')->nullable();
            $table->string('plan_reference', 160)->nullable();
            $table->string('committee_decision', 20)->nullable();
            $table->date('committee_decided_on')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('closed_at')->nullable();
            $table->timestampsTz();
            $table->index('state');
        });
        DB::statement("ALTER TABLE perancang.pkm_amendment_followups ADD CONSTRAINT pkm_amendment_followups_state_check CHECK (state IN ('menunggu_mesyuarat', 'dalam_agenda', 'perlu_manual', 'disyorkan_tolak', 'dipatuhi', 'ditolak', 'diluluskan'))");
        DB::statement("CREATE UNIQUE INDEX pkm_amendment_followups_one_open ON perancang.pkm_amendment_followups (application_id) WHERE state IN ('menunggu_mesyuarat', 'dalam_agenda', 'perlu_manual', 'disyorkan_tolak')");

        Schema::create('perancang.pkm_amendment_rounds', function (Blueprint $table): void {
            $table->id();
            $table->foreignUlid('followup_id')->constrained('perancang.pkm_amendment_followups')->cascadeOnDelete();
            $table->unsignedSmallInteger('round');
            // Plain references: the OSC meeting tables have their own lifecycle (OscSchemaTest rolls them back).
            $table->ulid('meeting_id')->index();
            $table->ulid('agenda_item_id')->nullable()->index();
            $table->boolean('is_final')->default(false);
            $table->timestampsTz();
            $table->unique(['followup_id', 'round']);
        });

        KmValidityPermissions::apply();
    }

    public function down(): void
    {
        Schema::dropIfExists('perancang.pkm_amendment_rounds');
        Schema::dropIfExists('perancang.pkm_amendment_followups');
    }
};
