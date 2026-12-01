<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** PRC-001 Part 2: the company assigned to a draft, and which company each handler acts for. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('core.draft_parties', function (Blueprint $table): void {
            $table->id();
            $table->foreignUlid('draft_id')->constrained('core.applicant_drafts')->cascadeOnDelete();
            $table->foreignUlid('company_id')->constrained('core.companies')->restrictOnDelete();
            $table->string('status', 20);
            $table->foreignId('invited_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('decided_at')->nullable();
            $table->timestampsTz();
            $table->index('company_id');
        });
        DB::statement("ALTER TABLE core.draft_parties ADD CONSTRAINT draft_parties_status_check CHECK (status IN ('invited', 'active', 'declined', 'withdrawn'))");
        DB::statement("CREATE UNIQUE INDEX draft_parties_one_live ON core.draft_parties (draft_id) WHERE status IN ('invited', 'active')");

        Schema::table('core.draft_handlers', function (Blueprint $table): void {
            $table->foreignUlid('company_id')->nullable()->constrained('core.companies')->restrictOnDelete();
        });
        DB::statement('UPDATE core.draft_handlers h SET company_id = d.company_id FROM core.applicant_drafts d WHERE d.id = h.draft_id');
        // Handler rows on drafts that are not company drafts grant nothing; drop them before the column is required.
        DB::statement('DELETE FROM core.draft_handlers WHERE company_id IS NULL');
        DB::statement('ALTER TABLE core.draft_handlers ALTER COLUMN company_id SET NOT NULL');
        Schema::table('core.draft_handlers', function (Blueprint $table): void {
            $table->index(['company_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::table('core.draft_handlers', function (Blueprint $table): void {
            $table->dropIndex(['company_id', 'user_id']);
            $table->dropConstrainedForeignId('company_id');
        });
        Schema::dropIfExists('core.draft_parties');
    }
};
