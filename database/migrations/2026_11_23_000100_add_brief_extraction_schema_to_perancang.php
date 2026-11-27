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
        Schema::table('perancang.app_pkm_applications', function (Blueprint $table): void {
            $table->string('brief_form_code', 30)->nullable();
            $table->string('brief_template_version', 80)->nullable();
            $table->string('committee_name', 160)->nullable();
            $table->string('meeting_number', 40)->nullable();
            $table->date('meeting_date')->nullable();
            $table->string('meeting_paper_ref', 120)->nullable()->index();
            $table->string('layout_plan_ref', 80)->nullable();
            $table->string('osc_reference', 160)->nullable()->index();
            $table->boolean('is_appeal')->default(false);

            $table->date('initial_submitted_at')->nullable();
            $table->date('resubmitted_at')->nullable();
            $table->date('plan_fee_paid_at')->nullable();
            $table->decimal('plan_fee_amount', 14, 2)->nullable();

            $table->decimal('gdv_amount', 16, 2)->nullable();
            $table->decimal('total_floor_area_sqft', 14, 2)->nullable();
            $table->decimal('total_floor_area_sqm', 14, 2)->nullable();
            $table->string('density_allowed_without_charge', 80)->nullable();
            $table->string('density_max_with_charge', 80)->nullable();
            $table->string('density_proposed_text', 80)->nullable();
            $table->string('plot_ratio_allowed_without_charge', 60)->nullable();
            $table->string('plot_ratio_allowed_with_charge', 60)->nullable();
            $table->string('plot_ratio_proposed_text', 60)->nullable();

            $table->decimal('open_space_required_sqm', 12, 2)->nullable();
            $table->decimal('open_space_provided_sqm', 12, 2)->nullable();
            $table->decimal('open_space_percentage', 6, 2)->nullable();
            $table->text('open_space_notes')->nullable();
            $table->integer('car_parking_required')->nullable();
            $table->integer('car_parking_provided')->nullable();
            $table->integer('motorcycle_parking_required')->nullable();
            $table->integer('motorcycle_parking_provided')->nullable();
            $table->integer('oku_parking_provided')->nullable();
            $table->integer('evcb_parking_provided')->nullable();

            $table->string('developer_company_name', 255)->nullable();
            $table->string('developer_ssm_number', 100)->nullable();
            $table->text('developer_registered_address')->nullable();
            $table->text('developer_operating_address')->nullable();
            $table->text('developer_directors')->nullable();

            $table->text('land_owners_text')->nullable();
            $table->string('power_of_attorney_ref', 255)->nullable();
            $table->text('land_category')->nullable();
            $table->text('declared_land_area_text')->nullable();
            $table->text('site_placement')->nullable();
            $table->string('declared_coordinates_text', 120)->nullable();
            $table->string('declared_parliament', 100)->nullable();
            $table->string('declared_dun', 100)->nullable();
            $table->text('site_condition')->nullable();
            $table->text('assessment_tax_note')->nullable();
            $table->text('structure_plan_zoning')->nullable();
            $table->text('local_plan_zoning')->nullable();
            $table->text('rezoning_notes')->nullable();
            $table->text('road_access')->nullable();
            $table->text('drainage_outfall')->nullable();

            $table->decimal('infra_charge_density_amount', 14, 2)->nullable();
            $table->decimal('infra_charge_floor_area_amount', 14, 2)->nullable();
            $table->decimal('infra_charge_plot_ratio_amount', 14, 2)->nullable();
            $table->jsonb('infra_charge_details')->nullable();

            $table->boolean('sec21_notice_taken')->nullable();
            $table->string('objection_hearing_meeting', 120)->nullable();
            $table->date('objection_hearing_date')->nullable();
            $table->text('objection_summary')->nullable();

            $table->text('director_opinion')->nullable();
            $table->text('committee_decision_request')->nullable();
            $table->string('signatory_name', 160)->nullable();
            $table->string('signatory_title', 160)->nullable();
            $table->string('prepared_by', 160)->nullable();
            $table->string('reviewed_by_1', 160)->nullable();
            $table->string('reviewed_by_2', 160)->nullable();

            $table->string('brief_source_file', 255)->nullable();
            $table->string('brief_source_format', 20)->nullable();
            $table->timestamp('brief_extracted_at')->nullable();
            $table->string('brief_extraction_status', 30)->nullable()->index();
            $table->jsonb('brief_payload')->nullable();
        });

        Schema::table('perancang.app_pkm_components', function (Blueprint $table): void {
            $table->string('phase', 80)->nullable();
            $table->string('block_or_type', 100)->nullable();
            $table->smallInteger('number_of_storeys')->nullable();
            $table->decimal('unit_floor_area_sqft', 12, 2)->nullable();
            $table->decimal('unit_floor_area_sqm', 12, 2)->nullable();
            $table->decimal('total_floor_area_sqft', 14, 2)->nullable();
            $table->decimal('percentage', 6, 2)->nullable();
            $table->smallInteger('sort_order')->default(0);
        });

        Schema::create('perancang.app_pkm_facilities', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('application_id');
            $table->string('phase', 80)->nullable();
            $table->string('facility_type', 80);
            $table->string('name', 255);
            $table->integer('units_required')->nullable();
            $table->integer('units_provided')->nullable();
            $table->integer('units_surplus')->nullable();
            $table->string('area_text', 160)->nullable();
            $table->decimal('area_sqm', 12, 2)->nullable();
            $table->decimal('percentage', 6, 2)->nullable();
            $table->text('notes')->nullable();
            $table->smallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->foreign('application_id')->references('application_id')->on('perancang.app_pkm_applications')->cascadeOnDelete();
            $table->index(['application_id', 'sort_order']);
        });

        Schema::create('perancang.app_pkm_technical_reviews', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('application_id');
            $table->string('item_number', 20)->nullable();
            $table->string('agency_code', 60);
            $table->string('agency_name', 255);
            $table->string('stance', 40);
            $table->string('reference_no', 255)->nullable();
            $table->date('review_date')->nullable();
            $table->boolean('is_osc_online')->default(false);
            $table->text('comments')->nullable();
            $table->smallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->foreign('application_id')->references('application_id')->on('perancang.app_pkm_applications')->cascadeOnDelete();
            $table->index(['application_id', 'sort_order']);
            $table->index(['agency_code', 'stance']);
        });

        Schema::create('perancang.app_pkm_neighbour_notices', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('application_id');
            $table->string('lot_number', 120);
            $table->date('notice_date')->nullable();
            $table->boolean('has_objection')->default(false);
            $table->string('objection_status_text', 120)->nullable();
            $table->string('objector_name', 255)->nullable();
            $table->date('objection_letter_date')->nullable();
            $table->text('objection_reasons')->nullable();
            $table->smallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->foreign('application_id')->references('application_id')->on('perancang.app_pkm_applications')->cascadeOnDelete();
            $table->index(['application_id', 'sort_order']);
        });

        Schema::create('perancang.app_pkm_issues', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('application_id');
            $table->string('issue_category', 60);
            $table->string('subject_or_agency', 255);
            $table->text('description');
            $table->decimal('charge_amount', 14, 2)->nullable();
            $table->text('developer_response')->nullable();
            $table->text('department_remarks')->nullable();
            $table->smallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->foreign('application_id')->references('application_id')->on('perancang.app_pkm_applications')->cascadeOnDelete();
            $table->index(['application_id', 'sort_order']);
        });

        Schema::create('perancang.app_pkm_conditions', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('application_id');
            $table->string('source', 30)->default('osc_brief');
            $table->smallInteger('condition_number');
            $table->text('condition_text');
            $table->timestamps();

            $table->foreign('application_id')->references('application_id')->on('perancang.app_pkm_applications')->cascadeOnDelete();
            $table->index(['application_id', 'source', 'condition_number']);
        });
    }

    public function down(): void
    {
        if (DB::table('perancang.app_pkm_applications')->whereNotNull('brief_extracted_at')->exists()) {
            throw new RuntimeException('Extracted PKM brief data exists; use a data-preserving forward fix.');
        }

        Schema::dropIfExists('perancang.app_pkm_conditions');
        Schema::dropIfExists('perancang.app_pkm_issues');
        Schema::dropIfExists('perancang.app_pkm_neighbour_notices');
        Schema::dropIfExists('perancang.app_pkm_technical_reviews');
        Schema::dropIfExists('perancang.app_pkm_facilities');

        Schema::table('perancang.app_pkm_components', function (Blueprint $table): void {
            $table->dropColumn([
                'phase',
                'block_or_type',
                'number_of_storeys',
                'unit_floor_area_sqft',
                'unit_floor_area_sqm',
                'total_floor_area_sqft',
                'percentage',
                'sort_order',
            ]);
        });

        Schema::table('perancang.app_pkm_applications', function (Blueprint $table): void {
            $table->dropColumn([
                'brief_form_code',
                'brief_template_version',
                'committee_name',
                'meeting_number',
                'meeting_date',
                'meeting_paper_ref',
                'layout_plan_ref',
                'osc_reference',
                'is_appeal',
                'initial_submitted_at',
                'resubmitted_at',
                'plan_fee_paid_at',
                'plan_fee_amount',
                'gdv_amount',
                'total_floor_area_sqft',
                'total_floor_area_sqm',
                'density_allowed_without_charge',
                'density_max_with_charge',
                'density_proposed_text',
                'plot_ratio_allowed_without_charge',
                'plot_ratio_allowed_with_charge',
                'plot_ratio_proposed_text',
                'open_space_required_sqm',
                'open_space_provided_sqm',
                'open_space_percentage',
                'open_space_notes',
                'car_parking_required',
                'car_parking_provided',
                'motorcycle_parking_required',
                'motorcycle_parking_provided',
                'oku_parking_provided',
                'evcb_parking_provided',
                'developer_company_name',
                'developer_ssm_number',
                'developer_registered_address',
                'developer_operating_address',
                'developer_directors',
                'land_owners_text',
                'power_of_attorney_ref',
                'land_category',
                'declared_land_area_text',
                'site_placement',
                'declared_coordinates_text',
                'declared_parliament',
                'declared_dun',
                'site_condition',
                'assessment_tax_note',
                'structure_plan_zoning',
                'local_plan_zoning',
                'rezoning_notes',
                'road_access',
                'drainage_outfall',
                'infra_charge_density_amount',
                'infra_charge_floor_area_amount',
                'infra_charge_plot_ratio_amount',
                'infra_charge_details',
                'sec21_notice_taken',
                'objection_hearing_meeting',
                'objection_hearing_date',
                'objection_summary',
                'director_opinion',
                'committee_decision_request',
                'signatory_name',
                'signatory_title',
                'prepared_by',
                'reviewed_by_1',
                'reviewed_by_2',
                'brief_source_file',
                'brief_source_format',
                'brief_extracted_at',
                'brief_extraction_status',
                'brief_payload',
            ]);
        });
    }
};
