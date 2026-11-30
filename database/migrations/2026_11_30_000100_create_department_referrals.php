<?php

use App\Support\DepartmentReferralPermissions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Workshop Wave 3 (LSK-001, LSK-002): department referrals and Landskap detection dismissals. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('core.department_referrals', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('application_id')->constrained('core.applications')->restrictOnDelete();
            $table->string('from_department_id', 20);
            $table->foreign('from_department_id')->references('id')->on('core.departments')->restrictOnDelete();
            $table->string('to_department_id', 20);
            $table->foreign('to_department_id')->references('id')->on('core.departments')->restrictOnDelete();
            $table->text('reason');
            $table->date('reply_by')->nullable();
            $table->string('trigger', 20)->default('manual');
            $table->jsonb('matched_terms')->nullable();
            $table->string('detection_fingerprint', 64)->nullable();
            $table->string('status', 20)->default('menunggu');
            $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('taken_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('taken_at')->nullable();
            $table->string('position', 30)->nullable();
            $table->text('comments')->nullable();
            $table->foreignId('replied_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('replied_at')->nullable();
            $table->foreignId('withdrawn_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('withdrawn_at')->nullable();
            $table->unsignedInteger('row_version')->default(1);
            $table->timestampsTz();
            $table->index(['to_department_id', 'status', 'created_at']);
            $table->index(['application_id', 'to_department_id']);
        });
        DB::statement("ALTER TABLE core.department_referrals ADD CONSTRAINT department_referrals_status_check CHECK (status IN ('menunggu', 'diambil', 'dijawab', 'ditarik_balik'))");
        DB::statement("ALTER TABLE core.department_referrals ADD CONSTRAINT department_referrals_trigger_check CHECK (trigger IN ('manual', 'detection'))");
        DB::statement("ALTER TABLE core.department_referrals ADD CONSTRAINT department_referrals_position_check CHECK (position IS NULL OR position IN ('tiada_halangan', 'disokong_bersyarat', 'tidak_disokong', 'tidak_berkaitan'))");
        DB::statement('ALTER TABLE core.department_referrals ADD CONSTRAINT department_referrals_departments_check CHECK (from_department_id <> to_department_id)');
        // One open referral per application and receiving department.
        DB::statement("CREATE UNIQUE INDEX department_referrals_one_open ON core.department_referrals (application_id, to_department_id) WHERE status IN ('menunggu', 'diambil')");

        Schema::create('core.referral_detection_dismissals', function (Blueprint $table): void {
            $table->id();
            $table->foreignUlid('application_id')->constrained('core.applications')->cascadeOnDelete();
            $table->string('department_id', 20);
            $table->foreign('department_id')->references('id')->on('core.departments')->restrictOnDelete();
            $table->string('fingerprint', 64);
            $table->jsonb('matched_terms');
            $table->foreignId('dismissed_by')->constrained('users')->restrictOnDelete();
            $table->timestampsTz();
            $table->unique(['application_id', 'department_id', 'fingerprint']);
        });

        DepartmentReferralPermissions::apply();
    }

    public function down(): void
    {
        DepartmentReferralPermissions::remove();
        Schema::dropIfExists('core.referral_detection_dismissals');
        Schema::dropIfExists('core.department_referrals');
    }
};
