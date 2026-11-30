<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** KEJ-001 review C1: one running issue job per letter. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('core.issued_letters', function (Blueprint $table): void {
            $table->timestampTz('claimed_until')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('core.issued_letters', function (Blueprint $table): void {
            $table->dropColumn('claimed_until');
        });
    }
};
