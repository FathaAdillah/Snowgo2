<?php

use App\Models\User;
use App\Modules\Foundation\Files\FileProblem;
use App\Modules\Foundation\Files\MalwareScanner;
use App\Modules\Foundation\Outbox\ConsumeEvent;
use App\Modules\Identity\Sessions\DeviceSessions;
use App\Modules\Reporting\FinanceReport;
use Database\Seeders\TrialDataSeeder;
use Database\Seeders\TrialOperationsSeeder;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

uses(DatabaseTruncation::class);

it('runs the guarded staging rehearsal once and populates the live reporting queries', function () {
    app()->detectEnvironment(fn () => 'production');
    config(['app.allow_trial_seed' => false]);
    $seed = fn () => $this->artisan('db:seed', ['--class' => TrialOperationsSeeder::class, '--force' => true])->run();
    expect($seed)->toThrow(RuntimeException::class, 'ALLOW_TRIAL_SEED');
    expect(DB::table('users')->count())->toBe(0);
    Storage::fake('private');
    $public = Storage::fake('catalog');
    $this->mock(MalwareScanner::class)->shouldReceive('clean')->andReturn(true);
    config(['app.allow_trial_seed' => true]);
    $seed();
    $seed();
    $report = FinanceReport::dashboard(now()->subDays(13)->startOfDay()->toISOString(), now()->addDay()->startOfDay()->toISOString(), null);
    expect($report['orders_count'])->toBe(6)
        ->and(array_column($report['by_method'], 'orders_count'))->toBe([4, 1, 1])
        ->and($report['net_amount'])->toBeGreaterThan(0)
        ->and($report['refund_amount'])->toBe(5000)
        ->and(array_sum(array_column($report['trend'], 'amount')))->toBe($report['paid_amount'])
        ->and($report['pending_payments'])->toBe(1)
        ->and($report['open_refunds'])->toBe(1)
        ->and($report['open_returns'])->toBe(1)
        ->and($report['shipment_failures'])->toBe(1)
        ->and($report['low_stock_count'])->toBeGreaterThan(0)
        ->and(DB::table('procurement_batches')->where('status', 'CLOSED')->count())->toBe(2)
        ->and(DB::table('procurement_vendor_shipments as vs')->join('procurement_batches as b', 'b.id', '=', 'vs.batch_id')
            ->join('suppliers as s', 's.id', '=', 'b.supplier_id')->where('s.code', 'TRIAL-AURORA-KR')->count())->toBe(2)
        ->and(DB::table('preorder_campaigns')->where('slug', 'trial-preorder-selesai')->value('status'))->toBe('COMPLETED')
        ->and(DB::table('preorder_campaigns')->where('slug', 'trial-preorder')->value('status'))->toBe('OPEN')
        ->and(DB::table('preorder_allocations')->value('status'))->toBe('FULFILLED')
        ->and(DB::table('orders')->where('status', 'COMPLETED')->count())->toBe(4)
        ->and(DB::table('returns')->where('status', 'RESOLVED')->count())->toBe(1)
        ->and(DB::table('payment_reconciliations')->where('status', 'OPEN')->count())->toBe(1)
        ->and(DB::table('product_media')->count())->toBe(8)
        ->and(DB::table('event_consumptions')->whereIn('handler', ['invoicing.mail', 'notifications.inbox'])->count())->toBe(0);
    foreach (DB::table('event_consumptions')->where('handler', 'catalog.publish-media')->pluck('id') as $id) {
        (new ConsumeEvent($id))->handle();
    }
    $cards = $this->getJson('/api/v1/products?per_page=8')->assertOk()->assertJsonCount(8, 'data')->json('data');
    expect(array_filter(array_column($cards, 'cover_url')))->toHaveCount(8)
        ->and($public->allFiles())->toHaveCount(8);
    $this->getJson('/api/v1/products/tote-bag-snowgo')->assertOk()->assertJsonCount(1, 'data.media')->assertJsonFragment(['sku' => 'TRIAL-TOTE']);
    config(['sanctum.stateful' => ['admin.localhost'], 'auth.admin_url' => 'http://admin.localhost']);
    $actor = User::factory()->staff()->create(['two_factor_confirmed_at' => now()])->refresh();
    $this->actingAs($actor)->withHeader('Origin', 'http://admin.localhost')->withSession([
        DeviceSessions::SURFACE_KEY => 'STAFF', 'staff.version' => $actor->staff_session_version,
        'staff.seen' => now()->timestamp, 'staff.started' => now()->timestamp,
    ]);
    $this->getJson('/api/v1/admin/products')->assertForbidden();
    $actor->assignRole('super_admin');
    $this->getJson('/api/v1/admin/dashboard')->assertOk()->assertJsonPath('data.net_amount', $report['net_amount']);
    $day = now('Asia/Jakarta')->toDateString();
    $this->getJson("/api/v1/admin/transaction-reports?from=$day&to=$day")->assertOk()->assertJsonFragment(['kind' => 'REFUND']);
    foreach (['products', 'variants', 'categories', 'brands', 'collections', 'tags', 'attributes', 'attribute-values',
        'product-media', 'preorder-campaigns', 'customers', 'regions', 'units', 'tax-classes', 'reason-codes',
        'orders', 'invoices', 'shipments', 'payments', 'payment-reconciliations', 'bank-accounts', 'refunds', 'returns',
        'request-orders', 'procurement-batches', 'warehouses', 'stock-levels', 'stock-reservations', 'stock-movements', 'stock-adjustments'] as $path) {
        $this->getJson("/api/v1/admin/$path")->assertOk()->assertJsonStructure(['data' => [0 => []]]);
    }
});

it('leaves an existing order database untouched', function () {
    DB::table('orders')->insert(['number' => 'ORD-EXISTING', 'user_id' => User::factory()->create()->id, 'selling_method' => 'READY_TO_SHIP', 'payment_due_at' => now()->addHour()]);
    expect(fn () => $this->seed(TrialOperationsSeeder::class))->toThrow(RuntimeException::class, 'no existing orders');
    expect(DB::table('orders')->count())->toBe(1)
        ->and(DB::table('products')->count())->toBe(0);
});

it('removes only its generated objects if scanning fails midway', function () {
    $disk = Storage::fake('private');
    $disk->put('existing', 'keep');
    $this->mock(MalwareScanner::class)->shouldReceive('clean')->twice()->andReturn(true, false);
    expect(fn () => $this->seed(TrialOperationsSeeder::class))->toThrow(FileProblem::class);
    expect($disk->allFiles())->toBe(['existing'])
        ->and(DB::table('stored_files')->count())->toBe(0)
        ->and(DB::table('products')->count())->toBe(0);
});

it('rolls back operational fixtures when an existing catalog conflicts', function () {
    $this->seed(TrialDataSeeder::class);
    DB::table('products')->where('slug', 'tote-bag-snowgo')->update(['slug' => 'operator-tote']);
    expect(fn () => $this->seed(TrialOperationsSeeder::class))->toThrow(RuntimeException::class, 'TRIAL-TOTE');
    expect(DB::table('users')->count())->toBe(0)
        ->and(DB::table('orders')->count())->toBe(0)
        ->and(DB::table('products')->where('slug', 'operator-tote')->exists())->toBeTrue();
});
