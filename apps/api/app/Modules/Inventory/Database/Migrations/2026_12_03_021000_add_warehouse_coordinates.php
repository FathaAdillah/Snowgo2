<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('warehouses', function (Blueprint $table) {
            $table->double('latitude')->nullable();
            $table->double('longitude')->nullable();
        });
        DB::statement('ALTER TABLE warehouses ADD CONSTRAINT warehouse_coordinates_valid CHECK (
            (latitude IS NULL AND longitude IS NULL) OR
            (latitude IS NOT NULL AND longitude IS NOT NULL AND latitude BETWEEN -90 AND 90 AND longitude BETWEEN -180 AND 180))');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE warehouses DROP CONSTRAINT warehouse_coordinates_valid');
        Schema::table('warehouses', fn (Blueprint $table) => $table->dropColumn(['latitude', 'longitude']));
    }
};
