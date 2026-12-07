<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('core.osc_hall_states', function (Blueprint $table): void {
            $table->foreignUlid('meeting_id')->primary()->constrained('core.osc_meetings')->restrictOnDelete();
            $table->foreignId('agenda_version_id')->constrained('core.osc_agenda_versions')->restrictOnDelete();
            $table->foreignUlid('item_id')->nullable()->constrained('core.osc_agenda_items')->restrictOnDelete();
            $table->unsignedInteger('revision');
            $table->string('view', 12);
            $table->unsignedInteger('page')->nullable();
            $table->jsonb('camera')->nullable();
            $table->foreignId('updated_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('updated_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('core.osc_hall_states');
    }
};
