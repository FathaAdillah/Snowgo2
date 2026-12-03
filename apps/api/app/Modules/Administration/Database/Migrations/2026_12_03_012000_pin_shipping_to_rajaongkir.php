<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('provider_modes')->where('key', 'shipping')->update(['value' => 'rajaongkir']);
        DB::statement("ALTER TABLE provider_modes ADD CONSTRAINT shipping_only_rajaongkir CHECK (key <> 'shipping' OR value = 'rajaongkir')");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE provider_modes DROP CONSTRAINT shipping_only_rajaongkir');
    }
};
