<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** ADR-436 review: the PIC task of an online extension request closes with the request. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('perancang.km_extension_requests', function (Blueprint $table): void {
            $table->foreignUlid('task_id')->nullable()->constrained('core.officer_tasks')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('perancang.km_extension_requests', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('task_id');
        });
    }
};
