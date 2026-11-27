<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Guided start (ADR-414): a draft may start without an application type. Its files are ranked against every
 * published catalogue; the best item per type (with the keywords it matched) is kept so the PSP's later type
 * confirmation can place files without reading them again. The extracted text is still never stored.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE core.applicant_drafts ALTER COLUMN application_type_id DROP NOT NULL');
        // Particulars live in the department table chosen by the type; until then the PSP's answers wait here.
        Schema::table('core.applicant_drafts', function (Blueprint $table): void {
            $table->jsonb('intake_answers')->nullable();
        });
        Schema::table('core.applicant_draft_documents', function (Blueprint $table): void {
            $table->jsonb('type_candidates')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('core.applicant_draft_documents', function (Blueprint $table): void {
            $table->dropColumn('type_candidates');
        });
        Schema::table('core.applicant_drafts', function (Blueprint $table): void {
            $table->dropColumn('intake_answers');
        });
        DB::statement('ALTER TABLE core.applicant_drafts ALTER COLUMN application_type_id SET NOT NULL');
    }
};
