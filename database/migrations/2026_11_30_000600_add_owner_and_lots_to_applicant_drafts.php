<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** KEJ-001: the LJUP owner and lots, shown (masked) on the public verify page. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('core.applicant_drafts', function (Blueprint $table): void {
            $table->string('owner_name', 255)->nullable();
            $table->jsonb('lots')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('core.applicant_drafts', function (Blueprint $table): void {
            $table->dropColumn(['owner_name', 'lots']);
        });
    }
};
