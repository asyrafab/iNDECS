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
        Schema::create('core.osc_minute_meetings', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('canonical_meeting_key', 80)->unique();
            $table->string('meeting_number', 50);
            $table->unsignedSmallInteger('meeting_year')->nullable()->index();
            $table->date('meeting_date')->nullable()->index();
            $table->boolean('is_special')->default(false);
            $table->string('venue', 500)->nullable();
            $table->string('chairperson')->nullable();
            $table->string('esurat_source', 30);
            $table->unsignedBigInteger('esurat_record_id');
            $table->string('source_title', 500)->nullable();
            $table->string('local_attachment_path', 500)->nullable();
            $table->char('attachment_sha256', 64)->nullable();
            $table->string('extract_status', 40);
            $table->unsignedInteger('paper_decisions_count')->default(0);
            $table->unsignedInteger('table_decisions_count')->default(0);
            $table->timestamps();
        });

        Schema::create('core.osc_minute_decisions', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('minute_meeting_id');
            $table->unsignedInteger('item_sequence');
            $table->ulid('application_id')->nullable()->index();
            $table->string('canonical_source_key', 255)->nullable()->index();
            $table->string('item_kind', 30);
            $table->string('department_id', 20)->index();
            $table->string('application_type_id', 20)->index();
            $table->string('sub_type', 40)->nullable();
            $table->string('section_no', 30)->nullable();
            $table->string('paper_code', 100)->nullable()->index();
            $table->string('department_file_ref', 255)->nullable()->index();
            $table->string('osc_file_ref', 255)->nullable()->index();
            $table->text('title');
            $table->string('applicant_name', 500)->nullable();
            $table->string('consultant_name', 500)->nullable();
            $table->string('district', 100)->nullable();
            $table->string('mukim', 100)->nullable();
            $table->jsonb('lots')->nullable();
            $table->string('decision_code', 40)->index();
            $table->date('decision_date')->nullable();
            $table->text('decision_text')->nullable();
            $table->text('conditions_text')->nullable();
            $table->string('match_method', 50)->nullable();
            $table->timestamps();

            $table->foreign('minute_meeting_id')->references('id')->on('core.osc_minute_meetings')->restrictOnDelete();
            $table->foreign('application_id')->references('id')->on('core.applications')->restrictOnDelete();
            $table->unique(['minute_meeting_id', 'item_sequence']);
        });
    }

    public function down(): void
    {
        if (DB::table('core.osc_minute_meetings')->exists() || DB::table('core.osc_minute_decisions')->exists()) {
            throw new RuntimeException('OSC minute records exist; use a data-preserving forward fix.');
        }

        Schema::dropIfExists('core.osc_minute_decisions');
        Schema::dropIfExists('core.osc_minute_meetings');
    }
};
