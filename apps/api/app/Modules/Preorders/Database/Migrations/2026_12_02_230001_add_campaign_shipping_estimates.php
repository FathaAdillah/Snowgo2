<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE preorder_campaigns ADD transport_estimate varchar(120), ADD import_estimate varchar(120)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE preorder_campaigns DROP transport_estimate, DROP import_estimate');
    }
};
