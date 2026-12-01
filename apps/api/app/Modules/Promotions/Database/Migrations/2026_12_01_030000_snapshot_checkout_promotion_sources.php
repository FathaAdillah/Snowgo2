<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE coupons ADD CONSTRAINT coupons_promotion_pair UNIQUE (id,promotion_id);
            ALTER TABLE order_items ADD promotion_id bigint REFERENCES promotions, ADD coupon_id bigint,
                ADD FOREIGN KEY (coupon_id,promotion_id) REFERENCES coupons(id,promotion_id),
                ADD CHECK (coupon_id IS NULL OR (promotion_id IS NOT NULL AND discount_amount>0)),
                ADD CHECK (promotion_id IS NULL OR (public_id IS NOT NULL AND unit_amount IS NOT NULL AND discount_amount<=unit_amount*qty));
            CREATE INDEX order_items_coupon_orders ON order_items(coupon_id,order_id) WHERE coupon_id IS NOT NULL;
            CREATE TRIGGER order_item_promotion_source BEFORE UPDATE OF promotion_id,coupon_id ON order_items
                FOR EACH ROW EXECUTE FUNCTION reject_foundation_rewrite();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            LOCK TABLE order_items IN ACCESS EXCLUSIVE MODE;
            DO $$ BEGIN IF EXISTS(SELECT FROM order_items WHERE promotion_id IS NOT NULL) THEN RAISE EXCEPTION 'Cannot discard applied promotions'; END IF; END $$;
            DROP TRIGGER order_item_promotion_source ON order_items;
            ALTER TABLE order_items DROP coupon_id,DROP promotion_id;
            ALTER TABLE coupons DROP CONSTRAINT coupons_promotion_pair;
            SQL);
    }
};
