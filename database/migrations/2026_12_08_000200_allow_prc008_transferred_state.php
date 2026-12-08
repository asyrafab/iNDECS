<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Borang J replaces the PRC-008 follow-up: converted rows end as "dipindahkan" (the open-row unique index lists open states only). */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE perancang.pkm_amendment_followups DROP CONSTRAINT pkm_amendment_followups_state_check');
        DB::statement("ALTER TABLE perancang.pkm_amendment_followups ADD CONSTRAINT pkm_amendment_followups_state_check CHECK (state IN ('menunggu_mesyuarat', 'dalam_agenda', 'perlu_manual', 'disyorkan_tolak', 'dipatuhi', 'ditolak', 'diluluskan', 'dipindahkan'))");
    }

    public function down(): void
    {
        DB::table('perancang.pkm_amendment_followups')->where('state', 'dipindahkan')->update(['state' => 'dipatuhi']);
        DB::statement('ALTER TABLE perancang.pkm_amendment_followups DROP CONSTRAINT pkm_amendment_followups_state_check');
        DB::statement("ALTER TABLE perancang.pkm_amendment_followups ADD CONSTRAINT pkm_amendment_followups_state_check CHECK (state IN ('menunggu_mesyuarat', 'dalam_agenda', 'perlu_manual', 'disyorkan_tolak', 'dipatuhi', 'ditolak', 'diluluskan'))");
    }
};
