<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * ADR-433 review: a file number issued by OSC activation is never reused. Imported records keep
 * their historical duplicates, so the rule only covers activated applications.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE UNIQUE INDEX applications_activated_file_number_unique ON applications '
            .'(file_department_code, file_series_code, file_serial_number) WHERE activated_at IS NOT NULL');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS applications_activated_file_number_unique');
    }
};
