<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** KEJ-001: immutable approver decisions on internal recommendations (ADR-392 increment 2). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('core.application_decisions', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('application_id')->constrained('applications')->restrictOnDelete();
            // One confirm-or-return per recommendation revision.
            $table->foreignUlid('recommendation_id')->unique()->constrained('core.application_recommendations')->restrictOnDelete();
            $table->unsignedInteger('recommendation_revision');
            $table->char('source_hash', 64);
            $table->ulid('accepted_submission_id');
            $table->char('document_set_hash', 64);
            $table->string('outcome', 20);
            $table->string('kind', 20);
            $table->text('note')->nullable();
            $table->jsonb('particulars');
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->timestampTz('decided_at');
            $table->index(['application_id', 'decided_at']);
        });
        DB::statement("ALTER TABLE core.application_decisions ADD CONSTRAINT application_decisions_kind_check CHECK (kind IN ('confirmed', 'returned'))");
        DB::statement("ALTER TABLE core.application_decisions ADD CONSTRAINT application_decisions_outcome_check CHECK (outcome IN ('approve', 'amend', 'reject'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('core.application_decisions');
    }
};
