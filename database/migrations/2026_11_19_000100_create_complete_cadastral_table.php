<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('
            CREATE TABLE IF NOT EXISTS core.complete_cadastral (
                fid serial PRIMARY KEY,
                geom geometry(MultiPolygon, 4326),
                negeri varchar(10),
                daerah varchar(10),
                mukim varchar(10),
                seksyen varchar(10),
                lot varchar(30),
                upi varchar(30),
                area double precision,
                parlimen varchar(255),
                dun varchar(255),
                objectid integer,
                shape_leng double precision,
                objectid_1 integer,
                globalid varchar(64),
                source_year integer,
                source_fid integer,
                source_index integer,
                merge_status varchar(100),
                shape_length double precision,
                shape_area double precision,
                norm_daerah varchar(2),
                norm_mukim varchar(2),
                norm_seksyen varchar(3),
                norm_lot varchar(20)
            )
        ');

        DB::statement('CREATE INDEX IF NOT EXISTS cc_norm_lot_dms_idx ON core.complete_cadastral (norm_lot, norm_daerah, norm_mukim, norm_seksyen)');
        DB::statement('CREATE INDEX IF NOT EXISTS cc_norm_lot_d_idx ON core.complete_cadastral (norm_lot, norm_daerah)');
        DB::statement('CREATE INDEX IF NOT EXISTS cc_geom_gist_idx ON core.complete_cadastral USING GIST (geom)');
    }

    public function down(): void
    {
        DB::statement('DROP TABLE IF EXISTS core.complete_cadastral');
    }
};
