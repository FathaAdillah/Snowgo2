<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE komerce_destinations (
                region_id bigint PRIMARY KEY REFERENCES regions,
                destination_id varchar(32) NOT NULL CHECK(destination_id ~ '^[0-9]{1,32}$'),
                label varchar(255) NOT NULL,
                mapped_by bigint NOT NULL REFERENCES users,
                mapped_at timestamptz NOT NULL DEFAULT now(),
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now()
            );
            ALTER TABLE provider_freights
                DROP CONSTRAINT provider_freights_origin_code_fkey,
                DROP CONSTRAINT provider_freights_destination_code_fkey,
                ADD COLUMN provider varchar(16) NOT NULL DEFAULT 'API_CO_ID';
            ALTER TABLE provider_freights
                ALTER COLUMN origin_code TYPE varchar(32),
                ALTER COLUMN destination_code TYPE varchar(32);
            CREATE INDEX provider_freights_provider_lookup
                ON provider_freights(provider,origin_code,destination_code,weight_g,expires_at);
            ALTER TABLE shipments
                ADD COLUMN provider varchar(16) NOT NULL DEFAULT 'MANUAL',
                ADD COLUMN provider_order_no varchar(64) UNIQUE,
                ADD COLUMN provider_awb varchar(120),
                ADD COLUMN provider_order_state varchar(20) NOT NULL DEFAULT 'NONE'
                    CHECK(provider_order_state IN ('NONE','CREATING','CREATED','FAILED','UNCERTAIN','AWB_ISSUED','PICKED_UP'));
            UPDATE shipments s SET provider=f.provider FROM provider_freights f WHERE s.provider_freight_id=f.id;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP INDEX provider_freights_provider_lookup;
            ALTER TABLE provider_freights DROP COLUMN provider;
            ALTER TABLE provider_freights
                ALTER COLUMN origin_code TYPE varchar(12),
                ALTER COLUMN destination_code TYPE varchar(12);
            ALTER TABLE shipments DROP COLUMN provider_order_state, DROP COLUMN provider_awb, DROP COLUMN provider_order_no, DROP COLUMN provider;
            DROP TABLE komerce_destinations;
            SQL);
    }
};
