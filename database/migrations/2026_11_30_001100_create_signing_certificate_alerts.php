<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** KEJ-001: one expiry alert per certificate per threshold (90, 60, 30 days). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('core.signing_certificate_alerts', function (Blueprint $table): void {
            $table->id();
            $table->char('certificate_fingerprint', 64);
            $table->unsignedSmallInteger('threshold_days');
            $table->timestampTz('sent_at');
            $table->unique(['certificate_fingerprint', 'threshold_days']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('core.signing_certificate_alerts');
    }
};
