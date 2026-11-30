<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * Master data and a sample catalog for staging or trial stores. Rows are only inserted when missing,
 * so re-running never overwrites operator edits. Production databases require ALLOW_TRIAL_SEED=true.
 */
final class TrialDataSeeder extends Seeder
{
    public function run(): void
    {
        self::guard();
        $this->call([PermissionSeeder::class, TrialMasterDataSeeder::class, TrialCatalogSeeder::class]);
    }

    public static function guard(): void
    {
        if (app()->isProduction() && ! config('app.allow_trial_seed')) {
            throw new RuntimeException('Trial data is blocked in production. Set ALLOW_TRIAL_SEED=true only on a staging or trial database.');
        }
    }
}
