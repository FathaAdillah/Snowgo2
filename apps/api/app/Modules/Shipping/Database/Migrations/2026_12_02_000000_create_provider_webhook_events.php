<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE provider_webhook_events (
                id bigserial PRIMARY KEY,
                provider varchar(16) NOT NULL,
                event_key char(64) NOT NULL,
                payload jsonb NOT NULL,
                received_at timestamptz NOT NULL DEFAULT now(),
                processed_at timestamptz,
                error text,
                UNIQUE(provider,event_key)
            );
            CREATE INDEX provider_webhook_events_pending ON provider_webhook_events(provider,received_at)
                WHERE processed_at IS NULL;
            SQL);
    }

    public function down(): void
    {
        DB::statement('DROP TABLE provider_webhook_events');
    }
};
