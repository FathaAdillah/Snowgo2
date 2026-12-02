<?php

use Database\Seeders\OperationalDefaultsSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('settings')->where('key', 'payment.verification_hold_hours')->update(['minimum' => 0, 'maximum' => 720]);
        DB::table('settings')->where(['key' => 'payment.verification_hold_hours', 'revision' => 0])->update(['value' => 0]);
        (new OperationalDefaultsSeeder)->run();
    }

    public function down(): void
    {
        DB::table('settings')->whereIn('key', ['payment.late_review_days', 'orders.dispatch_sla_hours'])->where('revision', 0)->delete();
        DB::table('settings')->where(['key' => 'payment.verification_hold_hours', 'revision' => 0])->update(['value' => 24]);
        DB::table('settings')->where('key', 'payment.verification_hold_hours')->whereBetween('value', [1, 48])->update(['minimum' => 1, 'maximum' => 48]);
    }
};
