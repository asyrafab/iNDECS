<?php

use App\Support\WorkshopWave2Permissions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Workshop PRC-007 / OSC-001: OSC activation of Pra-rundingan PKMs, district PIC rotation,
 * configurable working-day timers and the OSC register permissions.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('applications', function (Blueprint $table): void {
            $table->timestamp('activated_at')->nullable()->index();
            $table->foreignId('activated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedSmallInteger('timer_working_days')->nullable();
        });

        Schema::create('perancang.pic_rotation_members', function (Blueprint $table): void {
            $table->id();
            $table->string('district', 100);
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['district', 'user_id']);
            $table->index(['district', 'is_active', 'sort_order']);
        });

        Schema::create('perancang.pic_rotation_state', function (Blueprint $table): void {
            $table->string('district', 100)->primary();
            $table->foreignId('last_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('perancang.timer_settings', function (Blueprint $table): void {
            $table->id();
            $table->string('scope', 20); // category | addon
            $table->string('code', 100);
            $table->string('label', 160);
            $table->unsignedSmallInteger('working_days');
            $table->boolean('is_confirmed')->default(false);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['scope', 'code']);
        });

        WorkshopWave2Permissions::apply();
    }

    public function down(): void
    {
        WorkshopWave2Permissions::remove();
        Schema::dropIfExists('perancang.timer_settings');
        Schema::dropIfExists('perancang.pic_rotation_state');
        Schema::dropIfExists('perancang.pic_rotation_members');
        Schema::table('applications', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('activated_by');
            $table->dropColumn(['activated_at', 'timer_working_days']);
        });
    }
};
