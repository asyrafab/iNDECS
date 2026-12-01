<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** PRC-001 Part 2: the holding party released an issued letter and its signed plans to the other party. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('core.output_releases', function (Blueprint $table): void {
            $table->id();
            $table->foreignUlid('issued_letter_id')->constrained('core.issued_letters')->restrictOnDelete();
            $table->foreignUlid('released_to_company_id')->constrained('core.companies')->restrictOnDelete();
            $table->foreignId('released_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('released_at');
            $table->unique(['issued_letter_id', 'released_to_company_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('core.output_releases');
    }
};
