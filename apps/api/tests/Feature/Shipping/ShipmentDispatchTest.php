<?php

use App\Models\User;
use App\Modules\Cart\CustomerCart;
use App\Modules\Identity\Sessions\DeviceSessions;
use App\Modules\Inventory\StockReservations;
use App\Modules\Invoicing\InitialInvoices;
use App\Modules\Orders\CheckoutOrders;
use App\Modules\Orders\CompleteDeliveredOrders;
use App\Modules\Orders\OrderSupply;
use App\Modules\Payments\BankAccounts;
use App\Modules\Shipping\FakeTrackingProvider;
use App\Modules\Shipping\Packages;
use App\Modules\Shipping\PollTracking;
use App\Modules\Shipping\Tracking;
use App\Support\Http\ApiProblem;
use Database\Seeders\PermissionSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Concurrency;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Checkout\PreparesCheckout;

uses(DatabaseTruncation::class, PreparesCheckout::class);
beforeEach(function () {
    $this->prepareCheckout();
    $this->seed(PermissionSeeder::class);
    config(['sanctum.stateful' => ['localhost', 'admin.localhost'], 'auth.admin_url' => 'http://admin.localhost']);
    $this->staff = User::factory()->staff()->create(['two_factor_confirmed_at' => now()])->refresh();
    $this->staff->assignRole('admin');
    $this->staffSession = fn () => $this->actingAs($this->staff)->withHeader('Origin', 'http://admin.localhost')->withSession([DeviceSessions::SURFACE_KEY => 'STAFF', 'staff.version' => $this->staff->staff_session_version, 'staff.started' => now()->timestamp, 'staff.seen' => now()->timestamp]);
    $this->write = fn ($url, $body, $key = null) => $this->postJson('/api/v1/'.$url, $body, ['Idempotency-Key' => $key ?? (string) Str::uuid()]);
    $this->plan = fn () => ['order_number' => DB::table('orders')->sole()->number, 'warehouse_id' => DB::table('warehouses')->sole()->id, 'service_code' => 'REG', 'items' => [['order_item_id' => DB::table('order_items')->sole()->public_id, 'qty' => 1]]];
    $this->pack = function ($n, $o) {
        foreach (['PACK_START', 'PACK_FINISH', 'READY_FOR_DISPATCH'] as $a) {
            ($this->write)("admin/orders/$o/packing-events", ['action' => $a, 'shipment_number' => $n])->assertOk();
        }
    };
});
it('dispatches one RTS unit once after packing and isolates buyer shipment detail', function () {
    DB::table('shipping_rates')->increment('base_amount');
    ($this->login)($this->buyer);
    app(CustomerCart::class)->set($this->buyer->id, $this->rts);
    [$body] = ($this->finalQuote)($this->body);
    ($this->confirm)($body)->assertCreated();
    $o = DB::table('orders')->sole();
    ($this->staffSession)();
    $plan = ($this->plan)();
    // The SKU weight is snapshotted at checkout; catalog edits must not alter an agreed shipment.
    DB::table('product_variants')->update(['weight_g' => 900]);
    $this->getJson('/api/v1/admin/orders/'.$o->number)->assertOk()
        ->assertJsonPath('data.items.0.weight_g', 501)->assertJsonPath('data.items.0.packable_qty', 2);
    ($this->write)('admin/shipments', $plan)->assertConflict();
    DB::transaction(function () use ($o) {
        app(StockReservations::class)->commit($o->id, 1);
        DB::table('orders')->where('id', $o->id)->update(['status' => 'CONFIRMED', 'payment_status' => 'PAID']);
        DB::table('invoices')->update(['status' => 'PAID']);
    });
    $n = ($this->write)('admin/shipments', $plan, 'one')->assertOk()->json('data.number');
    $this->assertDatabaseHas('shipments', ['number' => $n, 'weight_g' => 501]);
    $this->getJson('/api/v1/admin/orders/'.$o->number)->assertOk()->assertJsonPath('data.items.0.packable_qty', 1);
    ($this->write)('admin/shipments', $plan, 'one')->assertOk()->assertJsonPath('data.number', $n);
    $secondShare = ($this->write)('admin/shipments', $plan)->assertOk()->json('data.shipping_amount');
    $this->getJson('/api/v1/admin/orders/'.$o->number)->assertOk()->assertJsonPath('data.items.0.packable_qty', 0);
    $orderFreight = DB::table('invoices')->sole()->shipping_amount;
    expect($secondShare)->toBe(intdiv($orderFreight, 2))
        ->and(DB::table('shipments')->where('number', $n)->value('shipping_amount'))->toBe($orderFreight - $secondShare);
    $route = "admin/shipments/$n/dispatches";
    $d = ['service_code' => 'REG', 'tracking_number' => ' abc '];
    ($this->write)($route, $d)->assertConflict();
    ($this->pack)($n, $o->number);
    ($this->write)($route, $d, 'dispatch')->assertOk()->assertJsonPath('data.tracking_number', 'ABC');
    ($this->write)($route, $d, 'dispatch')->assertOk();
    ($this->write)($route, $d)->assertConflict();
    expect(DB::table('inventory_movements')->where('type', 'SALE')->sum('on_hand_delta'))->toEqual(-1);
    $this->assertDatabaseHas('orders', ['id' => $o->id, 'fulfillment_status' => 'PARTIALLY_SHIPPED']);
    ($this->login)(User::factory()->create());
    $this->getJson("/api/v1/shipments/$n")->assertNotFound();
    ($this->login)($this->buyer);
    $this->getJson("/api/v1/shipments/$n")->assertOk()->assertJsonPath('data.tracking.0.status', 'PICKED_UP');
});
it('uses the catalog SKU weight when an order has no weight snapshot', function () {
    Http::preventStrayRequests();
    DB::transaction(function () {
        $group = [
            'method' => 'REQUEST_ORDER',
            'term' => 'FULL',
            'subtotal_amount' => 100,
            'total_amount' => 100,
            'shipping_amount' => 0,
            'tax_amount' => 0,
            'discount_amount' => 0,
            'due_now_amount' => 100,
            'initial_tax' => 0,
            'campaign_terms' => null,
            'lines' => [
                [
                    'variant_id' => DB::table('product_variants')->value('id'),
                    'sku_snapshot' => 'A1',
                    'product_snapshot' => 'Album',
                    'term' => 'FULL',
                    'qty' => 1,
                    'received_qty' => 1,
                    'unit_amount' => 100,
                    'initial_unit_amount' => 100,
                    'initial_line_amount' => 100,
                    'tax_amount' => 0,
                    'initial_tax' => 0,
                    'weight_g' => null,
                ],
            ],
        ];
        $address = ['district_id' => $this->district, 'line1' => 'Street', 'recipient' => 'Buyer', 'phone' => '090', 'postal_code' => '12345', 'region_snapshot' => []];
        $due = now()->addDay()->toISOString();
        $order = app(CheckoutOrders::class)->create(null, $this->buyer->id, $group, $address, $due, null);
        app(InitialInvoices::class)->issue($order['id'], $this->buyer->id, $group, $order['lines'], $due, 'quotation:weight-fixture');
        DB::table('orders')->update(['status' => 'CONFIRMED', 'payment_status' => 'PAID']);
        DB::table('invoices')->update(['status' => 'PAID']);
    });
    ($this->staffSession)();
    $order = DB::table('orders')->sole();
    $this->getJson('/api/v1/admin/orders/'.$order->number)->assertOk()
        ->assertJsonPath('data.items.0.weight_g', 501)->assertJsonPath('data.items.0.packable_qty', 1);
    $number = ($this->write)('admin/shipments', ($this->plan)())->assertOk()->json('data.number');
    $this->assertDatabaseHas('shipments', ['number' => $number, 'weight_g' => 501]);
});

it('ships only received deposit units covered by a paid balance and the paid package quote', function () {
    DB::transaction(function () {
        $g = ['method' => 'REQUEST_ORDER', 'term' => 'DEPOSIT', 'subtotal_amount' => 300, 'total_amount' => 300, 'shipping_amount' => 0, 'tax_amount' => 0, 'discount_amount' => 0, 'due_now_amount' => 99, 'initial_tax' => 0, 'campaign_terms' => null, 'lines' => [['product_snapshot' => 'Box', 'term' => 'DEPOSIT', 'qty' => 3, 'unit_amount' => 100, 'initial_unit_amount' => 33, 'initial_line_amount' => 99, 'tax_amount' => 0, 'initial_tax' => 0, 'received_qty' => 1, 'weight_g' => 600]]];
        $addr = ['district_id' => $this->district, 'line1' => 'Street', 'recipient' => 'Buyer', 'phone' => '090', 'postal_code' => '12345', 'region_snapshot' => []];
        $due = now()->addDay()->toISOString();
        $o = app(CheckoutOrders::class)->create(null, $this->buyer->id, $g, $addr, $due, null);
        app(InitialInvoices::class)->issue($o['id'], $this->buyer->id, $g, $o['lines'], $due, 'quotation:test');
        DB::table('invoices')->update(['status' => 'PAID']);
        DB::table('orders')->update(['status' => 'CONFIRMED', 'payment_status' => 'PARTIALLY_PAID']);
    });
    ($this->staffSession)();
    $p = ($this->plan)();
    $o = $p['order_number'];
    $worker = competingShipmentWorker($p, $this->staff->id);
    $results = Concurrency::driver('process')->run([$worker, $worker]);
    $n = DB::table('shipments')->sole()->number;
    expect($results)->toEqualCanonicalizing([$n, 409]);
    ($this->write)('admin/shipments', $p)->assertConflict();
    ($this->pack)($n, $o);
    $q = ($this->write)('admin/shipping-quotes', ['order_number' => $o, 'shipment_number' => $n])->assertOk()->json('data.0.id');
    $c = ($this->write)("admin/orders/$o/charge-consents", ['type' => 'DOMESTIC_SHIPPING', 'expires_at' => now()->addHours(5)->toISOString(), 'quote_id' => $q])->assertOk()->json('data.id');
    ($this->login)($this->buyer);
    ($this->write)("orders/$o/charge-consents/$c/decisions", ['decision' => 'ACCEPT'])->assertOk();
    $this->getJson("/api/v1/invoices?group=shipping&order=$o")->assertOk()->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.purpose', 'ADDITIONAL_CHARGE')->assertJsonPath('data.0.items.0.type', 'DOMESTIC_SHIPPING');
    $this->getJson("/api/v1/invoices?group=payment&order=$o")->assertOk()->assertJsonPath('data.0.purpose', 'DEPOSIT')->assertJsonPath('data.0.shipping_amount', 0);
    ($this->staffSession)();
    $route = "admin/shipments/$n/dispatches";
    $d = ['service_code' => 'REG', 'tracking_number' => 'PO1'];
    ($this->write)($route, $d)->assertConflict();
    DB::table('invoices')->where('purpose', 'ADDITIONAL_CHARGE')->update(['status' => 'PAID']);
    ($this->write)($route, $d)->assertConflict();
    ($this->write)("admin/orders/$o/invoices", ['purpose' => 'BALANCE', 'due_at' => now()->addDay()->toISOString()])->assertOk();
    DB::table('invoices')->where('purpose', 'BALANCE')->update(['status' => 'PAID']);
    ($this->write)($route, $d)->assertOk();
    expect(DB::table('inventory_movements')->where('type', 'SALE')->count())->toBe(0);
});

function competingShipmentWorker(array $plan, int $actor): Closure
{
    return static function () use ($plan, $actor) {
        if (DB::connection()->getDatabaseName() !== 'snowego_test') {
            throw new LogicException('Expected test database');
        }
        try {
            return DB::transaction(fn () => Packages::plan($plan, $actor));
        } catch (ApiProblem $exception) {
            return $exception->getStatusCode();
        }
    };
}

it('dispatches a received free unit without billing the outstanding units early', function () {
    $order = DB::transaction(function () {
        $line = ['term' => 'DEPOSIT', 'qty' => 1, 'initial_tax' => 0, 'tax_amount' => 0, 'weight_g' => 250];
        $lines = [
            $line + ['product_snapshot' => 'Bonus', 'unit_amount' => 0, 'initial_unit_amount' => 0, 'received_qty' => 1],
            $line + ['product_snapshot' => 'Album', 'unit_amount' => 300, 'initial_unit_amount' => 99, 'received_qty' => 0],
        ];
        $group = ['method' => 'REQUEST_ORDER', 'term' => 'DEPOSIT', 'subtotal_amount' => 300, 'total_amount' => 300, 'shipping_amount' => 0, 'tax_amount' => 0, 'discount_amount' => 0, 'due_now_amount' => 99, 'initial_tax' => 0, 'campaign_terms' => null, 'lines' => $lines];
        $addr = ['district_id' => $this->district, 'line1' => 'Street', 'recipient' => 'Buyer', 'phone' => '090', 'postal_code' => '12345', 'region_snapshot' => []];
        $due = now()->addDay()->toISOString();
        $o = app(CheckoutOrders::class)->create(null, $this->buyer->id, $group, $addr, $due, null);
        app(InitialInvoices::class)->issue($o['id'], $this->buyer->id, $group, $o['lines'], $due, 'quotation:bonus');
        DB::table('invoices')->update(['status' => 'PAID']);
        DB::table('orders')->update(['status' => 'CONFIRMED', 'payment_status' => 'PARTIALLY_PAID']);
        DB::table('shipping_rates')->update(['base_amount' => 0, 'amount_per_kg' => 0]);

        return DB::table('orders')->where('id', $o['id'])->value('number');
    });
    ($this->staffSession)();
    $item = DB::table('order_items')->where('unit_amount', 0)->sole();
    $p = ['order_number' => $order, 'warehouse_id' => DB::table('warehouses')->sole()->id, 'service_code' => 'REG', 'items' => [['order_item_id' => $item->public_id, 'qty' => 1]]];
    $number = ($this->write)('admin/shipments', $p)->assertOk()->json('data.number');
    ($this->pack)($number, $order);
    ($this->write)("admin/shipments/$number/dispatches", ['service_code' => 'REG', 'tracking_number' => 'BONUS'])->assertOk();
    expect(DB::table('invoices')->where('purpose', 'BALANCE')->exists())->toBeFalse();
});
it('ships separated units together with one freight share and refunds the returned ranges', function () {
    ($this->login)($this->buyer);
    app(CustomerCart::class)->set($this->buyer->id, ['qty' => 3] + $this->rts);
    [$body] = ($this->finalQuote)($this->body);
    ($this->confirm)($body)->assertCreated();
    $order = DB::table('orders')->sole();
    $invoice = DB::table('invoices')->sole();
    DB::transaction(function () use ($order, $invoice) {
        $bank = BankAccounts::save(null, ['code' => 'MAIN', 'bank_code' => 'BANK', 'account_number' => '123456789', 'holder_name' => 'Shop', 'active' => true], $this->staff->id);
        $payment = DB::table('payments')->insertGetId(['number' => 'PAY-RANGES', 'user_id' => $this->buyer->id, 'bank_account_id' => $bank->id, 'amount' => $invoice->total_amount, 'status' => 'PAID', 'instruction_snapshot_ciphertext' => 'test', 'expires_at' => now()]);
        DB::table('payment_allocations')->insert(['payment_id' => $payment, 'invoice_id' => $invoice->id, 'amount' => $invoice->total_amount, 'applied_at' => now()]);
        app(StockReservations::class)->commit($order->id, $payment);
        DB::table('orders')->update(['status' => 'CONFIRMED', 'payment_status' => 'PAID']);
        DB::table('invoices')->update(['status' => 'PAID']);
    });
    ($this->staffSession)();
    $plan = ($this->plan)();
    $first = ($this->write)('admin/shipments', $plan)->assertOk()->json('data.number');
    $middle = ($this->write)('admin/shipments', $plan)->assertOk()->json('data');
    $dispatch = function ($number) use ($order) {
        ($this->pack)($number, $order->number);
        ($this->write)("admin/shipments/$number/dispatches", ['service_code' => 'REG', 'tracking_number' => $number])->assertOk();
    };
    $dispatch($middle['number']);
    DB::table('reason_codes')->insert(['domain' => 'shipping', 'code' => 'REPACK', 'label' => 'Repack']);
    ($this->write)("admin/shipments/$first/cancellations", ['reason_code' => 'REPACK'])->assertOk();
    $plan['items'][0]['qty'] = 2;
    $combined = ($this->write)('admin/shipments', $plan)->assertOk()->json('data');
    $number = $combined['number'];
    expect($combined['shipping_amount'] + $middle['shipping_amount'])->toBe($invoice->shipping_amount);
    $dispatch($number);
    foreach ([$middle['number'], $number] as $shipment) {
        ($this->write)("admin/shipments/$shipment/tracking-events", ['status' => 'DELIVERED', 'occurred_at' => now()->toISOString()])->assertOk();
    }
    expect(DB::table('order_items')->sole()->delivered_qty)->toBe(3)
        ->and(DB::table('inventory_movements')->where('type', 'SALE')->sum('on_hand_delta'))->toEqual(-3);

    ($this->login)($this->buyer);
    DB::table('reason_codes')->insert(['domain' => 'returns', 'code' => 'DAMAGED', 'label' => 'Damaged item']);
    $claim = ($this->write)('returns', [
        'order_number' => $order->number,
        'shipment_number' => $number,
        'reason_code' => 'DAMAGED',
        'items' => array_map(fn ($line) => ['shipment_item_id' => $line['id'], 'qty' => $line['qty']], $combined['items']),
    ])->assertCreated()->json('data.number');
    expect(DB::table('return_items')->orderBy('unit_coverage')->pluck('unit_coverage')->all())->toBe(['{[0,1)}', '{[2,3)}']);
    DB::table('returns')->where('number', $claim)->update(['status' => 'ACCEPTED']);
    DB::table('return_items')->update(['accepted_qty' => 1, 'disposition' => 'NO_RECEIPT']);
    ($this->staffSession)();
    ($this->write)("admin/returns/$claim/resolutions", ['resolution' => 'REFUND', 'note' => 'Both units damaged'])->assertOk();
    expect(DB::table('refund_items')->sole()->qty)->toBe(2);
});

it('seeds packing and tracking for order staff and shipment lookup for customer service', function () {
    $this->staff->syncRoles(['order_staff']);
    ($this->staffSession)();
    foreach (['shipments', 'couriers', 'courier-services', 'shipping-rates'] as $resource) {
        $this->getJson('/api/v1/admin/'.$resource)->assertOk();
    }
    expect($this->staff->can('orders.packing.manage'))->toBeTrue()
        ->and($this->staff->can('shipping.tracking.manage'))->toBeTrue();
    ($this->write)('admin/shipments', [])->assertForbidden();
    ($this->write)('admin/couriers', [])->assertForbidden();
    $this->staff->syncRoles(['customer_service']);
    $this->getJson('/api/v1/admin/shipments')->assertOk();
    $this->getJson('/api/v1/admin/shipping-rates')->assertForbidden();
    ($this->write)('admin/orders/example/packing-events', [])->assertForbidden();
    ($this->write)('admin/shipments/example/tracking-events', [])->assertForbidden();
    ($this->write)('admin/shipments/example/dispatches', [])->assertForbidden();
});

it('guards archive separately from updates and rejects duplicate couriers', function () {
    ($this->staffSession)();
    $d = ['code' => 'xp', 'name' => 'Express', 'active' => true];
    $id = ($this->write)('admin/couriers', $d)->assertOk()->json('data.id');
    ($this->write)('admin/couriers', $d)->assertConflict();
    $this->staff->syncRoles([]);
    $this->staff->givePermissionTo(['shipping.courier.view', 'shipping.courier.manage', 'shipping.courier.update']);
    $this->patchJson('/api/v1/admin/couriers/'.$id, ['active' => false], ['Idempotency-Key' => 'archive'])->assertForbidden();
    $this->getJson('/api/v1/admin/couriers')->assertOk();
    $this->getJson('/api/v1/admin/shipments')->assertForbidden();
});

it('schedules pickup and allows labels before physical handover without moving stock', function () {
    config(['services.komerce.delivery_key' => 'test-only']);
    $shipment = komerceReadyShipment($this);
    DB::table('provider_modes')->updateOrInsert(['key' => 'shipping'], ['value' => 'rajaongkir', 'revision' => 2]);
    DB::table('shipments')->insert([
        'number' => 'SHP-BLOCKER',
        'order_id' => $shipment->order_id,
        'warehouse_id' => $shipment->warehouse_id,
        'status' => 'PICKED_UP',
        'packing_status' => 'READY_FOR_DISPATCH',
        'weight_g' => $shipment->weight_g,
        'service_id' => $shipment->service_id,
        'provider_freight_id' => $shipment->provider_freight_id,
        'carrier_id' => $shipment->carrier_id,
        'carrier_label' => $shipment->carrier_label,
        'service_code' => $shipment->service_code,
        'shipping_amount' => $shipment->shipping_amount,
        'eta_min_days' => $shipment->eta_min_days,
        'eta_max_days' => $shipment->eta_max_days,
        'tracking_number' => 'AWB-RECOVERY',
    ]);
    Http::fake([
        '*pickup/request*' => Http::response([
            'meta' => ['status' => 'success'],
            'data' => [
                ['order_no' => 'KOM-ORDER-1', 'status' => 'success', 'awb' => 'AWB-RECOVERY'],
            ],
        ]),
    ]);
    $pickup = [
        'shipment_numbers' => [$shipment->number],
        'pickup_date' => now()->addHours(3)->format('Y-m-d'),
        'pickup_time' => now()->addHours(3)->format('H:i'),
        'pickup_vehicle' => 'Mobil',
    ];

    $this->postJson('/api/v1/admin/komerce-pickups', $pickup, ['Idempotency-Key' => 'pickup-awb-first'])
        ->assertOk()->assertJsonPath('data.0.status', 'SCHEDULED');
    $this->assertDatabaseHas('shipments', [
        'number' => $shipment->number,
        'provider_awb' => 'AWB-RECOVERY',
        'provider_order_state' => 'AWB_ISSUED',
        'tracking_number' => null,
    ]);
    $this->assertDatabaseHas('shipments', ['number' => $shipment->number, 'status' => 'PENDING', 'shipped_at' => null]);
    expect(DB::table('inventory_movements')->where('type', 'SALE')->count())->toBe(0);
    expect(DB::table('order_items')->where('order_id', $shipment->order_id)->sum('shipped_qty'))->toBe(0);
    $this->assertDatabaseMissing('tracking_events', ['shipment_id' => $shipment->id, 'event_key' => 'dispatch']);

    DB::table('shipments')->where('number', 'SHP-BLOCKER')->update(['tracking_number' => null]);
    $this->postJson('/api/v1/admin/komerce-pickups', $pickup, ['Idempotency-Key' => 'pickup-awb-retry'])
        ->assertOk()->assertJsonPath('data.0.status', 'SCHEDULED')->assertJsonPath('data.0.tracking_number', 'AWB-RECOVERY');
    Http::assertSentCount(1);
    Http::fake([
        '*orders/print-label*' => Http::response([
            'meta' => ['status' => 'success'],
            'data' => ['base_64' => base64_encode("%PDF-1.4\nfixture label\n%%EOF")],
        ]),
    ]);
    $this->get('/api/v1/admin/shipment-labels?numbers%5B%5D='.$shipment->number.'&page=page_1')
        ->assertOk()->assertHeader('Content-Type', 'application/pdf');
    $this->assertDatabaseHas('shipments', ['number' => $shipment->number, 'status' => 'PENDING', 'shipped_at' => null]);
    $this->postJson(
        '/api/v1/admin/shipments/'.$shipment->number.'/dispatches',
        ['service_code' => $shipment->service_code, 'tracking_number' => 'WRONG-AWB'],
        ['Idempotency-Key' => 'handover-wrong-awb']
    )
        ->assertConflict()->assertJsonPath('code', 'PROVIDER_AWB_REQUIRED');
    $this->postJson(
        '/api/v1/admin/shipments/'.$shipment->number.'/dispatches',
        ['service_code' => $shipment->service_code, 'tracking_number' => 'AWB-RECOVERY'],
        ['Idempotency-Key' => 'handover-confirmed']
    )
        ->assertOk();

    $this->assertDatabaseHas('shipments', [
        'number' => $shipment->number,
        'provider_awb' => 'AWB-RECOVERY',
        'provider_order_state' => 'PICKED_UP',
        'tracking_number' => 'AWB-RECOVERY',
    ]);
    $this->assertDatabaseHas('orders', ['id' => $shipment->order_id, 'fulfillment_status' => 'SHIPPED']);
    expect(DB::table('inventory_movements')->where('type', 'SALE')->sum('on_hand_delta'))->toBe(-1);
});

it('creates a Komerce order once and reuses its order number on an idempotent retry', function () {
    config([
        'services.komerce.delivery_key' => 'test-only',
        'services.komerce.shipper_phone' => '0215550100',
        'services.komerce.shipper_email' => 'warehouse@example.test',
    ]);
    $shipment = komerceReadyShipment($this, state: 'NONE', orderNo: null);
    komerceMapShipmentRegions($shipment, $this->staff->id);
    DB::table('provider_modes')->updateOrInsert(['key' => 'shipping'], ['value' => 'rajaongkir', 'revision' => 2]);
    Http::fake(['*orders/store*' => Http::response(['meta' => ['status' => 'success'], 'data' => ['order_no' => 'KOM-ORDER-CREATED']])]);

    $this->postJson('/api/v1/admin/shipments/'.$shipment->number.'/komerce-orders', [], ['Idempotency-Key' => 'create-komerce-order'])
        ->assertOk()->assertJsonPath('data.provider_order_no', 'KOM-ORDER-CREATED')
        ->assertJsonPath('data.provider_order_state', 'CREATED');
    $this->postJson('/api/v1/admin/shipments/'.$shipment->number.'/komerce-orders', [], ['Idempotency-Key' => 'create-komerce-order'])
        ->assertOk()->assertJsonPath('data.provider_order_no', 'KOM-ORDER-CREATED');

    $this->assertDatabaseHas('shipments', ['number' => $shipment->number, 'provider_order_no' => 'KOM-ORDER-CREATED']);
    Http::assertSentCount(1);
});

it('requires a Komerce-selected quote before creating a Komerce order', function () {
    config([
        'services.komerce.delivery_key' => 'test-only',
        'services.komerce.shipper_phone' => '0215550100',
        'services.komerce.shipper_email' => 'warehouse@example.test',
    ]);
    $shipment = komerceReadyShipment($this, state: 'NONE', orderNo: null, quoteProvider: 'API_CO_ID');
    komerceMapShipmentRegions($shipment, $this->staff->id);
    DB::table('provider_modes')->updateOrInsert(['key' => 'shipping'], ['value' => 'rajaongkir', 'revision' => 2]);
    Http::fake();

    $this->postJson('/api/v1/admin/shipments/'.$shipment->number.'/komerce-orders', [], ['Idempotency-Key' => 'non-komerce-quote'])
        ->assertStatus(409)->assertJsonPath('code', 'NO_SHIPPING_RATE');
    Http::assertNothingSent();
});

it('marks explicit Komerce refusals failed so a normal retry can create an order', function (array $invalidResponse) {
    config([
        'services.komerce.delivery_key' => 'test-only',
        'services.komerce.shipper_phone' => '0215550100',
        'services.komerce.shipper_email' => 'warehouse@example.test',
    ]);
    $shipment = komerceReadyShipment($this, state: 'NONE', orderNo: null);
    komerceMapShipmentRegions($shipment, $this->staff->id);
    DB::table('provider_modes')->updateOrInsert(['key' => 'shipping'], ['value' => 'rajaongkir', 'revision' => 2]);
    Http::fake([
        '*orders/store*' => Http::sequence()
            ->push($invalidResponse)
            ->push(['meta' => ['status' => 'success'], 'data' => ['order_no' => 'KOM-RETRIED']]),
    ]);

    $this->postJson('/api/v1/admin/shipments/'.$shipment->number.'/komerce-orders', [], ['Idempotency-Key' => 'malformed-order-response'])
        ->assertStatus(502)->assertJsonPath('code', 'PROVIDER_ORDER_FAILED');
    $this->assertDatabaseHas('shipments', ['id' => $shipment->id, 'provider_order_state' => 'FAILED']);
    $this->postJson('/api/v1/admin/shipments/'.$shipment->number.'/komerce-orders', [], ['Idempotency-Key' => 'malformed-order-response'])
        ->assertOk()->assertJsonPath('data.provider_order_no', 'KOM-RETRIED');
    Http::assertSentCount(2);
})->with([
    'non-success meta' => [['meta' => ['status' => 'error'], 'data' => ['order_no' => 'KOM-INVALID']]],
]);

it('keeps a successful Komerce response without order number uncertain and caches the same-key response', function () {
    config([
        'services.komerce.delivery_key' => 'test-only',
        'services.komerce.shipper_phone' => '0215550100',
        'services.komerce.shipper_email' => 'warehouse@example.test',
    ]);
    $shipment = komerceReadyShipment($this, state: 'NONE', orderNo: null);
    komerceMapShipmentRegions($shipment, $this->staff->id);
    Http::fake([
        '*orders/store*' => Http::sequence()
            ->push(['meta' => ['status' => 'success'], 'data' => []])
            ->push(['meta' => ['status' => 'success'], 'data' => ['order_no' => 'KOM-ACKNOWLEDGED']]),
    ]);

    $request = fn (array $body, string $key) => $this->postJson(
        '/api/v1/admin/shipments/'.$shipment->number.'/komerce-orders',
        $body,
        ['Idempotency-Key' => $key],
    );
    $request([], 'order-uncertain')->assertConflict()->assertJsonPath('code', 'PROVIDER_ORDER_UNCERTAIN');
    $this->assertDatabaseHas('shipments', ['id' => $shipment->id, 'provider_order_state' => 'UNCERTAIN']);
    $request([], 'order-uncertain')->assertConflict()->assertJsonPath('code', 'PROVIDER_ORDER_UNCERTAIN');
    $request([], 'order-retry-without-ack')->assertConflict()->assertJsonPath('code', 'PROVIDER_ORDER_UNCERTAIN');
    Http::assertSentCount(1);
    $request(['acknowledge_uncertain' => true], 'order-retry-acknowledged')
        ->assertOk()->assertJsonPath('data.provider_order_no', 'KOM-ACKNOWLEDGED');
    Http::assertSentCount(2);
});

it('marks Komerce timeouts and server failures uncertain', function (int $status) {
    config([
        'services.komerce.delivery_key' => 'test-only',
        'services.komerce.shipper_phone' => '0215550100',
        'services.komerce.shipper_email' => 'warehouse@example.test',
    ]);
    $shipment = komerceReadyShipment($this, state: 'NONE', orderNo: null);
    komerceMapShipmentRegions($shipment, $this->staff->id);
    Http::fake(['*orders/store*' => Http::response(['message' => 'temporary failure'], $status)]);

    $this->postJson('/api/v1/admin/shipments/'.$shipment->number.'/komerce-orders', [], ['Idempotency-Key' => 'order-ambiguous-'.$status])
        ->assertConflict()->assertJsonPath('code', 'PROVIDER_ORDER_UNCERTAIN');
    $this->assertDatabaseHas('shipments', ['id' => $shipment->id, 'provider_order_state' => 'UNCERTAIN']);
    Http::assertSentCount(1);
})->with([503, 504]);

it('marks Komerce connection failures uncertain', function () {
    config([
        'services.komerce.delivery_key' => 'test-only',
        'services.komerce.shipper_phone' => '0215550100',
        'services.komerce.shipper_email' => 'warehouse@example.test',
    ]);
    $shipment = komerceReadyShipment($this, state: 'NONE', orderNo: null);
    komerceMapShipmentRegions($shipment, $this->staff->id);
    Http::fake(fn () => throw new ConnectionException('Connection timed out'));

    $this->postJson('/api/v1/admin/shipments/'.$shipment->number.'/komerce-orders', [], ['Idempotency-Key' => 'order-connection-timeout'])
        ->assertConflict()->assertJsonPath('code', 'PROVIDER_ORDER_UNCERTAIN');
    $this->assertDatabaseHas('shipments', ['id' => $shipment->id, 'provider_order_state' => 'UNCERTAIN']);
});

it('marks Komerce 4xx refusals failed and permits retry', function () {
    config([
        'services.komerce.env' => 'sandbox',
        'services.komerce.delivery_key' => 'test-only',
        'services.komerce.shipper_phone' => '0215550100',
        'services.komerce.shipper_email' => 'warehouse@example.test',
    ]);
    $shipment = komerceReadyShipment($this, state: 'NONE', orderNo: null);
    komerceMapShipmentRegions($shipment, $this->staff->id);
    Http::fake([
        '*orders/store*' => Http::sequence()
            ->push(['meta' => ['message' => 'Create Order failed', 'status' => 'error'], 'data' => 'Insufficent Balance'], 422)
            ->push(['meta' => ['status' => 'success'], 'data' => ['order_no' => 'KOM-RETRIED-4XX']]),
    ]);

    $this->postJson('/api/v1/admin/shipments/'.$shipment->number.'/komerce-orders', [], ['Idempotency-Key' => 'order-4xx'])
        ->assertStatus(502)->assertJsonPath('message', 'Saldo Shipping Delivery sandbox tidak mencukupi. Periksa saldo akun Komerce; order pengiriman belum dibuat.');
    $this->assertDatabaseHas('shipments', ['id' => $shipment->id, 'provider_order_state' => 'FAILED']);
    $this->postJson('/api/v1/admin/shipments/'.$shipment->number.'/komerce-orders', [], ['Idempotency-Key' => 'order-4xx'])
        ->assertOk()->assertJsonPath('data.provider_order_no', 'KOM-RETRIED-4XX');
    Http::assertSentCount(2);
});

it('rejects Komerce AWB creation until a shipment is dispatch-ready and paid', function () {
    $shipment = komerceReadyShipment($this, state: 'NONE', orderNo: null, packing: 'PACKED', paid: false);
    $this->postJson('/api/v1/admin/shipments/'.$shipment->number.'/komerce-orders', [], ['Idempotency-Key' => 'awb-not-ready'])
        ->assertStatus(409)->assertJsonPath('code', 'PACKING_NOT_READY');

    DB::table('shipments')->where('number', $shipment->number)->update(['packing_status' => 'READY_FOR_DISPATCH']);
    DB::table('provider_modes')->updateOrInsert(['key' => 'shipping'], ['value' => 'rajaongkir', 'revision' => 2]);
    $this->postJson('/api/v1/admin/shipments/'.$shipment->number.'/komerce-orders', [], ['Idempotency-Key' => 'awb-unpaid'])
        ->assertStatus(409);

    DB::table('shipments')->where('number', $shipment->number)->update([
        'provider_order_no' => 'KOM-UNPAID',
        'provider_order_state' => 'CREATED',
    ]);
    $this->postJson('/api/v1/admin/komerce-pickups', [
        'shipment_numbers' => [$shipment->number],
        'pickup_date' => now()->addHours(3)->format('Y-m-d'),
        'pickup_time' => now()->addHours(3)->format('H:i'),
        'pickup_vehicle' => 'Mobil',
    ], ['Idempotency-Key' => 'pickup-unpaid'])->assertStatus(409);
    Http::assertNothingSent();
});

it('uses warehouse sender contacts ahead of environment defaults for an AWB', function () {
    $shipment = komerceReadyShipment($this, state: 'NONE', orderNo: null, cashback: 2500);
    komerceMapShipmentRegions($shipment, $this->staff->id);
    DB::table('warehouses')->where('id', $shipment->warehouse_id)->update([
        'sender_phone' => '+628123456789',
        'sender_email' => 'warehouse@example.test',
        'latitude' => -7.3092114,
        'longitude' => 112.6837008,
    ]);
    config(['services.komerce.shipper_phone' => '0215550100', 'services.komerce.shipper_email' => 'fallback@example.test']);
    $this->travelTo(now('UTC')->startOfDay()->addHours(20));
    config(['app.timezone' => 'Asia/Jakarta']);
    $expectedDate = now('UTC')->addDay()->toDateString();
    Http::fake(['*orders/store*' => Http::response(['meta' => ['status' => 'success'], 'data' => ['order_no' => 'KOM-WAREHOUSE']])]);
    $this->postJson('/api/v1/admin/shipments/'.$shipment->number.'/komerce-orders', [], ['Idempotency-Key' => 'warehouse-contacts'])
        ->assertOk();
    Http::assertSent(fn ($r) => $r['shipper_phone'] === '+628123456789' && $r['shipper_email'] === 'warehouse@example.test'
        && $r['origin_pin_point'] === '-7.3092114,112.6837008' && $r['order_date'] === $expectedDate
        && $r['shipping_cashback'] === 2500 && $r['shipping_cost'] === 10000
        && $r['payment_method'] === 'BANK TRANSFER' && $r['service_fee'] === 0 && $r['cod_value'] === 0
        && $r['grand_total'] === array_sum(array_column($r['order_details'], 'subtotal')) + $r['shipping_cost'] + $r['additional_cost']);
});

it('blocks AWB requests for simulation or missing sender configuration before contacting the carrier', function (string $condition, string $code) {
    $shipment = komerceReadyShipment($this, state: 'NONE', orderNo: null, simulation: $condition === 'simulation');
    komerceMapShipmentRegions($shipment, $this->staff->id);
    config(['services.komerce.shipper_phone' => '0215550100', 'services.komerce.shipper_email' => 'warehouse@example.test']);
    if ($condition === 'mapping') {
        DB::table('komerce_destinations')->delete();
    } elseif ($condition === 'changed') {
        DB::table('komerce_destinations')->update(['destination_id' => '9999']);
    } elseif ($condition === 'contacts') {
        config(['services.komerce.shipper_phone' => null, 'services.komerce.shipper_email' => null, 'mail.from.address' => 'not-a-shipper@example.test']);
    }
    Http::fake();
    $this->postJson('/api/v1/admin/shipments/'.$shipment->number.'/komerce-orders', [], ['Idempotency-Key' => 'sender-preflight'])
        ->assertStatus(409)->assertJsonPath('code', $code);
    Http::assertNothingSent();
    $this->assertDatabaseHas('shipments', ['id' => $shipment->id, 'provider_order_state' => 'NONE']);
})->with([
    ['simulation', 'SIMULATED_SHIPPING_RATE'],
    ['mapping', 'KOMERCE_SENDER_INCOMPLETE'],
    ['changed', 'SHIPPING_DESTINATION_CHANGED'],
    ['contacts', 'KOMERCE_SENDER_INCOMPLETE'],
]);

it('moves a fully received and paid sourced order into packing without dispatching it', function () {
    DB::transaction(function () {
        $g = [
            'method' => 'REQUEST_ORDER',
            'term' => 'FULL',
            'subtotal_amount' => 200,
            'total_amount' => 200,
            'shipping_amount' => 0,
            'tax_amount' => 0,
            'discount_amount' => 0,
            'due_now_amount' => 200,
            'initial_tax' => 0,
            'campaign_terms' => null,
            'lines' => [
                [
                    'product_snapshot' => 'Photobook',
                    'term' => 'FULL',
                    'qty' => 2,
                    'unit_amount' => 100,
                    'initial_unit_amount' => 100,
                    'tax_amount' => 0,
                    'initial_tax' => 0,
                    'received_qty' => 1,
                    'weight_g' => 600,
                ],
            ],
        ];
        $address = ['district_id' => $this->district, 'line1' => 'Street', 'recipient' => 'Buyer', 'phone' => '090', 'postal_code' => '12345', 'region_snapshot' => []];
        $due = now()->addDay()->toISOString();
        $created = app(CheckoutOrders::class)->create(null, $this->buyer->id, $g, $address, $due, null);
        $id = $created['id'];
        app(InitialInvoices::class)->issue($id, $this->buyer->id, $g, $created['lines'], $due, 'quotation:readiness');
        DB::table('orders')->where('id', $id)->update(['status' => 'CONFIRMED', 'payment_status' => 'PAID', 'fulfillment_status' => 'AWAITING_STOCK']);
        $refresh = fn () => OrderSupply::refreshPackingReadiness($id, $this->staff->id);
        $state = fn () => DB::table('orders')->where('id', $id)->value('fulfillment_status');
        $refresh();
        expect($state())->toBe('AWAITING_STOCK');
        DB::table('invoices')->where('order_id', $id)->update(['status' => 'PAID']);
        $refresh();
        expect($state())->toBe('AWAITING_STOCK'); // One of two units has not arrived.
        DB::table('order_items')->where('order_id', $id)->update(['received_qty' => 2]);
        DB::table('orders')->where('id', $id)->update(['payment_status' => 'PARTIALLY_PAID']);
        $refresh();
        expect($state())->toBe('AWAITING_STOCK');
        DB::table('orders')->where('id', $id)->update(['payment_status' => 'PAID']);
        $refresh();
        $refresh();
        expect($state())->toBe('READY_TO_PACK');
        $this->assertDatabaseCount('shipments', 0);
        expect(DB::table('audit_logs')->where('action', 'OrderReadyToPack')->count())->toBe(1);
    });
});

it('returns Komerce labels as PDF bytes', function () {
    Storage::fake('private');
    $shipment = komerceReadyShipment($this);
    DB::table('shipments')->where('id', $shipment->id)->update(['provider_awb' => 'AWB-LABEL', 'provider_order_state' => 'AWB_ISSUED']);
    DB::table('provider_modes')->updateOrInsert(['key' => 'shipping'], ['value' => 'rajaongkir', 'revision' => 2]);
    Http::fake([
        '*orders/print-label*' => Http::response([
            'meta' => ['status' => 'success'],
            'data' => ['base_64' => base64_encode("%PDF-1.4\nfixture label\n%%EOF")],
        ]),
    ]);

    $this->get('/api/v1/admin/shipment-labels?numbers%5B%5D='.$shipment->number.'&page=page_1')
        ->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertSee('%PDF-1.4', false);
    Storage::disk('private')->assertExists('generated/shipment_labels/'.hash('sha256', "%PDF-1.4\nfixture label\n%%EOF").'.pdf');
    Http::assertSentCount(1);
});

it('rehearses dispatch with an operator AWB only in sandbox', function () {
    config(['services.komerce.env' => 'sandbox']);
    $shipment = komerceReadyShipment($this);
    DB::table('provider_modes')->updateOrInsert(['key' => 'shipping'], ['value' => 'rajaongkir', 'revision' => 2]);

    $this->postJson(
        '/api/v1/admin/shipments/'.$shipment->number.'/komerce-sandbox-awb',
        ['awb' => 'awb-sandbox-1'],
        ['Idempotency-Key' => 'sandbox-awb']
    )->assertOk()
        ->assertJsonPath('data.provider_awb', 'AWB-SANDBOX-1')->assertJsonPath('data.provider_order_state', 'AWB_ISSUED');
    $this->assertDatabaseHas('shipments', ['id' => $shipment->id, 'provider_awb' => 'AWB-SANDBOX-1', 'provider_order_state' => 'AWB_ISSUED']);
    expect(DB::table('audit_logs')->where('action', 'KomercePickupScheduled')->where('subject_id', $shipment->id)->exists())->toBeTrue();

    $this->postJson(
        '/api/v1/admin/shipments/'.$shipment->number.'/dispatches',
        ['service_code' => $shipment->service_code, 'tracking_number' => 'AWB-SANDBOX-1'],
        ['Idempotency-Key' => 'sandbox-handover']
    )
        ->assertOk();
    $this->assertDatabaseHas('shipments', ['id' => $shipment->id, 'status' => 'PICKED_UP', 'tracking_number' => 'AWB-SANDBOX-1']);
});

it('refuses an operator AWB outside sandbox', function () {
    config(['services.komerce.env' => 'production']);
    $shipment = komerceReadyShipment($this);
    DB::table('provider_modes')->updateOrInsert(['key' => 'shipping'], ['value' => 'rajaongkir', 'revision' => 2]);

    $this->postJson(
        '/api/v1/admin/shipments/'.$shipment->number.'/komerce-sandbox-awb',
        ['awb' => 'AWB-PROD'],
        ['Idempotency-Key' => 'prod-awb']
    )->assertConflict()->assertJsonPath('code', 'SANDBOX_ONLY');

    expect(DB::table('shipments')->where('id', $shipment->id)->value('provider_awb'))->toBeNull();
});

it('requires pickup scheduling before printing labels without consulting tracking history', function () {
    $shipment = komerceReadyShipment($this);
    Http::fake();
    $this->getJson('/api/v1/admin/shipment-labels?numbers%5B%5D='.$shipment->number.'&page=page_1')
        ->assertConflict()->assertJsonPath('code', 'PICKUP_REQUIRED_FOR_LABEL');
    Http::assertNothingSent();
    DB::table('shipments')->where('id', $shipment->id)->update(['provider_awb' => 'AWB-LABEL', 'provider_order_state' => 'AWB_ISSUED']);
    Http::fake([
        '*orders/print-label*' => Http::response([
            'meta' => ['status' => 'success'],
            'data' => ['base_64' => base64_encode('not a PDF')],
        ]),
    ]);
    $this->getJson('/api/v1/admin/shipment-labels?numbers%5B%5D='.$shipment->number.'&page=page_1')
        ->assertStatus(502)->assertJsonPath('code', 'PROVIDER_LABEL_UNAVAILABLE');
});

it('validates pickup vehicle weight limits and preserves per-package results in a bulk request', function () {
    $shipment = komerceReadyShipment($this);
    DB::table('shipments')->where('id', $shipment->id)->update(['weight_g' => 6000]);
    $copy = (array) DB::table('shipments')->where('id', $shipment->id)->first();
    unset($copy['id']);
    $copy['number'] = 'SHP-BULK-2';
    $copy['provider_order_no'] = 'KOM-ORDER-2';
    $copy['weight_g'] = 4000;
    DB::table('shipments')->insert($copy);
    $pickup = [
        'shipment_numbers' => [$shipment->number, 'SHP-BULK-2'],
        'pickup_date' => now()->addHours(3)->format('Y-m-d'),
        'pickup_time' => now()->addHours(3)->format('H:i'),
        'pickup_vehicle' => 'Motor',
    ];
    Http::fake([
        '*pickup/request*' => Http::response([
            'meta' => ['status' => 'success'],
            'data' => [
                ['order_no' => $shipment->provider_order_no, 'status' => 'success', 'awb' => 'AWB-BULK-1'],
                ['order_no' => 'KOM-ORDER-2', 'status' => 'failed'],
            ],
        ]),
    ]);
    $this->postJson('/api/v1/admin/komerce-pickups', $pickup, ['Idempotency-Key' => 'bulk-motor'])
        ->assertUnprocessable()->assertJsonValidationErrors('pickup_vehicle');
    $pickup['pickup_vehicle'] = 'Mobil';
    $this->postJson('/api/v1/admin/komerce-pickups', $pickup, ['Idempotency-Key' => 'bulk-mobil'])
        ->assertUnprocessable()->assertJsonValidationErrors('pickup_vehicle');
    Http::assertNothingSent();
    $pickup['pickup_vehicle'] = 'Truk';
    $this->postJson('/api/v1/admin/komerce-pickups', $pickup, ['Idempotency-Key' => 'bulk-truk'])
        ->assertOk()->assertJsonPath('data.0.status', 'SCHEDULED')->assertJsonPath('data.1.status', 'FAILED')
        ->assertJsonPath('data.1.code', 'PROVIDER_PICKUP_REJECTED')->assertJsonPath('message', '1 dari 2 paket berhasil dijadwalkan.');
    Http::assertSent(fn ($request) => $request['pickup_vehicle'] === 'Truk' && count($request['orders']) === 2);
    Http::assertSentCount(1);
    $this->assertDatabaseHas('shipments', ['number' => $shipment->number, 'status' => 'PENDING', 'provider_awb' => 'AWB-BULK-1']);
    $this->assertDatabaseHas('shipments', ['number' => 'SHP-BULK-2', 'status' => 'PENDING', 'provider_awb' => null, 'provider_order_state' => 'CREATED']);
    expect(DB::table('inventory_movements')->where('type', 'SALE')->count())->toBe(0);
});

it('distinguishes an explicit sandbox pickup refusal from an incomplete response and caches the result', function () {
    $shipment = komerceReadyShipment($this);
    Http::fake([
        '*pickup/request*' => Http::sequence()
            ->push([
                'meta' => ['status' => 'success', 'code' => 201],
                'data' => [
                    ['order_no' => $shipment->provider_order_no, 'status' => 'failed', 'awb' => ''],
                ],
            ])
            ->push([
                'meta' => ['status' => 'success', 'code' => 201],
                'data' => [
                    ['order_no' => $shipment->provider_order_no, 'status' => 'success', 'awb' => '   '],
                ],
            ]),
    ]);
    $pickup = [
        'shipment_numbers' => [$shipment->number],
        'pickup_date' => now()->addHours(3)->format('Y-m-d'),
        'pickup_time' => now()->addHours(3)->format('H:i'),
        'pickup_vehicle' => 'Motor',
    ];
    $this->postJson('/api/v1/admin/komerce-pickups', $pickup, ['Idempotency-Key' => 'refused-pickup'])
        ->assertOk()->assertJsonPath('data.0.status', 'FAILED')->assertJsonPath('data.0.code', 'PROVIDER_PICKUP_REJECTED')
        ->assertJsonPath('message', '0 dari 1 paket berhasil dijadwalkan.');
    $this->postJson('/api/v1/admin/komerce-pickups', $pickup, ['Idempotency-Key' => 'refused-pickup'])
        ->assertOk()->assertJsonPath('data.0.status', 'FAILED');
    Http::assertSentCount(1);
    $this->postJson('/api/v1/admin/komerce-pickups', $pickup, ['Idempotency-Key' => 'incomplete-pickup'])
        ->assertOk()->assertJsonPath('data.0.status', 'UNCERTAIN')->assertJsonPath('data.0.code', 'PROVIDER_PICKUP_UNCERTAIN');
    $this->assertDatabaseHas('shipments', [
        'number' => $shipment->number,
        'status' => 'PENDING',
        'provider_order_state' => 'CREATED',
        'provider_awb' => null,
        'shipped_at' => null,
    ]);
    expect(DB::table('inventory_movements')->where('type', 'SALE')->count())->toBe(0);
});

it('calls the Komerce cancel endpoint before cancelling locally and preserves state on refusal', function () {
    $shipment = komerceReadyShipment($this);
    config(['services.komerce.delivery_key' => 'test-only']);
    DB::table('provider_modes')->updateOrInsert(['key' => 'shipping'], ['value' => 'rajaongkir', 'revision' => 2]);
    DB::table('reason_codes')->updateOrInsert(['domain' => 'shipping', 'code' => 'TEST_CANCEL'], ['label' => 'Test cancellation', 'active' => true]);
    Http::fake(function ($request) use ($shipment) {
        expect(DB::table('shipments')->where('number', $shipment->number)->value('status'))->toBe('PENDING');

        return Http::response(['meta' => ['status' => 'success']]);
    });
    $this->postJson('/api/v1/admin/shipments/'.$shipment->number.'/cancellations', ['reason_code' => 'TEST_CANCEL'], ['Idempotency-Key' => 'cancel-provider-first'])
        ->assertOk();
    $this->postJson('/api/v1/admin/shipments/'.$shipment->number.'/cancellations', ['reason_code' => 'TEST_CANCEL'], ['Idempotency-Key' => 'cancel-provider-first'])
        ->assertOk();
    $this->assertDatabaseHas('shipments', ['number' => $shipment->number, 'status' => 'CANCELLED']);
    Http::assertSentCount(1);

});

it('does not call Komerce to cancel a shipment without an idempotency key', function () {
    $shipment = komerceReadyShipment($this);
    DB::table('reason_codes')->updateOrInsert(['domain' => 'shipping', 'code' => 'TEST_CANCEL'], ['label' => 'Test cancellation', 'active' => true]);
    Http::fake();

    $this->postJson('/api/v1/admin/shipments/'.$shipment->number.'/cancellations', ['reason_code' => 'TEST_CANCEL'])
        ->assertUnprocessable();
    $this->assertDatabaseHas('shipments', ['number' => $shipment->number, 'status' => 'PENDING']);
    Http::assertNothingSent();
});

it('cancels an uncertain Komerce shipment locally without an order number', function () {
    $shipment = komerceReadyShipment($this, state: 'UNCERTAIN', orderNo: null);
    DB::table('reason_codes')->updateOrInsert(['domain' => 'shipping', 'code' => 'TEST_CANCEL'], ['label' => 'Test cancellation', 'active' => true]);
    Http::fake();

    $this->postJson('/api/v1/admin/shipments/'.$shipment->number.'/cancellations', ['reason_code' => 'TEST_CANCEL'], ['Idempotency-Key' => 'cancel-uncertain'])
        ->assertOk();
    $this->assertDatabaseHas('shipments', ['id' => $shipment->id, 'status' => 'CANCELLED']);
    Http::assertNothingSent();
});

it('rejects undocumented cancellation fields before calling Komerce', function () {
    $shipment = komerceReadyShipment($this, state: 'CREATED', orderNo: 'KOM-UNKNOWN-FIELDS');
    config(['services.komerce.delivery_key' => 'test-only']);
    DB::table('reason_codes')->updateOrInsert(['domain' => 'shipping', 'code' => 'TEST_CANCEL'], ['label' => 'Test cancellation', 'active' => true]);
    Http::fake();
    $url = '/api/v1/admin/shipments/'.$shipment->number.'/cancellations';

    $this->postJson($url, ['reason_code' => 'TEST_CANCEL', 'surprise' => true], ['Idempotency-Key' => 'cancel-unknown-body'])
        ->assertUnprocessable();
    $this->postJson($url.'?surprise=true', ['reason_code' => 'TEST_CANCEL'], ['Idempotency-Key' => 'cancel-unknown-query'])
        ->assertUnprocessable();
    Http::assertNothingSent();
});

it('preserves local shipment state when Komerce refuses cancellation', function () {
    $other = komerceReadyShipment($this, orderNo: 'KOM-CANCEL-REFUSAL', checkoutKey: 'cancel-refusal');
    DB::table('reason_codes')->updateOrInsert(['domain' => 'shipping', 'code' => 'TEST_CANCEL'], ['label' => 'Test cancellation', 'active' => true]);
    Http::fake(['*orders/cancel*' => Http::response(['meta' => ['status' => 'error', 'message' => 'refused']])]);
    $this->postJson('/api/v1/admin/shipments/'.$other->number.'/cancellations', ['reason_code' => 'TEST_CANCEL'], ['Idempotency-Key' => 'cancel-provider-refused'])
        ->assertStatus(409)->assertJsonPath('code', 'PROVIDER_CANCEL_REFUSED');
    $this->assertDatabaseHas('shipments', ['number' => $other->number, 'status' => 'PENDING']);
    Http::assertSentCount(1);
});

it('rejects shipment cancellation while Komerce order creation is in progress', function () {
    $shipment = komerceReadyShipment($this);
    DB::table('shipments')->where('id', $shipment->id)->update(['provider_order_no' => null, 'provider_order_state' => 'CREATING']);
    DB::table('reason_codes')->updateOrInsert(['domain' => 'shipping', 'code' => 'TEST_CANCEL'], ['label' => 'Test cancellation', 'active' => true]);
    Http::fake();

    $this->postJson('/api/v1/admin/shipments/'.$shipment->number.'/cancellations', ['reason_code' => 'TEST_CANCEL'], ['Idempotency-Key' => 'cancel-creating'])
        ->assertStatus(409)->assertJsonPath('code', 'PROVIDER_REQUEST_IN_PROGRESS');
    Http::assertNothingSent();
});

it('cancels a provider order if the shipment was cancelled before the order response was saved', function () {
    config([
        'services.komerce.delivery_key' => 'test-only',
        'services.komerce.shipper_phone' => '0215550100',
        'services.komerce.shipper_email' => 'warehouse@example.test',
    ]);
    $shipment = komerceReadyShipment($this, orderNo: null, state: 'NONE');
    DB::table('provider_modes')->updateOrInsert(['key' => 'shipping'], ['value' => 'rajaongkir', 'revision' => 2]);
    komerceMapShipmentRegions($shipment, $this->staff->id);
    Http::fake(function ($request) use ($shipment) {
        if (str_ends_with($request->url(), '/orders/store')) {
            DB::table('shipments')->where('id', $shipment->id)->update(['status' => 'CANCELLED']);

            return Http::response(['meta' => ['status' => 'success'], 'data' => ['order_no' => 'KOM-ORPHAN']]);
        }

        return Http::response(['meta' => ['status' => 'success']]);
    });

    $this->postJson('/api/v1/admin/shipments/'.$shipment->number.'/komerce-orders', [], ['Idempotency-Key' => 'cancelled-order-response'])
        ->assertStatus(409)->assertJsonPath('code', 'SHIPMENT_CANCELLED');
    $this->assertDatabaseHas('shipments', [
        'id' => $shipment->id,
        'status' => 'CANCELLED',
        'provider_order_no' => null,
        'provider_order_state' => 'CREATING',
    ]);
    Http::assertSentCount(2);
});

it('reprocesses the same Komerce delivery webhook after history refresh failure', function () {
    config(['services.komerce.delivery_key' => 'test-only']);
    $shipment = komerceReadyShipment($this);
    DB::table('shipments')->where('id', $shipment->id)->update([
        'provider_awb' => 'AWB-RECOVERY',
        'tracking_number' => 'AWB-RECOVERY',
    ]);
    Http::fakeSequence()
        ->push(['message' => 'temporary failure'], 503)
        ->push(['meta' => ['status' => 'success'], 'data' => ['history' => []]]);
    $payload = ['order_no' => 'KOM-ORDER-1', 'cnote' => 'AWB-RECOVERY', 'status' => 'Dikirim'];

    $this->postJson('/api/v1/webhooks/komerce/delivery', $payload)->assertOk();
    $event = DB::table('provider_webhook_events')->where('provider', 'KOMERCE_DELIVERY')->sole();
    expect($event->processed_at)->toBeNull()->and($event->error)->toBe('Provider history refresh failed.');

    $this->postJson('/api/v1/webhooks/komerce/delivery', $payload)->assertOk();
    $event = DB::table('provider_webhook_events')->where('provider', 'KOMERCE_DELIVERY')->sole();
    expect($event->processed_at)->not->toBeNull()->and($event->error)->toBeNull();
    expect(DB::table('shipments')->where('number', $shipment->number)->value('status'))->toBe('PENDING');
    Http::assertSentCount(2);
});

it('ignores a mismatched Komerce webhook AWB and records the event error', function () {
    config(['services.komerce.delivery_key' => 'test-only']);
    $shipment = komerceReadyShipment($this, orderNo: 'KOM-ORDER-SEC1');
    DB::table('shipments')->where('id', $shipment->id)->update([
        'tracking_number' => 'AWB-STORED',
        'provider_awb' => 'AWB-STORED',
    ]);
    Http::fake();
    $payload = ['order_no' => 'KOM-ORDER-SEC1', 'cnote' => 'AWB-UNTRUSTED', 'status' => 'Dikirim'];

    $this->postJson('/api/v1/webhooks/komerce/delivery', $payload)->assertOk();

    $event = DB::table('provider_webhook_events')->where('provider', 'KOMERCE_DELIVERY')->sole();
    expect($event->processed_at)->toBeNull()
        ->and($event->error)->toBe('Provider history refresh failed.');
    $this->assertDatabaseHas('shipments', [
        'id' => $shipment->id,
        'tracking_number' => 'AWB-STORED',
        'provider_awb' => 'AWB-STORED',
        'status' => 'PENDING',
    ]);
    $this->assertDatabaseMissing('tracking_events', ['shipment_id' => $shipment->id]);
    Http::assertNothingSent();
});

it('maps Komerce delivery history statuses and deduplicates webhook retries', function (string $raw, string $expected) {
    config(['services.komerce.delivery_key' => 'test-only']);
    $shipment = komerceReadyShipment($this);
    $awb = 'AWB-HISTORY';
    DB::table('shipments')->where('id', $shipment->id)->update([
        'status' => 'PICKED_UP',
        'tracking_number' => $awb,
        'provider_awb' => $awb,
        'provider_order_state' => 'PICKED_UP',
    ]);
    DB::table('tracking_events')->insert([
        'shipment_id' => $shipment->id,
        'event_key' => 'initial-pickup',
        'normalized_status' => 'PICKED_UP',
        'occurred_at' => now()->subMinutes(5),
        'source' => 'PROVIDER',
        'raw_status' => 'Dijemput',
        'applied' => true,
    ]);
    foreach (DB::table('shipment_items')->where('shipment_id', $shipment->id)->get(['order_item_id']) as $item) {
        DB::table('order_items')->where('id', $item->order_item_id)->update(['shipped_qty' => DB::raw('qty-cancelled_qty')]);
    }
    $orderNo = DB::table('shipments')->where('id', $shipment->id)->value('provider_order_no');
    expect(fn () => app(Tracking::class)->append($shipment->number, 'manual:override', 'DELIVERED', now(), null))
        ->toThrow(ApiProblem::class);
    $event = ['status' => $raw, 'date' => now()->subMinute()->toISOString(), 'desc' => 'Fixture '.$raw];
    if ($raw === 'Delivered') {
        app(Tracking::class)->append($shipment->number, 'provider:'.hash('sha256', json_encode($event, JSON_THROW_ON_ERROR)),
            'UNKNOWN', now()->subMinute(), null, $event['desc'], $raw);
    }
    Http::fake([
        '*history-airway-bill*' => Http::response([
            'meta' => ['status' => 'success'],
            'data' => [
                'history' => [$event],
            ],
        ]),
    ]);
    $payload = ['order_no' => $orderNo, 'cnote' => $awb, 'status' => $raw];
    $this->putJson('/api/v1/webhooks/komerce/delivery', $payload)->assertOk();
    $this->postJson('/api/v1/webhooks/komerce/delivery', $payload)->assertOk();
    $this->assertDatabaseHas('tracking_events', [
        'shipment_id' => $shipment->id,
        'raw_status' => $raw,
        'normalized_status' => $expected,
    ]);
    if ($raw !== 'Dijemput') {
        $this->assertDatabaseHas('shipments', ['id' => $shipment->id, 'status' => $expected]);
    }
    expect(DB::table('provider_webhook_events')->where('provider', 'KOMERCE_DELIVERY')->count())->toBe(1);
    Http::assertSentCount(1);
})->with([
    'pickup' => ['Dijemput', 'PICKED_UP'],
    'in transit' => ['Dikirim', 'IN_TRANSIT'],
    'delivered' => ['Selesai', 'DELIVERED'],
    'returned' => ['Retur', 'RETURNED'],
    'sandbox pickup' => ['Pickup', 'PICKED_UP'],
    'sandbox process' => ['Process', 'IN_TRANSIT'],
    'sandbox delivered' => ['Delivered', 'DELIVERED'],
]);

it('runs the Komerce tracking poll schedule for active shipments', function () {
    config(['services.komerce.delivery_key' => 'test-only']);
    $shipment = komerceReadyShipment($this);
    $awb = 'AWB-POLL';
    DB::table('shipments')->where('id', $shipment->id)->update([
        'status' => 'PICKED_UP',
        'tracking_number' => $awb,
        'provider_awb' => $awb,
        'provider_order_state' => 'PICKED_UP',
    ]);
    DB::table('tracking_events')->insert([
        'shipment_id' => $shipment->id,
        'event_key' => 'poll-initial-pickup',
        'normalized_status' => 'PICKED_UP',
        'occurred_at' => now()->subMinutes(5),
        'source' => 'PROVIDER',
        'raw_status' => 'Dijemput',
        'applied' => true,
    ]);
    Http::fake([
        '*history-airway-bill*' => Http::response([
            'meta' => ['status' => 'success'],
            'data' => [
                'history' => [
                    [
                        'status' => 'Dikirim',
                        'date' => now()->subMinute()->toISOString(),
                        'desc' => 'Poll fixture',
                    ],
                ],
            ],
        ]),
    ]);
    $event = collect(app(Schedule::class)->events())
        ->first(fn ($scheduled) => $scheduled->description === 'shipping:poll-komerce-tracking');

    expect($event)->not->toBeNull();
    $event->run(app());
    $this->assertDatabaseHas('shipments', ['id' => $shipment->id, 'status' => 'IN_TRANSIT']);
    Http::assertSentCount(1);
});

function komerceReadyShipment(
    object $test,
    string $state = 'CREATED',
    ?string $orderNo = 'KOM-ORDER-1',
    string $packing = 'READY_FOR_DISPATCH',
    int $quantity = 1,
    int $coverageStart = 0,
    string $checkoutKey = 'komerce-order',
    bool $paid = true,
    string $quoteProvider = 'KOMERCE',
    bool $simulation = false,
    int $cashback = 0,
): object {
    config(['services.komerce.delivery_key' => 'test-only']);
    DB::table('provider_modes')->updateOrInsert(['key' => 'shipping'], ['value' => 'rajaongkir', 'revision' => 1]);
    ($test->login)($test->buyer);
    app(CustomerCart::class)->set($test->buyer->id, array_merge($test->rts, ['qty' => $quantity]));
    $body = $test->body;
    $body['cart_version'] = (int) DB::table('carts')->where('user_id', $test->buyer->id)->value('version');
    [$body] = ($test->finalQuote)($body);
    ($test->confirm)($body, $checkoutKey)->assertCreated();
    $order = DB::table('orders')->where('user_id', $test->buyer->id)->orderByDesc('id')->firstOrFail();
    if ($paid) {
        DB::transaction(function () use ($order) {
            app(StockReservations::class)->commit($order->id, 1);
            DB::table('orders')->where('id', $order->id)->update(['status' => 'CONFIRMED', 'payment_status' => 'PAID']);
            DB::table('invoices')->where('order_id', $order->id)->update(['status' => 'PAID']);
        });
    } else {
        DB::table('orders')->where('id', $order->id)->update(['status' => 'CONFIRMED', 'payment_status' => 'UNPAID']);
    }
    DB::table('provider_modes')->updateOrInsert(['key' => 'shipping'], ['value' => 'rajaongkir', 'revision' => 1]);

    DB::table('couriers')->updateOrInsert(['code' => 'KOMERCE_TEST'], ['name' => 'Komerce', 'active' => true]);
    $courier = DB::table('couriers')->where('code', 'KOMERCE_TEST')->value('id');
    DB::table('courier_services')->updateOrInsert(['courier_id' => $courier, 'code' => 'REG'], ['name' => 'Reguler', 'active' => true]);
    $service = DB::table('courier_services')->where(['courier_id' => $courier, 'code' => 'REG'])->value('id');
    $freight = DB::table('provider_freights')->insertGetId([
        'quote_id' => 'KOM-QUOTE-'.Str::ulid(),
        'origin_code' => '300000',
        'destination_code' => '300000',
        'weight_g' => 500,
        'service_id' => $service,
        'price' => 10000,
        'handling_fee' => 0,
        'provider_details' => json_encode([
            'shipping_name' => 'KOMERCE_TEST',
            'shipping_type' => 'REG',
            'shipping_cost' => 10000,
            'shipping_cashback' => $cashback,
            'service_fee' => 0,
            'simulation' => $simulation,
        ]),
        'fetched_at' => now(),
        'amount' => 10000,
        'eta_min_days' => 1,
        'eta_max_days' => 3,
        'expires_at' => now()->addDay(),
        'provider' => $quoteProvider,
    ]);
    $item = DB::table('order_items')->where('order_id', $order->id)->sole();
    $shipmentId = DB::table('shipments')->insertGetId([
        'number' => 'SHP-KOMERCE-'.DB::table('shipments')->count().'-'.substr((string) Str::ulid(), -6),
        'order_id' => $order->id,
        'warehouse_id' => DB::table('warehouses')->value('id'),
        'status' => 'PENDING',
        'packing_status' => $packing,
        'weight_g' => $item->weight_g,
        'service_id' => $service,
        'provider_freight_id' => $freight,
        'carrier_id' => $courier,
        'carrier_label' => 'Komerce',
        'service_code' => 'REG',
        'shipping_amount' => 10000,
        'eta_min_days' => 1,
        'eta_max_days' => 3,
        'provider' => 'KOMERCE',
        'provider_order_no' => $orderNo,
        'provider_order_state' => $state,
    ]);
    DB::table('shipment_items')->insert([
        'public_id' => (string) Str::ulid(),
        'shipment_id' => $shipmentId,
        'order_item_id' => $item->id,
        'qty' => $quantity,
        'coverage_start' => $coverageStart,
    ]);
    ($test->staffSession)();

    return DB::table('shipments')->where('id', $shipmentId)->firstOrFail();
}

function komerceMapShipmentRegions(object $shipment, int $actor): void
{
    $warehouse = DB::table('warehouses')->where('id', $shipment->warehouse_id)->firstOrFail();
    $destination = DB::table('order_addresses')->where('order_id', $shipment->order_id)->value('district_id');
    foreach (array_unique([$warehouse->district_id, $destination]) as $index => $region) {
        DB::table('komerce_destinations')->updateOrInsert(
            ['region_id' => $region],
            ['destination_id' => (string) (300000 + $index), 'label' => 'Wilayah '.($index + 1), 'mapped_by' => $actor, 'mapped_at' => now()],
        );
    }
}

it('recovers failed tracking, ignores provider replays and completes only after the last delivery window', function () {
    ($this->login)($this->buyer);
    app(CustomerCart::class)->set($this->buyer->id, $this->rts);
    [$body] = ($this->finalQuote)($this->body);
    ($this->confirm)($body)->assertCreated();
    $o = DB::table('orders')->sole();
    DB::transaction(function () use ($o) {
        app(StockReservations::class)->commit($o->id, 1);
        DB::table('orders')->where('id', $o->id)->update(['status' => 'CONFIRMED', 'payment_status' => 'PAID']);
        DB::table('invoices')->update(['status' => 'PAID']);
    });
    ($this->staffSession)();
    $p = ($this->plan)();
    $p['items'][0]['qty'] = 2;
    $n = ($this->write)('admin/shipments', $p)->assertOk()->json('data.number');
    ($this->pack)($n, $o->number);
    ($this->write)("admin/shipments/$n/dispatches", ['service_code' => 'REG', 'tracking_number' => 'ABC'])->assertOk();
    $this->travel(5)->minutes();
    $failedAt = now();
    $track = "admin/shipments/$n/tracking-events";
    ($this->write)($track, ['status' => 'FAILED', 'occurred_at' => $failedAt->toISOString(), 'note' => 'Penerima belum tersedia'])->assertOk()->assertJsonPath('data.status', 'FAILED');
    $this->travel(1)->minutes();
    $events = [
        ['id' => 'old', 'status' => 'delivered', 'at' => $failedAt->copy()->subMinute()->toISOString()],
        ['id' => 'x', 'status' => 'unknown-code', 'at' => now()->toISOString()],
        ['id' => 'retry', 'status' => 'transit', 'at' => now()->toISOString()],
        ['id' => 'retry', 'status' => 'transit', 'at' => now()->toISOString()],
    ];
    $poll = app(PollTracking::class);
    $carrier = DB::table('shipments')->sole()->carrier_id;
    $poll->run(new FakeTrackingProvider(['ABC' => ['events' => [], 'retry_after' => 10]]), $carrier);
    $fake = new FakeTrackingProvider(['ABC' => ['events' => $events]]);
    $poll->run($fake, $carrier);
    expect(DB::table('shipments')->sole()->status)->toBe('FAILED');
    $this->travel(11)->seconds();
    $poll->run($fake, $carrier);
    $poll->run($fake, $carrier);
    expect(DB::table('shipments')->sole()->status)->toBe('IN_TRANSIT')
        ->and(DB::table('tracking_events')->where('source', 'PROVIDER')->count())->toBe(3);
    $delivered = ['status' => 'DELIVERED', 'occurred_at' => now()->toISOString()];
    ($this->write)($track, $delivered, 'delivery')->assertOk();
    ($this->write)($track, $delivered, 'delivery')->assertOk();
    expect(DB::table('order_items')->sole()->delivered_qty)->toBe(2)
        ->and(DB::table('orders')->sole()->fulfillment_status)->toBe('DELIVERED');
    app(CompleteDeliveredOrders::class)->run();
    expect(DB::table('orders')->sole()->status)->toBe('CONFIRMED');
    $this->travel(73)->hours();
    DB::table('order_transition_holds')->insert(['order_id' => $o->id, 'kind' => 'DISPUTE', 'source_ref' => 'test']);
    app(CompleteDeliveredOrders::class)->run();
    expect(DB::table('orders')->sole()->status)->toBe('CONFIRMED');
    DB::table('order_transition_holds')->where('source_ref', 'test')->delete();
    app(CompleteDeliveredOrders::class)->run();
    app(CompleteDeliveredOrders::class)->run();
    expect(DB::table('orders')->sole()->status)->toBe('COMPLETED')
        ->and(DB::table('outbox_events')->where('event_type', 'OrderCompleted')->count())->toBe(1);
});

it('limits claims to delivered shipment units, restocks once and waits for a delivered replacement', function () {
    DB::table('reason_codes')->insert(['code' => 'DAMAGED', 'domain' => 'returns', 'label' => 'Damaged item']);
    ($this->login)($this->buyer);
    app(CustomerCart::class)->set($this->buyer->id, $this->rts);
    [$body] = ($this->finalQuote)($this->body);
    ($this->confirm)($body)->assertCreated();
    $o = DB::table('orders')->sole();
    DB::transaction(function () use ($o) {
        app(StockReservations::class)->commit($o->id, 1);
        DB::table('orders')->update(['status' => 'CONFIRMED', 'payment_status' => 'PAID']);
        DB::table('invoices')->update(['status' => 'PAID']);
    });
    ($this->staffSession)();
    $plan = ($this->plan)();
    $plan['items'][0]['qty'] = 2;
    $n = ($this->write)('admin/shipments', $plan)->assertOk()->json('data.number');
    ($this->pack)($n, $o->number);
    ($this->write)("admin/shipments/$n/dispatches", ['service_code' => 'REG', 'tracking_number' => 'ORIGINAL'])->assertOk();
    $this->travel(1)->minutes();
    ($this->write)("admin/shipments/$n/tracking-events", ['status' => 'DELIVERED', 'occurred_at' => now()->toISOString()])->assertOk();
    ($this->login)($this->buyer);
    $item = DB::table('shipment_items')->sole()->public_id;
    $claim = ['order_number' => $o->number, 'shipment_number' => $n, 'reason_code' => 'DAMAGED', 'items' => [['shipment_item_id' => $item, 'qty' => 1]]];
    $number = ($this->write)('returns', $claim)->assertCreated()->json('data.number');
    $secondNumber = ($this->write)('returns', $claim)->assertCreated()->json('data.number');
    ($this->write)('returns', $claim)->assertConflict()->assertJsonPath('code', 'QUANTITY_CONFLICT');
    ($this->staffSession)();
    $this->getJson('/api/v1/admin/returns?customer_id='.$this->buyer->id)->assertOk()->assertJsonPath('meta.total', 2);
    $this->getJson('/api/v1/admin/returns?customer_id='.$this->staff->id)->assertOk()->assertJsonPath('meta.total', 0);
    ($this->write)("admin/returns/$number/reviews", ['decision' => 'START'])->assertOk();
    ($this->write)("admin/returns/$number/reviews", ['decision' => 'REJECT', 'reason_code' => 'DAMAGED'])->assertOk();
    ($this->login)($this->buyer);
    $number = ($this->write)('returns', $claim)->assertCreated()->json('data.number');
    $this->assertDatabaseHas('return_items', ['return_id' => DB::table('returns')->where('number', $number)->value('id'), 'unit_coverage' => '{[0,1)}']);
    $this->travel(49)->hours();
    ($this->login)($this->buyer);
    ($this->write)('returns', $claim)->assertConflict()->assertJsonPath('code', 'RETURN_WINDOW_CLOSED');
    ($this->login)(User::factory()->create());
    $this->getJson("/api/v1/returns/$number")->assertNotFound();
    ($this->staffSession)();
    $case = "admin/returns/$number";
    ($this->write)("$case/reviews", ['decision' => 'START'])->assertOk();
    ($this->write)("$case/reviews", ['decision' => 'APPROVE'])->assertConflict();
    foreach (['a', 'b'] as $digest) {
        $ref = (string) Str::ulid();
        DB::table('stored_files')->insert(['public_id' => $ref, 'owner_type' => 'return', 'owner_id' => DB::table('returns')->where('number', $number)->sole()->id, 'collection' => 'return_evidence', 'uploaded_by' => $this->buyer->id, 'status' => 'READY', 'object_key' => 'return/'.$ref, 'mime' => 'image/png', 'size_bytes' => 10, 'sha256' => str_repeat($digest, 64)]);
    }
    ($this->write)("$case/reviews", ['decision' => 'APPROVE'])->assertOk();
    ($this->write)("$case/reviews", ['decision' => 'GIVE_INSTRUCTIONS', 'instructions' => 'Return to warehouse within 7 days'])->assertOk();
    ($this->login)($this->buyer);
    ($this->write)("returns/$number/dispatches", ['tracking_number' => 'RET'])->assertOk();
    ($this->staffSession)();
    ($this->write)("$case/receipts", [])->assertForbidden();
    $this->staff->givePermissionTo('returns.return.inspect');
    ($this->write)("$case/receipts", [])->assertOk();
    $inspect = ['result' => 'ACCEPT', 'note' => 'Sealed and intact', 'items' => [['shipment_item_id' => $item, 'accepted_qty' => 1, 'disposition' => 'RESTOCK']]];
    ($this->write)("$case/inspections", $inspect, 'inspect')->assertOk();
    ($this->write)("$case/inspections", $inspect, 'inspect')->assertOk();
    ($this->write)("$case/inspections", $inspect)->assertConflict();
    expect(DB::table('inventory_movements')->where('type', 'RETURN')->sum('on_hand_delta'))->toEqual(1);
    // A declined financial resolution still permits CS to arrange a replacement.
    $return = DB::table('returns')->where('number', $number)->sole();
    DB::table('returns')->where('id', $return->id)->update(['resolution' => 'REFUND']);
    $refundId = DB::table('refunds')->insertGetId([
        'number' => 'RFD-DECLINED',
        'return_id' => $return->id,
        'order_id' => $o->id,
        'requested_by' => $this->staff->id,
        'reason_id' => $return->reason_id,
        'kind' => 'ITEM',
        'requested_amount' => 1,
        'cancel_order' => false,
        'status' => 'UNDER_REVIEW',
    ]);
    ($this->write)("$case/resolutions", ['resolution' => 'REPLACEMENT', 'note' => 'Exchange'])->assertConflict();
    DB::table('refunds')->where('id', $refundId)->update(['status' => 'REJECTED']);
    $decision = ['resolution' => 'REPLACEMENT', 'note' => 'Exchange'];
    $replacement = ($this->write)("$case/resolutions", $decision)->assertOk()->assertJsonPath('data.status', 'ACCEPTED')->json('data.replacement_number');
    ($this->write)("$case/resolutions", $decision)->assertOk()->assertJsonPath('data.replacement_number', $replacement);
    ($this->pack)($replacement, $o->number);
    $dispatch = fn ($shipment, $tracking) => ($this->write)("admin/shipments/$shipment/dispatches", ['service_code' => 'REG', 'tracking_number' => $tracking]);
    $dispatch($replacement, 'REPL')->assertConflict();
    $secondCase = "admin/returns/$secondNumber";
    // Start with a second independently accepted claim on the same delivery.
    $secondReturn = DB::table('returns')->where('number', $secondNumber)->sole();
    DB::table('returns')->where('id', $secondReturn->id)->update(['status' => 'ACCEPTED']);
    DB::table('return_items')->where('return_id', $secondReturn->id)->update(['accepted_qty' => 1, 'disposition' => 'NO_RECEIPT']);
    $secondPackage = ($this->write)("$secondCase/resolutions", $decision)->assertOk()->json('data.replacement_number');
    $this->assertDatabaseHas('shipment_items', ['shipment_id' => DB::table('shipments')->where('number', $secondPackage)->value('id'), 'coverage_start' => 1, 'replacement_coverage' => '{[1,2)}']);
    ($this->pack)($secondPackage, $o->number);
    DB::table('order_transition_holds')->insert(['order_id' => $o->id, 'kind' => 'PROOF_REVIEW', 'source_ref' => 'another-payment']);
    $dispatch($replacement, 'REPL')->assertConflict();
    DB::table('order_transition_holds')->where('source_ref', 'another-payment')->delete();
    $dispatch($secondPackage, 'REPL2')->assertOk();
    ($this->write)("admin/shipments/$replacement/dispatches", ['service_code' => 'REG', 'tracking_number' => 'REPL'])->assertOk();
    $this->travel(1)->minutes();
    ($this->write)("admin/shipments/$replacement/tracking-events", ['status' => 'DELIVERED', 'occurred_at' => now()->toISOString()])->assertOk();
    ($this->write)("$case/resolutions", $decision)->assertOk()->assertJsonPath('data.status', 'RESOLVED');
    ($this->write)("admin/shipments/$secondPackage/tracking-events", ['status' => 'DELIVERED', 'occurred_at' => now()->toISOString()])->assertOk();
    ($this->write)("$secondCase/resolutions", $decision)->assertOk()->assertJsonPath('data.status', 'RESOLVED');
    expect(DB::table('order_items')->sole()->delivered_qty)->toBe(2)
        ->and(DB::table('inventory_movements')->where('type', 'REPLACEMENT')->sum('on_hand_delta'))->toEqual(-2)
        ->and(DB::table('order_transition_holds')->exists())->toBeFalse();
});

it('lists packages with customer names and creation timestamps for staff', function () {
    ($this->login)($this->buyer);
    app(CustomerCart::class)->set($this->buyer->id, $this->rts);
    [$body] = ($this->finalQuote)($this->body);
    ($this->confirm)($body)->assertCreated();
    $o = DB::table('orders')->sole();
    ($this->staffSession)();
    DB::transaction(function () use ($o) {
        app(StockReservations::class)->commit($o->id, 1);
        DB::table('orders')->where('id', $o->id)->update(['status' => 'CONFIRMED', 'payment_status' => 'PAID']);
        DB::table('invoices')->update(['status' => 'PAID']);
    });
    $number = ($this->write)('admin/shipments', ($this->plan)(), 'one')->assertOk()->json('data.number');
    $row = $this->getJson('/api/v1/admin/shipments')->assertOk()->json('data.0');
    expect($row['number'])->toBe($number)->and($row['customer_name'])->toBe('Buyer')
        ->and($row['created_at'])->toContain('T')->toEndWith('Z')
        ->and($row['order_number'])->toBe($o->number);
});
