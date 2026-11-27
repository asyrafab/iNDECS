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
        DB::statement('CREATE SCHEMA IF NOT EXISTS kejuruteraan');

        Schema::create('kejuruteraan.traffic_infrastructure_decisions', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('canonical_key', 160)->unique();
            $table->string('paper_number', 80)->nullable()->index();
            $table->string('file_reference', 140)->nullable()->index();
            $table->string('meeting_number', 40)->nullable();
            $table->date('decision_date')->nullable()->index();
            $table->string('category', 60)->index();
            $table->text('title');
            $table->string('road_name', 160)->nullable()->index();
            $table->jsonb('road_names')->default('[]');
            $table->string('taman_or_precinct', 160)->nullable()->index();
            $table->string('mukim', 80)->nullable();
            $table->string('district', 60)->nullable()->index();
            $table->string('applicant_or_agency', 255)->nullable();
            $table->string('decision_code', 40)->index();
            $table->text('summary_text')->nullable();
            $table->text('decision_text')->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->string('geocode_method', 40)->nullable();
            $table->string('local_attachment_path', 255)->nullable();
            $table->string('attachment_sha256', 64)->nullable();
            $table->string('source_table', 30)->nullable();
            $table->unsignedBigInteger('source_id')->nullable();
            $table->timestamps();
        });

        DB::statement('ALTER TABLE kejuruteraan.traffic_infrastructure_decisions ADD COLUMN location geometry(Point, 4326)');
        DB::statement('CREATE INDEX traffic_infra_decisions_location_gist ON kejuruteraan.traffic_infrastructure_decisions USING GIST (location)');
    }

    public function down(): void
    {
        Schema::dropIfExists('kejuruteraan.traffic_infrastructure_decisions');
    }
};
