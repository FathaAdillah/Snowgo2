<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('reason_codes')->insertOrIgnore([
            'domain' => 'payments', 'code' => 'AMOUNT_MISMATCH', 'label' => 'Nominal tidak sesuai',
        ]);
        DB::unprepared(<<<'SQL'
            ALTER TABLE payments ALTER COLUMN bank_account_id DROP NOT NULL;
            ALTER TABLE payments ADD COLUMN channel varchar(32);
            ALTER TABLE payments ADD COLUMN provider_checked_at timestamptz;
            ALTER TABLE payments ADD CONSTRAINT payment_provider_destination CHECK (
                (provider = 'MANUAL' AND bank_account_id IS NOT NULL AND channel IS NULL)
                OR (provider = 'KOMERCE' AND bank_account_id IS NULL AND channel IS NOT NULL AND channel = upper(channel))
            );
            CREATE INDEX komerce_payment_poll_order ON payments(provider_checked_at NULLS FIRST, id)
                WHERE provider = 'KOMERCE' AND external_ref IS NOT NULL;
            ALTER TABLE payment_reconciliations ALTER COLUMN bank_account_id DROP NOT NULL;
            ALTER TABLE payment_reconciliations ALTER COLUMN handled_by DROP NOT NULL;
            ALTER TABLE payment_reconciliations ADD COLUMN provider varchar(24) NOT NULL DEFAULT 'MANUAL';
            ALTER TABLE payment_reconciliations ADD COLUMN provider_ref varchar(160);
            CREATE UNIQUE INDEX reconciliation_live_provider_ref
                ON payment_reconciliations(provider, provider_ref)
                WHERE provider <> 'MANUAL' AND status <> 'REJECTED';
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            LOCK TABLE payments, payment_reconciliations IN ACCESS EXCLUSIVE MODE;
            DO $$ BEGIN
                IF EXISTS (SELECT FROM payments WHERE provider <> 'MANUAL')
                    OR EXISTS (SELECT FROM payment_reconciliations WHERE provider <> 'MANUAL') THEN
                    RAISE EXCEPTION 'Cannot discard Komerce payment records';
                END IF;
            END $$;
            DROP INDEX reconciliation_live_provider_ref;
            DROP INDEX komerce_payment_poll_order;
            ALTER TABLE payment_reconciliations DROP COLUMN provider_ref, DROP COLUMN provider;
            ALTER TABLE payment_reconciliations ALTER COLUMN handled_by SET NOT NULL;
            ALTER TABLE payment_reconciliations ALTER COLUMN bank_account_id SET NOT NULL;
            ALTER TABLE payments DROP CONSTRAINT payment_provider_destination, DROP COLUMN channel, DROP COLUMN provider_checked_at;
            ALTER TABLE payments ALTER COLUMN bank_account_id SET NOT NULL;
            SQL);
    }
};
