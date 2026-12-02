<?php

namespace Database\Seeders;

use App\Modules\Foundation\Audit\Journal;
use App\Modules\Foundation\Audit\Subject;
use App\Modules\Notifications\RecordNotification;
use Database\Seeders\Trial\TrialSales;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

final class TrialCheckerSeeder extends Seeder
{
    public function run(): void
    {
        abort_unless(app()->environment('local', 'testing'), 403);
        $this->call(TrialOperationsSeeder::class);
        $original = config()->getMany(['services.api_co_id.key', 'outbox.handlers']);
        try {
            config(['services.api_co_id.key' => null, 'outbox.handlers' => array_map(
                fn ($handlers) => array_diff($handlers, [RecordNotification::class]), $original['outbox.handlers'])]);
            DB::transaction(function () {
                DB::select("select pg_advisory_xact_lock(hashtextextended('trial-checker-v1', 0))");
                if (DB::table('audit_logs')->where('action', 'TrialCheckerFiveSeeded')->exists()) {
                    return;
                }
                $buyer = DB::table('users')->where('email', 'trial-buyer@snowgo.invalid')->whereNotNull('disabled_at')->soleValue('id');
                $actor = DB::table('users')->where('email', 'trial-operator@snowgo.invalid')->whereNotNull('disabled_at')->soleValue('id');
                $address = DB::table('addresses')->where('user_id', $buyer)->whereNull('deleted_at')->where('is_default', true)->soleValue('public_id');
                $warehouse = DB::table('warehouses')->where(['is_default' => true, 'active' => true])->soleValue('id');
                $sales = new TrialSales($buyer, $actor, $address, $warehouse);
                if (! DB::table('audit_logs')->where('action', 'TrialCheckerSeeded')->exists()) {
                    $sales->procureRequest(awaitChecker: true);
                    app(Journal::class)->audit('TrialCheckerSeeded', Subject::User, $buyer, null);
                }
                $sales->procureRequest(awaitChecker: true, atWarehouse: true);
                app(Journal::class)->audit('TrialCheckerFiveSeeded', Subject::User, $buyer, null);
            });
        } finally {
            config($original);
        }
    }
}
