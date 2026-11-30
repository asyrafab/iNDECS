<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** PRC-001: company drafts and the members who handle them. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('core.applicant_drafts', function (Blueprint $table): void {
            $table->foreignUlid('company_id')->nullable()->constrained('core.companies')->restrictOnDelete();
            $table->index('company_id');
        });

        Schema::create('core.draft_handlers', function (Blueprint $table): void {
            $table->id();
            $table->foreignUlid('draft_id')->constrained('core.applicant_drafts')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('assigned_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('created_at');
            $table->unique(['draft_id', 'user_id']);
            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('core.draft_handlers');
        Schema::table('core.applicant_drafts', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('company_id');
        });
    }
};
