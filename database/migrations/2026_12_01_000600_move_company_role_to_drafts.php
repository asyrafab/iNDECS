<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * PRC-001 (owner decision 2026-12-01): a company is just a company. Whether it acts as the PSP or the Pemaju is
 * chosen on each draft, so the role moves from core.companies.type to core.applicant_drafts.company_role.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE core.applicant_drafts ADD COLUMN company_role varchar(20) NULL');
        DB::statement("ALTER TABLE core.applicant_drafts ADD CONSTRAINT applicant_drafts_company_role_check CHECK (company_role IN ('psp', 'developer'))");
        DB::statement('ALTER TABLE core.applicant_drafts ADD CONSTRAINT applicant_drafts_company_role_needs_company CHECK (company_role IS NULL OR company_id IS NOT NULL)');
        // Existing company drafts keep the role their company had.
        DB::statement('UPDATE core.applicant_drafts d SET company_role = c.type FROM core.companies c WHERE d.company_id = c.id');
        DB::statement('ALTER TABLE core.companies DROP CONSTRAINT companies_type_check');
        DB::statement('ALTER TABLE core.companies DROP COLUMN type');
    }

    public function down(): void
    {
        DB::statement("ALTER TABLE core.companies ADD COLUMN type varchar(20) NOT NULL DEFAULT 'psp'");
        DB::statement('ALTER TABLE core.companies ALTER COLUMN type DROP DEFAULT');
        DB::statement("ALTER TABLE core.companies ADD CONSTRAINT companies_type_check CHECK (type IN ('psp', 'developer'))");
        DB::statement('ALTER TABLE core.applicant_drafts DROP CONSTRAINT applicant_drafts_company_role_needs_company');
        DB::statement('ALTER TABLE core.applicant_drafts DROP CONSTRAINT applicant_drafts_company_role_check');
        DB::statement('ALTER TABLE core.applicant_drafts DROP COLUMN company_role');
    }
};
