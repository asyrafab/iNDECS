<?php

use App\Support\LjupDecisionPermissions;
use Illuminate\Database\Migrations\Migration;

/** KEJ-001: LJUP approver role and the issue workflow (ADR-392 increment 2). */
return new class extends Migration
{
    public function up(): void
    {
        LjupDecisionPermissions::apply();
    }

    public function down(): void
    {
        LjupDecisionPermissions::remove();
    }
};
