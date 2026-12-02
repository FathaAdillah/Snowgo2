<?php

use Database\Seeders\OperationalDefaultsSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        (new OperationalDefaultsSeeder)->run();
    }

    public function down(): void
    {
        DB::table('settings')->whereIn('key', ['payment.verification_unlimited', 'payment.late_review_days', 'orders.dispatch_sla_hours'])->where('revision', 0)->delete();
    }
};
