<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Workshop PRC-006: planning decisions made outside MBSP (Rundingan Seksyen 20A, Pengecualian PKM). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('perancang.external_planning_records', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('kind', 30)->index();
            $table->string('reference', 160);
            $table->string('title', 500);
            $table->string('issuing_body', 255)->nullable();
            $table->date('decision_date')->nullable();
            $table->text('location')->nullable();
            $table->string('mukim', 100)->nullable();
            $table->text('notes')->nullable();
            $table->string('letter_path', 255)->nullable();
            $table->string('letter_original_name', 255)->nullable();
            $table->string('letter_checksum_sha256', 64)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['kind', 'reference']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('perancang.external_planning_records');
    }
};
