<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE procurement_vendor_shipments ADD order_item_ids jsonb');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE procurement_vendor_shipments DROP COLUMN order_item_ids');
    }
};
