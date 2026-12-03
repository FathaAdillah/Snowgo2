<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE addresses ALTER district_id DROP NOT NULL, ADD destination jsonb,
            ADD CONSTRAINT addresses_destination_check CHECK (district_id IS NOT NULL OR (destination IS NOT NULL AND destination->>'scope' IS NOT DISTINCT FROM 'international'))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE addresses ALTER district_id SET NOT NULL, DROP CONSTRAINT addresses_destination_check, DROP destination');
    }
};
