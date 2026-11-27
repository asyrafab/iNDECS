<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Guided start (ADR-414): the scripted question a typed answer was meant for, so AMIRA answers that question. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('core.amira_messages', function (Blueprint $table): void {
            $table->jsonb('intake_step')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('core.amira_messages', function (Blueprint $table): void {
            $table->dropColumn('intake_step');
        });
    }
};
