<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** PRC-001 Part 2: the uploader's company and the share flag on draft documents, carried onto application documents. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('core.applicant_draft_documents', function (Blueprint $table): void {
            $table->foreignUlid('company_id')->nullable()->constrained('core.companies')->restrictOnDelete();
            $table->boolean('shared')->default(true);
        });
        DB::statement('UPDATE core.applicant_draft_documents x SET company_id = d.company_id FROM core.applicant_drafts d WHERE d.id = x.draft_id AND d.company_id IS NOT NULL');

        Schema::table('core.application_documents', function (Blueprint $table): void {
            // No foreign key: draft documents are deleted when files are removed or a draft is cleaned up.
            $table->ulid('draft_document_id')->nullable()->index();
            $table->foreignUlid('portal_company_id')->nullable()->constrained('core.companies')->restrictOnDelete();
            $table->boolean('portal_shared')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('core.application_documents', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('portal_company_id');
            $table->dropIndex(['draft_document_id']);
            $table->dropColumn(['draft_document_id', 'portal_shared']);
        });
        Schema::table('core.applicant_draft_documents', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('company_id');
            $table->dropColumn('shared');
        });
    }
};
