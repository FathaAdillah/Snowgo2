<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared("CREATE TABLE provider_modes (
            key varchar(40) PRIMARY KEY CHECK (key IN ('payment','shipping')),
            value varchar(20) NOT NULL,
            revision int NOT NULL DEFAULT 0,
            CHECK ((key='payment' AND value IN ('manual','rajaongkir')) OR (key='shipping' AND value IN ('api_co_id','rajaongkir')))
        )");
        DB::table('provider_modes')->insert([
            ['key' => 'payment', 'value' => 'manual'],
            ['key' => 'shipping', 'value' => 'api_co_id'],
        ]);
    }

    public function down(): void
    {
        DB::unprepared("LOCK TABLE provider_modes IN ACCESS EXCLUSIVE MODE; DO $$ BEGIN IF EXISTS(SELECT FROM provider_modes WHERE revision>0) THEN RAISE EXCEPTION 'Cannot discard modified provider modes'; END IF; END $$; DROP TABLE provider_modes");
    }
};
