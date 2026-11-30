<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** KEJ-001 (ADR-392): notifications written in the same transaction as the change they announce. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('core.notification_outbox', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('notification', 200);
            $table->jsonb('payload');
            $table->timestampTz('sent_at')->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->text('last_error')->nullable();
            $table->timestampTz('created_at');
            $table->index(['sent_at', 'attempts']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('core.notification_outbox');
    }
};
