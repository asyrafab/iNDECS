<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Real BANGUNAN1 includes unlinked rows with no application serial at all.
        DB::statement('ALTER TABLE bangunan.app_pb_legacy_unmatched ALTER COLUMN serial DROP NOT NULL');
    }

    public function down(): void
    {
        if (DB::table('bangunan.app_pb_legacy_unmatched')->whereNull('serial')->exists()) {
            throw new RuntimeException('Unmatched source rows have no serial; preserve their data during rollback.');
        }
        DB::statement('ALTER TABLE bangunan.app_pb_legacy_unmatched ALTER COLUMN serial SET NOT NULL');
    }
};
