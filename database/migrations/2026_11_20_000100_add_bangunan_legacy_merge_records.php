<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Historical project titles must be preserved without truncation.
        DB::statement('ALTER TABLE core.applications ALTER COLUMN title TYPE text');
        Schema::create('bangunan.app_pb_legacy_records', function (Blueprint $table): void {
            $table->ulid('application_id')->primary();
            $table->foreign('application_id')->references('id')->on('core.applications')->restrictOnDelete();
            $table->integer('legacy_pmn_id')->unique();
            $table->string('serial', 50)->index();
            $table->string('file_reference', 50)->index();
            $table->jsonb('source_payload');
            $table->jsonb('consultants_payload');
            $table->jsonb('buildings_payload');
            $table->jsonb('review_notes');
            $table->string('source_hash', 64);
            $table->timestampsTz();
        });
        Schema::create('bangunan.app_pb_legacy_ccc', function (Blueprint $table): void {
            $table->integer('legacy_ccc_id')->primary();
            $table->string('file_reference', 50)->index();
            $table->string('link_status', 30);
            $table->jsonb('source_payload');
            $table->timestampsTz();
        });
        Schema::create('bangunan.app_pb_legacy_unmatched', function (Blueprint $table): void {
            $table->string('source_type', 20);
            $table->integer('source_id');
            $table->string('serial', 50)->index();
            $table->jsonb('source_payload');
            $table->timestampsTz();
            $table->primary(['source_type', 'source_id']);
        });
    }

    public function down(): void
    {
        if (DB::table('bangunan.app_pb_legacy_records')->exists() || DB::table('bangunan.app_pb_legacy_ccc')->exists() || DB::table('bangunan.app_pb_legacy_unmatched')->exists()) {
            throw new RuntimeException('Merged legacy records exist; use a reviewed, data-preserving rollback.');
        }
        Schema::dropIfExists('bangunan.app_pb_legacy_unmatched');
        Schema::dropIfExists('bangunan.app_pb_legacy_ccc');
        Schema::dropIfExists('bangunan.app_pb_legacy_records');
        // Keep text titles: unrelated departmental records may already exceed 255 characters.
    }
};
