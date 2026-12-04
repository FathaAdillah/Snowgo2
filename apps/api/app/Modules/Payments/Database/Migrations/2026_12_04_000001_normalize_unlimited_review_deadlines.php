<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Both UTC and the database session timezone must render a four-digit year.
        foreach (['payments' => 'expires_at', 'payment_hold_extensions' => 'expires_at',
            'stock_expiry_work' => 'due_at', 'stock_reservations' => 'expires_at', 'preorder_allocations' => 'expires_at'] as $table => $column) {
            DB::table($table)->where($column, '9999-12-31T23:59:59Z')->update([$column => '9999-12-31T00:00:00Z']);
        }
    }

    public function down(): void
    {
        // The normalized timestamp represents the same unlimited review policy.
    }
};
