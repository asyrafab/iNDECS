<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** KEJ-001: official letters, their signed files and the public verification codes. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('core.letter_sequences', function (Blueprint $table): void {
            $table->string('scope', 40);
            $table->unsignedSmallInteger('year');
            $table->unsignedInteger('last_number');
            $table->primary(['scope', 'year']);
        });

        Schema::create('core.issued_letters', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('application_id')->constrained('applications')->restrictOnDelete();
            $table->foreignUlid('decision_id')->unique()->constrained('core.application_decisions')->restrictOnDelete();
            $table->string('reference_no', 80)->unique();
            $table->string('template_key', 60);
            $table->unsignedSmallInteger('template_version');
            $table->jsonb('content_snapshot');
            $table->string('verification_code', 12)->unique();
            $table->string('state', 20)->default('pending');
            $table->string('status', 20)->default('active');
            $table->char('unsigned_sha256', 64)->nullable();
            $table->char('signed_sha256', 64)->nullable();
            $table->string('storage_path')->nullable();
            $table->unsignedBigInteger('byte_size')->nullable();
            $table->char('certificate_fingerprint', 64)->nullable();
            $table->string('certificate_subject', 500)->nullable();
            $table->string('signature_level', 20)->nullable();
            $table->foreignId('issued_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('issued_at')->nullable();
            $table->ulid('superseded_by')->nullable();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('revoked_at')->nullable();
            $table->text('revoke_reason')->nullable();
            $table->text('last_error')->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestampsTz();
            $table->index(['application_id', 'created_at']);
        });
        DB::statement("ALTER TABLE core.issued_letters ADD CONSTRAINT issued_letters_state_check CHECK (state IN ('pending', 'issued', 'failed'))");
        DB::statement("ALTER TABLE core.issued_letters ADD CONSTRAINT issued_letters_status_check CHECK (status IN ('active', 'superseded', 'revoked'))");
        // One live official letter per application.
        DB::statement("CREATE UNIQUE INDEX issued_letters_one_active ON core.issued_letters (application_id) WHERE state = 'issued' AND status = 'active'");

        Schema::create('core.signed_documents', function (Blueprint $table): void {
            $table->id();
            $table->foreignUlid('issued_letter_id')->constrained('core.issued_letters')->restrictOnDelete();
            $table->string('kind', 20);
            $table->ulid('application_document_id')->nullable();
            $table->string('file_name', 500);
            $table->string('verification_code', 12)->unique();
            $table->char('original_sha256', 64)->nullable();
            $table->char('signed_sha256', 64)->nullable();
            $table->string('not_signed_reason', 20)->nullable();
            $table->string('storage_path')->nullable();
            $table->unsignedBigInteger('byte_size')->nullable();
            $table->timestampTz('created_at');
            $table->index('signed_sha256');
            $table->index('original_sha256');
        });
        DB::statement("ALTER TABLE core.signed_documents ADD CONSTRAINT signed_documents_kind_check CHECK (kind IN ('letter', 'approved_plan', 'listed'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('core.signed_documents');
        Schema::dropIfExists('core.issued_letters');
        Schema::dropIfExists('core.letter_sequences');
    }
};
