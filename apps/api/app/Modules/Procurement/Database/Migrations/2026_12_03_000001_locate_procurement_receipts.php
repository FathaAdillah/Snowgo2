<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        // Historical receipts did not record the building. Leave them unknown.
        DB::statement('ALTER TABLE procurement_receipt_lines ADD warehouse_id bigint REFERENCES warehouses');
        DB::statement("INSERT INTO role_has_permissions(permission_id, role_id)
            SELECT p.id, r.id FROM permissions p JOIN roles r ON r.guard_name=p.guard_name
            WHERE r.name='warehouse' AND p.name='procurement.batch.receipt' AND p.guard_name='web' ON CONFLICT DO NOTHING");
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        if (DB::table('procurement_receipt_lines')->whereNotNull('warehouse_id')->exists()) {
            throw new RuntimeException('Cannot remove recorded warehouse receipts.');
        }
        DB::statement('ALTER TABLE procurement_receipt_lines DROP COLUMN warehouse_id');
    }
};
