<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('core.osc_nadi_decision_deliveries', function (Blueprint $table): void {
            $table->foreignUlid('decision_id')->primary()->constrained('core.osc_nadi_decisions')->restrictOnDelete();
            $table->string('status', 24);
            $table->string('issue', 32)->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->timestampTz('available_at');
            $table->timestampTz('acknowledged_at')->nullable();
            $table->index(['status', 'available_at']);
        });

        Schema::create('core.osc_application_decision_receipts', function (Blueprint $table): void {
            $table->foreignUlid('decision_id')->primary()->constrained('core.osc_nadi_decisions')->restrictOnDelete();
            $table->foreignUlid('application_id')->constrained('core.applications')->restrictOnDelete();
            $table->foreignUlid('agenda_item_id')->unique()->constrained('core.osc_agenda_items')->restrictOnDelete();
            $table->foreignId('agenda_version_id')->constrained('core.osc_agenda_versions')->restrictOnDelete();
            $table->string('meeting_number');
            $table->unsignedInteger('agenda_version');
            $table->unsignedInteger('item_position');
            $table->string('outcome', 32);
            $table->text('proposal')->nullable();
            $table->text('conditions')->nullable();
            $table->foreignId('confirmed_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('confirmed_at');
            $table->timestampTz('acknowledged_at');
            $table->index(['application_id', 'confirmed_at']);
        });
    }

    public function down(): void
    {
        if (DB::table('core.osc_application_decision_receipts')->exists() || DB::table('core.osc_nadi_decision_deliveries')->exists()) {
            throw new RuntimeException('NADI delivery history exists; use a data-preserving forward fix.');
        }

        Schema::dropIfExists('core.osc_application_decision_receipts');
        Schema::dropIfExists('core.osc_nadi_decision_deliveries');
    }
};
