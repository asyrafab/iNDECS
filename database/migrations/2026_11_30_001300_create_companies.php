<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** PRC-001: PSP and developer companies; members join with an admin's approval. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('core.companies', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('type', 20);
            $table->string('name', 255);
            $table->string('ssm_number', 20)->unique();
            $table->string('status', 20)->default('active');
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestampsTz();
        });
        DB::statement("ALTER TABLE core.companies ADD CONSTRAINT companies_type_check CHECK (type IN ('psp', 'developer'))");
        DB::statement("ALTER TABLE core.companies ADD CONSTRAINT companies_status_check CHECK (status IN ('active', 'suspended'))");

        Schema::create('core.company_members', function (Blueprint $table): void {
            $table->id();
            $table->foreignUlid('company_id')->constrained('core.companies')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->string('role', 20)->default('member');
            $table->string('status', 20)->default('pending');
            $table->timestampTz('requested_at');
            $table->foreignId('decided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('decided_at')->nullable();
            $table->timestampsTz();
            $table->index(['company_id', 'status']);
        });
        DB::statement("ALTER TABLE core.company_members ADD CONSTRAINT company_members_role_check CHECK (role IN ('admin', 'member'))");
        DB::statement("ALTER TABLE core.company_members ADD CONSTRAINT company_members_status_check CHECK (status IN ('pending', 'active', 'rejected', 'removed'))");
        // One company per user.
        DB::statement("CREATE UNIQUE INDEX company_members_one_per_user ON core.company_members (user_id) WHERE status IN ('pending', 'active')");
    }

    public function down(): void
    {
        Schema::dropIfExists('core.company_members');
        Schema::dropIfExists('core.companies');
    }
};
