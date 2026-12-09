<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Borang J: after Tangguh / Rujuk SPC / Rujuk JPN the flag pauses until the first OSC meeting after the decision day,
 * even when that meeting is not yet scheduled, so the pause stores the decision date instead of a meeting id.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('perancang.pkm_condition_followups', function (Blueprint $table): void {
            $table->date('paused_after_on')->nullable();
        });
        // Rows paused under the old column take the date of their latest pausing decision.
        DB::statement("UPDATE perancang.pkm_condition_followups f SET paused_after_on = (SELECT max(d.decided_on) FROM perancang.pkm_condition_decisions d
            WHERE d.followup_id = f.id AND d.decision IN ('tangguh', 'rujuk_spc', 'rujuk_jpn')) WHERE f.paused_until_meeting_id IS NOT NULL");
        Schema::table('perancang.pkm_condition_followups', function (Blueprint $table): void {
            $table->dropColumn('paused_until_meeting_id');
        });
    }

    public function down(): void
    {
        Schema::table('perancang.pkm_condition_followups', function (Blueprint $table): void {
            // Plain reference: the OSC meeting tables have their own lifecycle.
            $table->ulid('paused_until_meeting_id')->nullable();
        });
        DB::statement("UPDATE perancang.pkm_condition_followups f SET paused_until_meeting_id = (SELECT m.id FROM core.osc_meetings m
            WHERE m.scheduled_at >= ((f.paused_after_on + 1)::timestamp AT TIME ZONE 'Asia/Kuala_Lumpur') ORDER BY m.scheduled_at LIMIT 1)
            WHERE f.paused_after_on IS NOT NULL");
        Schema::table('perancang.pkm_condition_followups', function (Blueprint $table): void {
            $table->dropColumn('paused_after_on');
        });
    }
};
