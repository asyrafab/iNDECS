<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Workshop PRC-003 Part 2: developer portal access to a PKM and online KM extension requests. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('perancang.km_portal_access', function (Blueprint $table): void {
            $table->id();
            $table->foreignUlid('application_id')->constrained('core.applications')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('granted_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('revoked_at')->nullable();
            $table->timestampsTz();
            $table->index(['user_id', 'revoked_at']);
        });
        DB::statement('CREATE UNIQUE INDEX km_portal_access_one_active ON perancang.km_portal_access (application_id, user_id) WHERE revoked_at IS NULL');

        Schema::create('perancang.km_extension_requests', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('application_id')->constrained('core.applications')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->string('status', 20)->default('menunggu');
            $table->text('notes')->nullable();
            $table->string('letter_path', 500);
            $table->string('letter_name', 255);
            $table->unsignedBigInteger('letter_size');
            $table->string('letter_sha256', 64);
            $table->foreignId('decided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('decided_at')->nullable();
            $table->text('decision_note')->nullable();
            $table->unsignedBigInteger('extension_id')->nullable();
            $table->foreign('extension_id')->references('id')->on('perancang.km_extensions')->nullOnDelete();
            $table->timestampsTz();
            $table->index(['application_id', 'status']);
        });
        DB::statement("ALTER TABLE perancang.km_extension_requests ADD CONSTRAINT km_extension_requests_status_check CHECK (status IN ('menunggu', 'diluluskan', 'ditolak', 'ditarik_balik'))");
        DB::statement("CREATE UNIQUE INDEX km_extension_requests_one_pending ON perancang.km_extension_requests (application_id) WHERE status = 'menunggu'");
    }

    public function down(): void
    {
        Schema::dropIfExists('perancang.km_extension_requests');
        Schema::dropIfExists('perancang.km_portal_access');
    }
};
