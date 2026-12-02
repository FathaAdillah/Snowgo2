<?php

use App\Models\User;
use App\Modules\Cart\CustomerCart;
use App\Modules\Identity\Sessions\DeviceSessions;
use App\Modules\Procurement\BatchLifecycle;
use App\Support\Http\ApiProblem;
use Database\Seeders\PermissionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Concurrency;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Checkout\PreparesCheckout;

uses(DatabaseTruncation::class, PreparesCheckout::class);

beforeEach(function () {
    $this->prepareCheckout();
    $this->seed(PermissionSeeder::class);
    config(['sanctum.stateful' => ['localhost', 'admin.localhost'], 'auth.admin_url' => 'http://admin.localhost']);
    $this->staff = User::factory()->staff()->create(['two_factor_confirmed_at' => now()])->refresh();
    $this->staff->assignRole('order_staff');
    $this->actingAs($this->staff)->withHeader('Origin', 'http://admin.localhost')->withSession([DeviceSessions::SURFACE_KEY => 'STAFF',
        'staff.version' => $this->staff->staff_session_version, 'staff.seen' => now()->timestamp, 'staff.started' => now()->timestamp]);
    $this->api = '/api/v1/admin/procurement-batches';
    $this->postBatch = fn (string $path, array $body, ?string $key = null) => $this->postJson($this->api.$path, $body, ['Idempotency-Key' => $key ?? (string) Str::uuid()]);
    $this->campaign = DB::table('preorder_campaigns')->value('id');
    DB::table('preorder_campaigns')->update(['status' => 'IN_PROCUREMENT']);
    DB::table('preorder_campaign_variants')->update(['quota' => 10, 'confirmed_qty' => 4, 'max_qty' => 10]);
    DB::table('reason_codes')->insert(['domain' => 'procurement', 'code' => 'SHORT', 'label' => 'Kekurangan']);
    $this->newLine = function (int $qty, ?int $request = null, ?int $owner = null, string $invoiceStatus = 'PAID') {
        $ref = (string) Str::ulid();
        $order = DB::table('orders')->insertGetId(['number' => 'ORD-'.$ref, 'user_id' => $owner ?? User::factory()->create()->id,
            'selling_method' => $request ? 'REQUEST_ORDER' : 'PREORDER', 'request_order_id' => $request, 'campaign_id' => $request ? null : $this->campaign,
            'status' => 'CONFIRMED', 'payment_status' => 'PARTIALLY_PAID', 'payment_due_at' => now()->addDay()]);
        $line = DB::table('order_items')->insertGetId(['public_id' => $ref, 'order_id' => $order, 'qty' => $qty, 'sku_snapshot' => 'A1']);
        DB::table('invoices')->insert(['number' => 'INV-'.$ref, 'order_id' => $order, 'purpose' => 'DEPOSIT', 'source_ref' => 'checkout:initial', 'status' => $invoiceStatus,
            'subtotal_amount' => 10, 'tax_amount' => 0, 'shipping_amount' => 0, 'total_amount' => 10, 'due_at' => now()]);
        if (! $request) {
            DB::table('preorder_allocations')->insert(['order_item_id' => $line, 'campaign_variant_id' => DB::table('preorder_campaign_variants')->value('id'),
                'qty' => $qty, 'status' => 'CONFIRMED', 'expires_at' => now()]);
        }

        return $ref;
    };
    $this->assign = fn ($ref, int $qty) => ['campaign_number' => 'PO-1', 'items' => [['order_item_id' => $ref, 'qty' => $qty]]];
});

it('records independent buyer receipts, retries and final shortages without touching sellable stock', function () {
    $a = ($this->newLine)(3);
    $b = ($this->newLine)(1);
    $payload = ($this->assign)($a, 3);
    $payload['items'][] = ['order_item_id' => $b, 'qty' => 1];
    $number = ($this->postBatch)('', $payload, 'create')->assertCreated()->json('data.number');
    ($this->postBatch)('', $payload, 'create')->assertCreated()->assertJsonPath('data.number', $number);
    $this->getJson($this->api.'/eligible-items')->assertOk()->assertJsonCount(0, 'data');
    $stage = "/$number/stage-events";
    $receipt = "/$number/receipts";
    ($this->postBatch)($stage, ['stage' => 'SELLER_SHIPPED'])->assertConflict();
    ($this->postBatch)($stage, ['stage' => 'PURCHASED', 'eta_date' => '2027-01-02', 'note' => 'Supplier confirmed'])->assertOk()->assertJsonPath('data.status', 'IN_PROGRESS');
    ($this->postBatch)("/$number/closures", [])->assertConflict();
    $partial = ['items' => [['order_item_id' => $a, 'received_qty' => 2, 'failed_qty' => 0]]];
    foreach (['SELLER_SHIPPED', 'INTERNATIONAL_TRANSIT', 'AT_DESTINATION_WAREHOUSE'] as $step) {
        ($this->postBatch)($receipt, $partial)->assertConflict();
        ($this->postBatch)($stage, ['stage' => $step])->assertOk();
    }
    ($this->postBatch)($receipt, $partial, 'receive')->assertOk();
    ($this->postBatch)($receipt, $partial, 'receive')->assertOk();
    $this->assertDatabaseHas('order_items', ['public_id' => $a, 'received_qty' => 2, 'cancelled_qty' => 0]);
    $this->assertDatabaseHas('order_items', ['public_id' => $b, 'received_qty' => 0]);
    expect(DB::table('preorder_campaigns')->value('first_received_at'))->not->toBeNull();
    $fail = ['items' => [['order_item_id' => $a, 'received_qty' => 0, 'failed_qty' => 1], ['order_item_id' => $b, 'received_qty' => 0, 'failed_qty' => 2]]];
    ($this->postBatch)($receipt, $fail)->assertUnprocessable();
    ($this->postBatch)($receipt, $fail + ['reason_code' => 'SHORT'])->assertConflict();
    $this->assertDatabaseCount('procurement_receipt_lines', 1);
    $this->assertDatabaseCount('order_transition_holds', 0);
    $fail['items'][1]['failed_qty'] = 1;
    ($this->postBatch)($receipt, $fail + ['reason_code' => 'SHORT'], 'short')->assertOk();
    ($this->postBatch)($receipt, $fail + ['reason_code' => 'SHORT'], 'short')->assertOk();
    $this->assertDatabaseCount('order_transition_holds', 2);
    expect(DB::table('outbox_events')->where('event_type', 'SupplierShortageReviewRequested')->count())->toBe(2);
    $this->assertDatabaseHas('preorder_allocations', ['qty' => 3, 'failed_qty' => 1, 'status' => 'CONFIRMED']);
    $this->assertDatabaseHas('preorder_allocations', ['qty' => 1, 'failed_qty' => 1, 'status' => 'FAILED']);
    $this->assertDatabaseHas('preorder_campaign_variants', ['confirmed_qty' => 4]);
    $this->assertDatabaseCount('inventory_movements', 1);
    ($this->postBatch)("/$number/closures", [])->assertOk()->assertJsonPath('data.status', 'CLOSED')->assertJsonCount(6, 'data.stage_events');
    $this->getJson($this->api.'?status=CLOSED')->assertOk()->assertJsonPath('data.0.number', $number);
});

it('returns only unresolved assignments to the pool when cancelling a failed supplier attempt', function () {
    $id = ($this->newLine)(3);
    $payload = ($this->assign)($id, 3);
    $n = ($this->postBatch)('', $payload)->assertCreated()->json('data.number');
    foreach (['PURCHASED', 'SELLER_SHIPPED', 'AT_ORIGIN_WAREHOUSE', 'AT_DESTINATION_WAREHOUSE'] as $step) {
        ($this->postBatch)("/$n/stage-events", ['stage' => $step])->assertOk();
    }
    ($this->postBatch)("/$n/receipts", ['items' => [['order_item_id' => $id, 'received_qty' => 1, 'failed_qty' => 0]]])->assertOk();
    ($this->postBatch)("/$n/stage-events", ['stage' => 'FAILED'])->assertUnprocessable();
    ($this->postBatch)("/$n/stage-events", ['stage' => 'FAILED', 'note' => 'Supplier cancelled the remainder'])->assertOk();
    ($this->postBatch)("/$n/closures", [])->assertUnprocessable();
    ($this->postBatch)("/$n/closures", ['reason_code' => 'SHORT'])->assertOk()->assertJsonPath('data.closure_reason', 'SHORT');
    $this->getJson($this->api.'/eligible-items?number=PO-1')->assertOk()->assertJsonPath('data.0.available_qty', 2);
    ($this->postBatch)('', $payload)->assertConflict();
    ($this->postBatch)('', ($this->assign)($id, 2))->assertCreated();
    $this->assertDatabaseCount('order_transition_holds', 0);
});

it('permits a pristine rollback but preserves procurement evidence after first use', function () {
    $migration = require app_path('Modules/Procurement/Database/Migrations/2026_11_25_045423_create_procurement_batches.php');
    $extension = require app_path('Modules/Procurement/Database/Migrations/2026_12_02_000001_create_suppliers_and_vendor_shipments.php');
    DB::transaction(function () use ($migration, $extension) {
        $locations = require app_path('Modules/Procurement/Database/Migrations/2026_12_03_000001_locate_procurement_receipts.php');
        $locations->down();
        $extension->down();
        $migration->down();
        $migration->up();
        $extension->up();
        $locations->up();
    });
    $id = ($this->newLine)(1);
    $n = ($this->postBatch)('', ($this->assign)($id, 1))->assertCreated()->json('data.number');
    ($this->postBatch)("/$n/stage-events", ['stage' => 'PURCHASED'])->assertOk();
    ($this->postBatch)("/$n/receipts", ['reason_code' => 'SHORT', 'items' => [['order_item_id' => $id, 'received_qty' => 0, 'failed_qty' => 1]]])->assertOk();
    expect(fn () => DB::transaction(function () use ($migration, $extension) {
        $extension->down();
        $migration->down();
    }))->toThrow(QueryException::class, 'Cannot roll back recorded procurement batches');
    $this->assertDatabaseCount('procurement_receipt_lines', 1);
    $this->assertDatabaseCount('order_transition_holds', 1);
});

it('can cancel procurement after total final shortage without settling a paid order or inventing a receipt', function () {
    $first = ($this->newLine)(2);
    $second = ($this->newLine)(1);
    $payload = ($this->assign)($first, 2);
    $payload['items'][] = ['order_item_id' => $second, 'qty' => 1];
    $n = ($this->postBatch)('', $payload)->assertCreated()->json('data.number');
    ($this->postBatch)("/$n/stage-events", ['stage' => 'PURCHASED'])->assertOk();
    $cancel = '/api/v1/admin/preorder-campaigns/PO-1/actions/CANCEL';
    foreach ([$first, $second, $first] as $index => $ref) {
        $this->postJson($cancel, [], ['Idempotency-Key' => 'incomplete-'.$index])->assertConflict();
        ($this->postBatch)("/$n/receipts", ['reason_code' => 'SHORT', 'items' => [['order_item_id' => $ref, 'received_qty' => 0, 'failed_qty' => 1]]])->assertOk();
    }
    ($this->postBatch)("/$n/closures", ['reason_code' => 'SHORT'])->assertOk();
    $this->postJson($cancel, ['note' => 'Supplier could not fulfill any units'], ['Idempotency-Key' => 'total-shortage'])
        ->assertOk()->assertJsonPath('data.status', 'CANCELLED');
    $this->assertDatabaseHas('preorder_campaigns', ['status' => 'CANCELLED', 'first_received_at' => null]);
    expect(DB::table('orders')->where(['status' => 'CONFIRMED', 'payment_status' => 'PARTIALLY_PAID'])->count())->toBe(2);
    $this->assertDatabaseCount('order_transition_holds', 3);
    expect(DB::table('invoices')->where('status', 'PAID')->count())->toBe(2);
});

it('restricts request batches to paid items of one converted request and disallows mixed sources', function () {
    $owner = User::factory()->create()->id;
    $request = DB::table('request_orders')->insertGetId(['number' => 'REQ-1', 'user_id' => $owner, 'title' => 'Album', 'description' => 'A', 'status' => 'CONVERTED_TO_ORDER']);
    $ref = ($this->newLine)(1, $request, $owner, 'ISSUED');
    $po = ($this->newLine)(1);
    $items = [['order_item_id' => $ref, 'qty' => 1]];
    ($this->postBatch)('', ['request_number' => 'REQ-1', 'campaign_number' => 'PO-1', 'items' => $items])->assertUnprocessable();
    ($this->postBatch)('', ['request_number' => 'REQ-1', 'items' => [...$items, ['order_item_id' => $po, 'qty' => 1]]])->assertNotFound();
    ($this->postBatch)('', ['request_number' => 'REQ-1', 'items' => $items])->assertConflict();
    DB::table('invoices')->where('number', 'INV-'.$ref)->update(['status' => 'PAID']);
    $n = ($this->postBatch)('', ['request_number' => 'REQ-1', 'items' => $items])->assertCreated()->json('data.number');
    ($this->postBatch)("/$n/stage-events", ['stage' => 'PURCHASED'])->assertOk();
    ($this->postBatch)("/$n/receipts", ['reason_code' => 'SHORT', 'items' => [['order_item_id' => $ref, 'received_qty' => 0, 'failed_qty' => 1]]])
        ->assertOk()->assertJsonPath('data.stage', 'FAILED');
    $this->assertDatabaseHas('orders', ['number' => 'ORD-'.$ref, 'status' => 'CONFIRMED']);
    $this->assertDatabaseHas('preorder_campaigns', ['first_received_at' => null]);
});

it('enforces read, manage and individual grants independently on every procurement action', function () {
    $this->staff->syncRoles([]);
    $this->getJson($this->api)->assertForbidden();
    $this->staff->assignRole('warehouse');
    $this->getJson($this->api)->assertOk();
    $this->getJson($this->api.'/eligible-items')->assertForbidden();
    $this->staff->givePermissionTo('procurement.batch.manage');
    foreach (['', '/BAT-1/stage-events', '/BAT-1/closures'] as $path) {
        ($this->postBatch)($path, [])->assertForbidden();
    }
    $this->staff->givePermissionTo('procurement.batch.create');
    $this->getJson($this->api.'/eligible-items')->assertOk();
    $id = ($this->newLine)(1);
    $data = ($this->assign)($id, 1);
    ($this->postBatch)('', $data, 'mine')->assertCreated();
    $this->staff->revokePermissionTo('procurement.batch.create');
    ($this->postBatch)('', $data, 'mine')->assertForbidden();
});

it('rejects unconfirmed units, unknown fields, and reads from a customer session', function () {
    $id = ($this->newLine)(1);
    $data = ($this->assign)($id, 1);
    ($this->postBatch)('', $data + ['status' => 'CLOSED'])->assertUnprocessable();
    $invalid = $data;
    $invalid['items'][0]['received_qty'] = 1;
    ($this->postBatch)('', $invalid)->assertUnprocessable();
    DB::table('preorder_campaigns')->update(['status' => 'CLOSED']);
    ($this->postBatch)('', $data)->assertConflict();
    DB::table('preorder_campaigns')->update(['status' => 'IN_PROCUREMENT']);
    DB::table('preorder_allocations')->update(['status' => 'RESERVED']);
    ($this->postBatch)('', $data)->assertConflict();
    $this->getJson($this->api.'/eligible-items')->assertOk()->assertJsonCount(0, 'data');
    $this->actingAs($this->buyer)->withSession([DeviceSessions::SURFACE_KEY => 'CUSTOMER']);
    $this->getJson($this->api)->assertForbidden();
    ($this->postBatch)('', $data)->assertForbidden();
    $this->assertDatabaseCount('procurement_batches', 0);
});

function procurementWorker(array $data, int $actor, string $barrier): Closure
{
    return static function () use ($data, $actor, $barrier) {
        if (DB::connection()->getDatabaseName() !== 'snowego_test') {
            throw new LogicException('Expected disposable test database.');
        }
        touch($barrier.'/'.getmypid());
        $deadline = microtime(true) + 30;
        while (count(glob($barrier.'/*')) < 2) {
            if (microtime(true) > $deadline) {
                throw new RuntimeException('Procurement workers did not reach the barrier.');
            }
            usleep(20000);
        }
        try {
            DB::transaction(fn () => app(BatchLifecycle::class)->create($data, $actor));

            return 'OK';
        } catch (ApiProblem $e) {
            return $e->errorCode;
        }
    };
}

it('assigns the last unit to only one of two independent database transactions', function () {
    $data = ($this->assign)(($this->newLine)(1), 1);
    $barrier = sys_get_temp_dir().'/procurement-'.Str::uuid();
    mkdir($barrier, 0700);
    try {
        $worker = procurementWorker($data, $this->staff->id, $barrier);
        $outcomes = Concurrency::driver('process')->run([$worker, $worker]);
    } finally {
        foreach (glob($barrier.'/*') as $flag) {
            unlink($flag);
        }
        rmdir($barrier);
    }
    expect($outcomes)->toContain('OK', 'QUANTITY_CONFLICT');
    $this->assertDatabaseCount('procurement_batches', 1);
    $this->assertDatabaseCount('procurement_batch_items', 1);
});

it('requires a finance decision for each shortage and releases only its own hold on replay', function () {
    $line = ($this->newLine)(2);
    $batch = ($this->postBatch)('', ($this->assign)($line, 2))->assertCreated()->json('data.number');
    foreach (['PURCHASED', 'SELLER_SHIPPED', 'AT_ORIGIN_WAREHOUSE', 'AT_DESTINATION_WAREHOUSE'] as $step) {
        ($this->postBatch)("/$batch/stage-events", ['stage' => $step])->assertOk();
    }
    ($this->postBatch)("/$batch/receipts", ['reason_code' => 'SHORT', 'items' => [['order_item_id' => $line, 'received_qty' => 1, 'failed_qty' => 1]]])->assertOk();
    $base = '/api/v1/admin/refunds/supplier-shortages';
    $this->getJson($base)->assertForbidden();
    $this->staff->assignRole('finance');
    $this->withSession(['staff.step_up' => now()->timestamp]);
    $receipt = $this->getJson($base)->assertOk()->assertJsonPath('data.0.failed_qty', 1)->json('data.0.id');
    DB::table('reason_codes')->insert(['domain' => 'refunds', 'code' => 'NOCAP', 'label' => 'No captured funds']);
    $hold = DB::table('order_transition_holds')->sole();
    DB::table('order_transition_holds')->insert(['order_id' => $hold->order_id, 'kind' => 'DISPUTE', 'source_ref' => 'other-case']);
    $this->postJson("$base/$receipt/refunds", ['reason_code' => 'NOCAP', 'requested_amount' => 1], ['Idempotency-Key' => 'uncaptured'])->assertConflict();
    foreach ([1, 2] as $_) {
        $this->postJson("$base/$receipt/dismissals", ['reason_code' => 'NOCAP'], ['Idempotency-Key' => 'shortage-decision'])->assertOk();
    }
    $this->getJson($base)->assertOk()->assertJsonCount(0, 'data');
    expect(DB::table('order_transition_holds')->sole()->source_ref)->toBe('other-case')
        ->and(DB::table('outbox_events')->where('event_type', 'SupplierShortageReviewed')->count())->toBe(1);
});

it('manages supplier masters, links them to batches and edits vendor details while open', function () {
    $supplier = $this->postJson('/api/v1/admin/suppliers', ['code' => 'Ktown', 'name' => 'Ktown Korea', 'country_code' => 'kr', 'active' => true],
        ['Idempotency-Key' => 'sup-1'])->assertOk()->json('data');
    expect($supplier['code'])->toBe('KTOWN')->and($supplier['country_code'])->toBe('KR');
    $this->postJson('/api/v1/admin/suppliers', ['code' => 'KTOWN', 'name' => 'Dupe', 'active' => true], ['Idempotency-Key' => 'sup-2'])->assertConflict();
    $this->patchJson('/api/v1/admin/suppliers/'.$supplier['id'], ['contact_name' => 'Min'], ['Idempotency-Key' => 'sup-3'])
        ->assertOk()->assertJsonPath('data.contact_name', 'Min');
    $this->getJson('/api/v1/admin/suppliers?q=ktown')->assertOk()->assertJsonCount(1, 'data');

    $ref = ($this->newLine)(2);
    $number = ($this->postBatch)('', ($this->assign)($ref, 2) + ['supplier_id' => $supplier['id'], 'supplier_ref' => 'PO-VND-9'])->assertCreated()->json('data.number');
    $this->getJson($this->api.'/'.$number)->assertOk()->assertJsonPath('data.supplier_name', 'Ktown Korea')->assertJsonPath('data.supplier_ref', 'PO-VND-9');
    $this->patchJson($this->api.'/'.$number, ['supplier_ref' => 'PO-VND-10', 'notes' => 'Restock'], ['Idempotency-Key' => 'bup'])
        ->assertOk()->assertJsonPath('data.supplier_ref', 'PO-VND-10');
    ($this->postBatch)("/$number/closures", ['reason_code' => 'SHORT'])->assertOk();
    $this->patchJson($this->api.'/'.$number, ['supplier_ref' => 'LATE'], ['Idempotency-Key' => 'bup2'])->assertConflict();
});

it('tracks many vendor shipments per batch with optimistic locking and a cross-batch recap', function () {
    $supplier = $this->postJson('/api/v1/admin/suppliers', ['code' => 'VND', 'name' => 'Vendor', 'active' => true], ['Idempotency-Key' => 'sup-v'])->json('data');
    $ref = ($this->newLine)(1);
    $number = ($this->postBatch)('', ($this->assign)($ref, 1) + ['supplier_id' => $supplier['id']])->assertCreated()->json('data.number');
    $create = fn (array $body, string $key) => $this->postJson($this->api."/$number/vendor-shipments", $body, ['Idempotency-Key' => $key]);
    $one = $create(['courier_name' => 'DHL', 'tracking_number' => 'T-1', 'status' => 'SHIPPED', 'shipped_on' => '2026-12-01'], 'vs-1')
        ->assertCreated()->json('data');
    $create(['courier_name' => 'EMS', 'tracking_number' => 'T-2', 'status' => 'IN_TRANSIT', 'shipped_on' => '2026-12-02'], 'vs-2')->assertCreated();
    $this->getJson($this->api.'/'.$number)->assertOk()->assertJsonPath('data.stage', 'PURCHASED')->assertJsonCount(2, 'data.stage_events');
    foreach (['SELLER_SHIPPED', 'AT_ORIGIN_WAREHOUSE', 'AT_DESTINATION_WAREHOUSE'] as $stage) {
        ($this->postBatch)("/$number/stage-events", compact('stage'))->assertOk();
    }
    $this->staff->syncRoles(['warehouse']);
    ($this->postBatch)("/$number/stage-events", ['stage' => 'RECEIVED'])->assertForbidden();
    $receipt = ['items' => [['order_item_id' => $ref, 'received_qty' => 1, 'failed_qty' => 0]]];
    ($this->postBatch)("/$number/receipts", $receipt, 'checked')->assertOk()->assertJsonPath('data.stage', 'RECEIVED');
    ($this->postBatch)("/$number/receipts", $receipt, 'checked')->assertOk();
    $this->getJson('/api/v1/admin/procurement-stock')->assertOk()->assertJsonPath('data.0.warehouse_name', 'JKT')->assertJsonPath('data.0.on_hand', 1);
    $this->staff->syncRoles(['order_staff']);
    $create(['courier_name' => 'DHL', 'tracking_number' => 'T-1', 'status' => 'SHIPPED', 'shipped_on' => '2026-12-01'], 'vs-3')->assertConflict();
    $this->getJson($this->api.'/'.$number)->assertOk()->assertJsonCount(2, 'data.vendor_shipments');
    $this->patchJson('/api/v1/admin/procurement-vendor-shipments/'.$one['id'], ['status' => 'PROBLEM', 'version' => 9], ['Idempotency-Key' => 'vs-4'])
        ->assertConflict()->assertJsonPath('code', 'STALE_VERSION');
    $this->patchJson('/api/v1/admin/procurement-vendor-shipments/'.$one['id'], ['status' => 'ARRIVED_IN_INDONESIA', 'note' => 'Bea cukai', 'version' => $one['version']], ['Idempotency-Key' => 'vs-5'])
        ->assertOk()->assertJsonPath('data.version', 2);
    $this->getJson('/api/v1/admin/procurement-vendor-shipments?supplier_id='.$supplier['id'])->assertOk()->assertJsonCount(2, 'data');
    $this->getJson('/api/v1/admin/procurement-vendor-shipments?status=IN_TRANSIT')->assertOk()->assertJsonCount(1, 'data');
    $this->getJson('/api/v1/admin/procurement-vendor-shipments?q=T-1')->assertOk()->assertJsonPath('data.0.batch_number', $number)
        ->assertJsonPath('data.0.supplier_name', 'Vendor');
});

it('archives a private receipt against its vendor parcel and never exposes it to buyers', function () {
    Storage::fake('private');
    $this->staff->givePermissionTo(['foundation.file.create', 'foundation.file.view', 'foundation.file.download']);
    $batch = ($this->postBatch)('', ($this->assign)(($this->newLine)(1), 1))->assertCreated()->json('data.number');
    $parcel = ($this->postBatch)("/$batch/vendor-shipments", ['courier_name' => 'EMS', 'tracking_number' => 'TEST-ARCHIVE', 'status' => 'SHIPPED', 'shipped_on' => today()->toDateString()])->assertCreated()->json('data.id');
    $file = UploadedFile::fake()->createWithContent('resi.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+tbnkAAAAASUVORK5CYII='));
    $response = $this->post('/api/v1/admin/files', ['owner_type' => 'vendor_shipment', 'owner_ref' => (string) $parcel, 'collection' => 'vendor_receipt', 'file' => $file],
        ['Accept' => 'application/json', 'Idempotency-Key' => 'archive'])->assertAccepted()->assertJsonPath('data.status', 'QUARANTINED');
    $id = $response->json('data.id');
    $this->getJson("/api/v1/admin/procurement-vendor-shipments/$parcel/archive")->assertOk()->assertJsonPath('data.0.label', 'resi.png');
    $this->getJson("/api/v1/admin/files/$id/download")->assertConflict();
    ($this->login)($this->buyer);
    $this->getJson("/api/v1/files/$id/download")->assertNotFound();
});

it('derives customer sourcing milestones from batch stages without exposing vendor internals', function () {
    $asStaff = fn () => $this->actingAs($this->staff)->withHeader('Origin', 'http://admin.localhost')->withSession([DeviceSessions::SURFACE_KEY => 'STAFF',
        'staff.version' => $this->staff->staff_session_version, 'staff.seen' => now()->timestamp, 'staff.started' => now()->timestamp]);
    $ref = ($this->newLine)(2, owner: $this->buyer->id);
    $number = ($this->postBatch)('', ($this->assign)($ref, 2))->assertCreated()->json('data.number');
    ($this->login)($this->buyer);
    $url = '/api/v1/orders/ORD-'.$ref;
    $milestones = fn () => collect($this->getJson($url)->assertOk()->json('data.sourcing.0.milestones'))->keyBy('key');
    expect($milestones()['ORDERED']['reached_at'])->toBeNull();
    $asStaff();
    ($this->postBatch)("/$number/stage-events", ['stage' => 'PURCHASED'])->assertOk();
    ($this->login)($this->buyer);
    $m = $milestones();
    expect($m['ORDERED']['reached_at'])->not->toBeNull()->and($m['ARRIVED_IN_INDONESIA']['reached_at'])->toBeNull();
    $this->getJson($url)->assertOk()->assertJsonMissing(['courier_name', 'supplier_name', 'PENDING_PURCHASE']);
    // A jump straight to RECEIVED implies every earlier milestone at the same instant.
    $asStaff();
    $ref2 = ($this->newLine)(1, owner: $this->buyer->id);
    $n2 = ($this->postBatch)('', ($this->assign)($ref2, 1))->assertCreated()->json('data.number');
    foreach (['PURCHASED', 'SELLER_SHIPPED', 'INTERNATIONAL_TRANSIT', 'AT_DESTINATION_WAREHOUSE'] as $step) {
        ($this->postBatch)("/$n2/stage-events", ['stage' => $step])->assertOk();
    }
    ($this->postBatch)("/$n2/receipts", ['items' => [['order_item_id' => $ref2, 'received_qty' => 1, 'failed_qty' => 0]]])->assertOk();
    ($this->login)($this->buyer);
    $m2 = collect($this->getJson('/api/v1/orders/ORD-'.$ref2)->assertOk()->json('data.sourcing.0.milestones'))->keyBy('key');
    expect($m2['ORDERED']['reached_at'])->not->toBeNull()->and($m2['AT_WAREHOUSE']['reached_at'])->not->toBeNull();
    // Cancelled batches do not count.
    $asStaff();
    $ref3 = ($this->newLine)(1, owner: $this->buyer->id);
    $n3 = ($this->postBatch)('', ($this->assign)($ref3, 1))->assertCreated()->json('data.number');
    ($this->postBatch)("/$n3/stage-events", ['stage' => 'PURCHASED'])->assertOk();
    ($this->postBatch)("/$n3/stage-events", ['stage' => 'FAILED', 'note' => 'Vendor cancelled the order'])->assertOk();
    ($this->postBatch)("/$n3/closures", ['reason_code' => 'SHORT'])->assertOk()->assertJsonPath('data.status', 'CANCELLED');
    ($this->login)($this->buyer);
    expect(collect($this->getJson('/api/v1/orders/ORD-'.$ref3)->assertOk()->json('data.sourcing.0.milestones'))->keyBy('key')['ORDERED']['reached_at'])->toBeNull();
    // Other customers still get 404.
    ($this->login)(User::factory()->create());
    $this->getJson($url)->assertNotFound();
});

it('returns an empty sourcing list for ready-to-ship orders', function () {
    ($this->login)($this->buyer);
    app(CustomerCart::class)->set($this->buyer->id, $this->rts);
    [$intent] = ($this->finalQuote)($this->body);
    $number = ($this->confirm)($intent)->assertCreated()->json('data.order_numbers.0');
    $this->getJson('/api/v1/orders/'.$number)->assertOk()->assertJsonPath('data.sourcing', []);
});
