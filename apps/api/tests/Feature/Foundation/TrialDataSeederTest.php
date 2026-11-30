<?php

use Database\Seeders\TrialCatalogSeeder;
use Database\Seeders\TrialDataSeeder;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;

uses(DatabaseTruncation::class);

beforeEach(fn () => app()->detectEnvironment(fn () => 'production'));

$seed = fn () => test()->artisan('db:seed', ['--class' => TrialDataSeeder::class, '--force' => true]);

it('refuses trial data in production unless explicitly allowed', function () use ($seed) {
    config(['app.allow_trial_seed' => false]);

    expect(fn () => $seed()->run())->toThrow(RuntimeException::class, 'ALLOW_TRIAL_SEED');
    expect(DB::table('products')->count())->toBe(0)
        ->and(DB::table('roles')->count())->toBe(0);
});

it('seeds master data and a sellable catalog without duplicating rows', function () use ($seed) {
    config(['app.allow_trial_seed' => true]);
    $seed()->assertSuccessful();
    DB::table('products')->where('slug', 'tote-bag-snowgo')->update(['name' => 'Operator name']);
    DB::table('products')->where('slug', 'lumi-photocard-set')->update(['slug' => 'operator-photocard']);
    $seed()->assertSuccessful();

    expect(DB::table('products')->count())->toBe(count(TrialCatalogSeeder::PRODUCTS))
        ->and(DB::table('products')->where('slug', 'tote-bag-snowgo')->value('name'))->toBe('Operator name')
        ->and(DB::table('product_variants')->count())->toBe(14)
        ->and((int) DB::table('inventory_levels')->sum('available'))->toBe(231)
        ->and(DB::table('inventory_movements')->count())->toBe(11)
        ->and(DB::table('warehouses')->where('is_default', true)->count())->toBe(1)
        ->and(DB::table('shipping_rates')->count())->toBe(2)
        ->and(DB::table('preorder_campaign_variants')->count())->toBe(3)
        ->and(DB::table('bank_accounts')->where('active', true)->count())->toBe(1)
        ->and(DB::table('reason_codes')->where('domain', 'inventory')->count())->toBe(6)
        ->and(DB::table('roles')->where('name', 'super_admin')->exists())->toBeTrue();

    $this->getJson('/api/v1/products?per_page=50')->assertOk()->assertJsonCount(8, 'data');
    $this->getJson('/api/v1/products?method=RTS&per_page=50')->assertOk()->assertJsonCount(6, 'data');
    $this->getJson('/api/v1/products?method=PO&per_page=50')->assertOk()->assertJsonCount(2, 'data');
    $this->getJson('/api/v1/products/kaos-snowgo-logo')->assertOk();
});

it('leaves trial products untaxed when PPN11 is archived', function () use ($seed) {
    config(['app.allow_trial_seed' => true]);
    DB::table('tax_classes')->insert(['code' => 'PPN11', 'name' => 'PPN 11%', 'rate_bps' => 1100, 'active' => false]);
    $seed()->assertSuccessful();

    expect(DB::table('products')->whereNotNull('tax_class_id')->count())->toBe(0);
});
