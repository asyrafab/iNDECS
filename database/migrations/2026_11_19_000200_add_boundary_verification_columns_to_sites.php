<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('core.sites', function (Blueprint $table): void {
            $table->string('boundary_status', 30)->default('unverified')->index();
            $table->unsignedSmallInteger('boundary_confidence')->nullable();
            $table->string('boundary_match_tier', 40)->nullable();
            $table->jsonb('boundary_checks')->nullable();
            $table->timestamp('boundary_verified_at')->nullable();
            $table->foreignId('boundary_verified_by')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('core.sites', function (Blueprint $table): void {
            $table->dropForeign(['boundary_verified_by']);
            $table->dropColumn([
                'boundary_status',
                'boundary_confidence',
                'boundary_match_tier',
                'boundary_checks',
                'boundary_verified_at',
                'boundary_verified_by',
            ]);
        });
    }
};
