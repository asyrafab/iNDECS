<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Borang J: follow-up of conditional PKM decisions (Lulus bersyarat / Tunai Syarat) until the committee closes them. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('perancang.pkm_condition_followups', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('application_id')->constrained('core.applications')->restrictOnDelete();
            $table->ulid('decision_id')->nullable()->unique();
            $table->string('source', 10);
            $table->string('source_meeting_number', 60)->nullable();
            $table->date('source_meeting_on');
            $table->string('agenda_number', 20)->nullable();
            $table->text('decision_text');
            $table->date('deadline_on');
            $table->string('state', 30);
            // Plain reference: the OSC meeting tables have their own lifecycle.
            $table->ulid('paused_until_meeting_id')->nullable();
            $table->text('perancang_note')->nullable();
            $table->string('recommendation', 10)->default('belum');
            $table->string('issue_type', 10)->nullable();
            $table->ulid('legacy_followup_id')->nullable()->unique();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('closed_reason', 30)->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('closed_at')->nullable();
            $table->timestampsTz();
            $table->index('state');
        });
        DB::statement("ALTER TABLE perancang.pkm_condition_followups ADD CONSTRAINT pkm_condition_followups_state_check CHECK (state IN ('menunggu_maklumbalas', 'sedia_diperaku', 'disyorkan_tarik_balik', 'menunggu_keputusan', 'selesai'))");
        DB::statement("ALTER TABLE perancang.pkm_condition_followups ADD CONSTRAINT pkm_condition_followups_source_check CHECK (source IN ('nadi', 'manual'))");
        DB::statement("ALTER TABLE perancang.pkm_condition_followups ADD CONSTRAINT pkm_condition_followups_recommendation_check CHECK (recommendation IN ('belum', 'lulus', 'tolak', 'tangguh'))");
        DB::statement("CREATE UNIQUE INDEX pkm_condition_followups_one_open ON perancang.pkm_condition_followups (application_id) WHERE state <> 'selesai'");

        Schema::create('perancang.pkm_condition_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignUlid('followup_id')->constrained('perancang.pkm_condition_followups')->cascadeOnDelete();
            $table->unsignedSmallInteger('position');
            $table->string('label', 30)->nullable();
            $table->text('text');
            $table->string('status', 20)->default('belum');
            $table->foreignId('marked_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('marked_at')->nullable();
            $table->timestampsTz();
            $table->unique(['followup_id', 'position']);
        });
        DB::statement("ALTER TABLE perancang.pkm_condition_items ADD CONSTRAINT pkm_condition_items_status_check CHECK (status IN ('belum', 'dipatuhi', 'tidak_berkaitan'))");

        Schema::create('perancang.pkm_condition_item_parties', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('item_id')->constrained('perancang.pkm_condition_items')->cascadeOnDelete();
            $table->string('party_type', 12);
            $table->string('party_code', 20);
            $table->unique(['item_id', 'party_type', 'party_code']);
        });
        DB::statement("ALTER TABLE perancang.pkm_condition_item_parties ADD CONSTRAINT pkm_condition_item_parties_type_check CHECK (party_type IN ('department', 'agency', 'pemaju'))");

        Schema::create('perancang.pkm_condition_decisions', function (Blueprint $table): void {
            $table->id();
            $table->foreignUlid('followup_id')->constrained('perancang.pkm_condition_followups')->cascadeOnDelete();
            $table->string('decision', 15);
            $table->date('decided_on');
            $table->string('meeting_number', 60)->nullable();
            $table->date('new_deadline_on')->nullable();
            $table->text('note')->nullable();
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->timestampsTz();
        });
        DB::statement("ALTER TABLE perancang.pkm_condition_decisions ADD CONSTRAINT pkm_condition_decisions_decision_check CHECK (decision IN ('lulus', 'tambah_masa', 'tangguh', 'tarik_balik', 'tolak', 'rujuk_spc', 'rujuk_jpn'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('perancang.pkm_condition_decisions');
        Schema::dropIfExists('perancang.pkm_condition_item_parties');
        Schema::dropIfExists('perancang.pkm_condition_items');
        Schema::dropIfExists('perancang.pkm_condition_followups');
    }
};
