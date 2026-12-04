<?php

use App\Models\User;
use App\Modules\Cart\CustomerCart;
use App\Modules\Identity\Sessions\DeviceSessions;
use App\Modules\Inventory\StockExpiry;
use App\Modules\Inventory\StockReservations;
use App\Modules\Payments\BankAccounts;
use App\Modules\Payments\KomercePaymentLifecycle;
use App\Modules\Payments\PaymentFlow;
use App\Support\Http\ApiProblem;
use Database\Seeders\PermissionSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Concurrency;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Checkout\PreparesCheckout;

uses(DatabaseTruncation::class, PreparesCheckout::class);

beforeEach(function () {
    $this->prepareCheckout();
    $this->rts['qty'] = 1;
    DB::table('product_variants')->where('sku', 'A1')->update(['rts_price_amount' => 13500]);
    ($this->login)($this->buyer);
    app(CustomerCart::class)->set($this->buyer->id, $this->rts);
    [$quote] = ($this->finalQuote)($this->body);
    ($this->confirm)($quote)->assertCreated();
    $this->invoice = DB::table('invoices')->sole();
    $this->bank = DB::transaction(fn () => BankAccounts::save(null, ['code' => 'MAIN', 'bank_code' => 'BANK', 'account_number' => '123456789', 'holder_name' => 'Shop', 'active' => true], $this->buyer->id));
    $this->write = fn (string $url, array $body = [], ?string $key = null) => $this->postJson('/api/v1/'.$url, $body, ['Idempotency-Key' => $key ?? (string) Str::uuid()]);
    $this->intent = ['invoice_numbers' => [$this->invoice->number], 'bank_account_code' => 'MAIN'];
    $this->open = fn () => ($this->write)('payments', $this->intent)->assertOk()->json('data.number');
    $this->file = function (string $payment, string $status = 'READY') {
        $file = (string) Str::ulid();
        DB::table('stored_files')->insert(['public_id' => $file, 'owner_type' => 'payment', 'owner_id' => DB::table('payments')->where('number', $payment)->value('id'),
            'collection' => 'payment_proof', 'uploaded_by' => $this->buyer->id, 'status' => $status, 'object_key' => 'proof/'.$file, 'mime' => 'image/png', 'size_bytes' => 100, 'sha256' => str_repeat('a', 64)]);

        return $file;
    };
    $this->finance = function () {
        $this->seed(PermissionSeeder::class);
        config(['sanctum.stateful' => ['localhost', 'admin.localhost'], 'auth.admin_url' => 'http://admin.localhost']);
        $staff = User::factory()->staff()->create(['two_factor_confirmed_at' => now()])->refresh();
        $staff->assignRole('finance');
        $this->actingAs($staff)->withHeader('Origin', 'http://admin.localhost')->withSession([DeviceSessions::SURFACE_KEY => 'STAFF', 'staff.version' => $staff->staff_session_version, 'staff.started' => now()->timestamp, 'staff.seen' => now()->timestamp]);

        return $staff;
    };
});

function komerceFixture(string $name): array
{
    return json_decode(file_get_contents(__DIR__.'/../../Fixtures/komerce/'.$name), true, flags: JSON_THROW_ON_ERROR);
}

function createKomerceIntent(object $test, string $type = 'va'): array
{
    config(['services.komerce.payment_key' => 'fake-payment-key']);
    DB::table('provider_modes')->updateOrInsert(['key' => 'payment'], ['value' => 'rajaongkir', 'revision' => 1]);
    $invoice = DB::table('invoices')->where('number', $test->invoice->number)->firstOrFail();
    Cache::forget('komerce.payment.methods');
    $response = ($test->write)('payments', [
        'invoice_numbers' => [$invoice->number],
        'payment_type' => $type,
        ...($type === 'va' ? ['channel_code' => 'BCA'] : []),
    ], 'gateway-'.$type.'-'.Str::uuid())->assertOk();

    return [$response->json('data.number'), $response->json('data.external_ref')];
}

it('freezes encrypted instructions, derives the amount and isolates intents and account details', function () {
    $this->getJson('/api/v1/bank-accounts')->assertOk()->assertJsonMissingPath('data.0.account_number');
    ($this->write)('payments', $this->intent + ['amount' => 1])->assertUnprocessable();
    $result = ($this->write)('payments', $this->intent, 'open')->assertOk()->assertJsonPath('data.amount', $this->invoice->total_amount)->assertJsonPath('data.account_number', '123456789');
    $number = $result->json('data.number');
    DB::transaction(fn () => BankAccounts::save($this->bank->id, ['account_number' => '987654321'], $this->buyer->id));
    expect(DB::table('bank_accounts')->value('account_ref_ciphertext'))->not->toContain('987654321');
    ($this->write)('payments', $this->intent, 'open')->assertOk()->assertJsonPath('data.number', $number);
    ($this->write)('payments', $this->intent)->assertConflict();
    $this->getJson('/api/v1/payments/'.$number)->assertJsonPath('data.account_number', '123456789');
    ($this->login)(User::factory()->create());
    $this->getJson('/api/v1/payments/'.$number)->assertNotFound();
    ($this->write)('payments', $this->intent)->assertNotFound();
    ($this->write)("payments/$number/cancellations")->assertNotFound();
});

it('filters Komerce payment methods by amount and validates callback HMAC against the exact raw body', function () {
    config([
        'services.komerce.payment_key' => 'fake-payment-key',
        'services.komerce.callback_key' => 'fake-callback-key',
        'services.komerce.payment_base_url' => 'https://api-sandbox.collaborator.komerce.id/user',
    ]);
    DB::table('provider_modes')->updateOrInsert(['key' => 'payment'], ['value' => 'rajaongkir', 'revision' => 0]);
    Cache::forget('komerce.payment.methods');
    Http::fake(['*' => Http::response(['data' => [
        ['payment_type' => 'va', 'display_name' => 'Bank Test', 'bank_code' => 'TEST', 'logo_url' => 'https://example.test/bank.svg', 'min_amount' => 10000, 'max_amount' => 999999999, 'currency' => 'IDR'],
        ['payment_type' => 'qris', 'display_name' => 'QRIS', 'bank_code' => '', 'logo_url' => 'https://example.test/qris.svg', 'min_amount' => 1000, 'max_amount' => 9999999, 'currency' => 'IDR'],
    ]])]);
    $this->getJson('/api/v1/payment-methods?amount=5000')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.payment_type', 'qris');

    $raw = '{ "data": { "payment_id": "unknown-payment", "status": "PAID" } }';
    $signature = hash_hmac('sha256', $raw, 'fake-callback-key');
    $this->call('POST', '/api/v1/webhooks/komerce/payments', [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_X_CALLBACK_API_KEY' => hash_hmac('sha256', '{"data":{"payment_id":"unknown-payment","status":"PAID"}}', 'fake-callback-key'),
    ], $raw)->assertUnauthorized();
    expect(DB::table('provider_webhook_events')->count())->toBe(0);

    $this->call('POST', '/api/v1/webhooks/komerce/payments', [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_X_CALLBACK_API_KEY' => $signature,
    ], $raw)->assertOk();
    $this->call('POST', '/api/v1/webhooks/komerce/payments', [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_X_CALLBACK_API_KEY' => $signature,
    ], $raw)->assertOk();
    expect(DB::table('provider_webhook_events')->where('provider', 'KOMERCE_PAYMENT')->count())->toBe(1);
});

it('creates BCA VA and QRIS through gateway mode and returns encrypted instruction snapshots', function () {
    config(['services.komerce.payment_key' => 'fake-payment-key']);
    DB::table('provider_modes')->updateOrInsert(['key' => 'payment'], ['value' => 'rajaongkir', 'revision' => 1]);
    ($this->login)($this->buyer);
    $cart = $this->rts;
    $cart['cart_version'] = (int) (DB::table('carts')->where(['user_id' => $this->buyer->id, 'status' => 'ACTIVE'])->value('version') ?? 0);
    app(CustomerCart::class)->set($this->buyer->id, $cart);
    $body = $this->body;
    $body['cart_version'] = (int) DB::table('carts')->where(['user_id' => $this->buyer->id, 'status' => 'ACTIVE'])->value('version');
    [$checkout] = ($this->finalQuote)($body);
    ($this->confirm)($checkout, 'second-gateway-order')->assertCreated();
    $secondInvoice = DB::table('invoices')->orderByDesc('id')->firstOrFail();

    Cache::forget('komerce.payment.methods');
    $methods = komerceFixture('methods.json');
    $va = komerceFixture('documented-create-va.json');
    $qris = komerceFixture('documented-create-qris.json');
    Http::fake(function ($request) use ($methods, $va, $qris) {
        if (str_ends_with(parse_url($request->url(), PHP_URL_PATH), '/methods')) {
            return Http::response($methods);
        }
        if (str_ends_with(parse_url($request->url(), PHP_URL_PATH), '/payment/create')) {
            return Http::response($request->data()['payment_type'] === 'qris' ? $qris : $va);
        }

        return Http::response([], 404);
    });

    $vaPayment = ($this->write)('payments', ['invoice_numbers' => [$this->invoice->number], 'payment_type' => 'va', 'channel_code' => 'BCA'], 'gateway-va')
        ->assertOk()->assertJsonPath('data.external_ref', 'PAYMENT-VA-FIXTURE')
        ->assertJsonPath('data.account_number', 'FIXTURE-VA-NUMBER')->assertJsonPath('data.payment_url', 'https://pay-sandbox.komerce.id/fixture');
    $qrisPayment = ($this->write)('payments', ['invoice_numbers' => [$secondInvoice->number], 'payment_type' => 'qris'], 'gateway-qris')
        ->assertOk()->assertJsonPath('data.external_ref', 'PAYMENT-QRIS-FIXTURE')
        ->assertJsonPath('data.qr_string', 'FIXTURE-QRIS-PAYLOAD');

    expect(DB::table('payments')->where('number', $vaPayment->json('data.number'))->value('instruction_snapshot_ciphertext'))->not->toContain('FIXTURE-VA-NUMBER')
        ->and(DB::table('payments')->where('number', $qrisPayment->json('data.number'))->value('instruction_snapshot_ciphertext'))->not->toContain('FIXTURE-QRIS-PAYLOAD');
    $vaDeadline = min(Carbon::parse($this->invoice->due_at)->timestamp, Carbon::parse(
        DB::table('orders')->where('id', $this->invoice->order_id)->value('payment_due_at')
    )->timestamp);
    expect(Carbon::parse(DB::table('payments')->where('number', $vaPayment->json('data.number'))->value('expires_at'))->timestamp)->toBe($vaDeadline);
    Http::assertSent(fn ($request) => str_ends_with(parse_url($request->url(), PHP_URL_PATH), '/payment/create')
        && $request->data()['payment_type'] === 'bank_transfer'
        && $request->data()['expiry_duration'] === 3600);
    Http::assertSentCount(3);
});

it('limits QRIS local expiry and exposes provider expiry when the invoice deadline is later', function () {
    DB::table('settings')->where('key', 'inventory.reservation_ttl_minutes')->update(['value' => 180]);
    $cart = $this->rts;
    $cart['cart_version'] = (int) (DB::table('carts')->where(['user_id' => $this->buyer->id, 'status' => 'ACTIVE'])->value('version') ?? 0);
    app(CustomerCart::class)->set($this->buyer->id, $cart);
    $body = $this->body;
    $body['cart_version'] = (int) DB::table('carts')->where(['user_id' => $this->buyer->id, 'status' => 'ACTIVE'])->value('version');
    [$checkout] = ($this->finalQuote)($body);
    ($this->confirm)($checkout, 'long-deadline-qris-order')->assertCreated();
    $this->invoice = DB::table('invoices')->orderByDesc('id')->firstOrFail();

    config(['services.komerce.payment_key' => 'fake-payment-key']);
    $created = komerceFixture('documented-create-qris.json');
    $providerExpiry = now()->addMinutes(4)->toISOString();
    $created['data']['expires_at'] = $providerExpiry;
    Cache::forget('komerce.payment.methods');
    Http::fake([
        '*api/v1/user/methods' => Http::response(komerceFixture('methods.json')),
        '*api/v1/user/payment/create' => Http::response($created),
    ]);

    [$number] = createKomerceIntent($this, 'qris');
    $detail = $this->getJson('/api/v1/payments/'.$number)->assertOk()->json('data');
    expect(DB::table('payments')->where('number', $number)->value('channel'))->toBe('QRIS')
        ->and(Carbon::parse($detail['expires_at'])->timestamp)->toBe(Carbon::parse($providerExpiry)->timestamp)
        ->and(Carbon::parse($detail['expires_at'])->timestamp)->toBeLessThanOrEqual(now()->addMinutes(5)->timestamp)
        ->and(Carbon::parse($detail['provider_expires_at'])->timestamp)->toBe(Carbon::parse($providerExpiry)->timestamp)
        ->and(Carbon::parse($this->invoice->due_at)->timestamp)
        ->toBeGreaterThan(now()->addHours(2)->timestamp);
});

it('filters gateway methods at the provider minimum and maximum amounts', function () {
    config(['services.komerce.payment_key' => 'fake-payment-key']);
    DB::table('provider_modes')->updateOrInsert(['key' => 'payment'], ['value' => 'rajaongkir', 'revision' => 1]);
    Http::fake(['*api/v1/user/methods' => Http::response(komerceFixture('methods.json'))]);
    Cache::forget('komerce.payment.methods');

    $belowVaMinimum = $this->getJson('/api/v1/payment-methods?amount=9999')->assertOk()->json('data');
    $atVaMinimum = $this->getJson('/api/v1/payment-methods?amount=10000')->assertOk()->json('data');
    $atQrisMinimum = $this->getJson('/api/v1/payment-methods?amount=1000')->assertOk()->json('data');
    $atQrisMaximum = $this->getJson('/api/v1/payment-methods?amount=9999999')->assertOk()->json('data');
    $aboveQrisMaximum = $this->getJson('/api/v1/payment-methods?amount=10000000')->assertOk()->json('data');

    expect(collect($belowVaMinimum)->where('payment_type', 'va'))->toBeEmpty()
        ->and(collect($atVaMinimum)->where('payment_type', 'va')->pluck('bank_code'))->toContain('BCA')
        ->and(collect($atQrisMinimum)->where('payment_type', 'qris'))->toHaveCount(1)
        ->and(collect($atQrisMaximum)->where('payment_type', 'qris'))->toHaveCount(1)
        ->and(collect($aboveQrisMaximum)->where('payment_type', 'qris'))->toBeEmpty();
});

it('marks a provider failure cancelled, replays the same idempotency result and leaves the invoice payable', function () {
    config(['services.komerce.payment_key' => 'fake-payment-key']);
    DB::table('provider_modes')->updateOrInsert(['key' => 'payment'], ['value' => 'rajaongkir', 'revision' => 1]);
    $methods = komerceFixture('methods.json');
    $error = komerceFixture('sandbox-create-error.json');
    $created = komerceFixture('documented-create-va.json');
    $createCount = 0;
    Cache::forget('komerce.payment.methods');
    Http::fake(function ($request) use ($methods, $error, $created, &$createCount) {
        if (str_ends_with(parse_url($request->url(), PHP_URL_PATH), '/methods')) {
            return Http::response($methods);
        }
        if (str_ends_with(parse_url($request->url(), PHP_URL_PATH), '/payment/create')) {
            $createCount++;

            return $createCount === 1 ? Http::response($error, 500) : Http::response($created);
        }

        return Http::response([], 404);
    });
    $request = ['invoice_numbers' => [$this->invoice->number], 'payment_type' => 'va', 'channel_code' => 'BCA'];
    $this->postJson('/api/v1/payments', $request, ['Idempotency-Key' => 'gateway-failure'])
        ->assertStatus(502)->assertJsonPath('code', 'PAYMENT_PROVIDER_FAILED');
    $failed = DB::table('payments')->firstOrFail();
    $this->assertDatabaseHas('payments', ['id' => $failed->id, 'status' => 'CANCELLED']);
    $this->postJson('/api/v1/payments', $request, ['Idempotency-Key' => 'gateway-failure'])
        ->assertStatus(502)->assertJsonPath('code', 'PAYMENT_PROVIDER_FAILED');
    Http::assertSentCount(2);

    $this->postJson('/api/v1/payments', $request, ['Idempotency-Key' => 'gateway-retry'])
        ->assertOk()->assertJsonPath('data.status', 'UNPAID');
    Http::assertSentCount(3);
    expect(DB::table('payments')->where('status', 'CANCELLED')->count())->toBe(1)
        ->and(DB::table('payments')->where('status', 'UNPAID')->count())->toBe(1);
});

it('uses the short local expiry thresholds for VA and QRIS', function () {
    config(['services.komerce.payment_key' => 'fake-payment-key']);
    DB::table('provider_modes')->updateOrInsert(['key' => 'payment'], ['value' => 'rajaongkir', 'revision' => 1]);
    $orderDue = DB::table('orders')->where('id', $this->invoice->order_id)->value('payment_due_at');
    $deadline = min(Carbon::parse($this->invoice->due_at)->timestamp, Carbon::parse($orderDue)->timestamp);
    $this->travelTo(Carbon::createFromTimestamp($deadline)->subMinutes(4));
    Http::fake(['*api/v1/user/methods' => Http::response(komerceFixture('methods.json'))]);
    Cache::forget('komerce.payment.methods');

    $this->postJson('/api/v1/payments', ['invoice_numbers' => [$this->invoice->number], 'payment_type' => 'va', 'channel_code' => 'BCA'], ['Idempotency-Key' => 'expiring-va'])
        ->assertStatus(409)->assertJsonPath('code', 'INVOICE_EXPIRING');
    $this->travelTo(Carbon::createFromTimestamp($deadline)->subSeconds(30));
    $this->postJson('/api/v1/payments', ['invoice_numbers' => [$this->invoice->number], 'payment_type' => 'qris'], ['Idempotency-Key' => 'expiring-qris'])
        ->assertStatus(409)->assertJsonPath('code', 'INVOICE_EXPIRING');
    Http::assertSentCount(1);
});

it('confirms gateway status before capturing once and ignores both callback replays', function () {
    config([
        'services.komerce.payment_key' => 'fake-payment-key',
        'services.komerce.callback_key' => 'fake-callback-key',
    ]);
    $methods = komerceFixture('methods.json');
    $created = komerceFixture('documented-create-va.json');
    $paid = komerceFixture('documented-status-paid.json');
    Cache::forget('komerce.payment.methods');
    Http::fake([
        '*api/v1/user/methods' => Http::response($methods),
        '*api/v1/user/payment/create' => Http::response($created),
        '*api/v1/user/payment/status/*' => Http::response($paid),
    ]);
    [$number, $reference] = createKomerceIntent($this);
    $body = json_encode(['data' => ['payment_id' => $reference, 'status' => 'PAID']], JSON_THROW_ON_ERROR);
    $signature = hash_hmac('sha256', $body, 'fake-callback-key');
    $headers = ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CALLBACK_API_KEY' => $signature];

    $this->call('POST', '/api/v1/webhooks/komerce/payments', [], [], [], $headers, $body)->assertOk();
    $firstSnapshot = array_map(fn ($table) => DB::table($table)->count(), ['payment_allocations', 'outbox_events', 'audit_logs']);
    $this->call('POST', '/api/v1/webhooks/komerce/payments', [], [], [], $headers, $body)->assertOk();
    $differentBody = json_encode(['data' => ['payment_id' => $reference, 'status' => 'PAID', 'amount' => 15000]], JSON_THROW_ON_ERROR);
    $headers['HTTP_X_CALLBACK_API_KEY'] = hash_hmac('sha256', $differentBody, 'fake-callback-key');
    $this->call('POST', '/api/v1/webhooks/komerce/payments', [], [], [], $headers, $differentBody)->assertOk();

    $this->assertDatabaseHas('payments', ['number' => $number, 'status' => 'PAID']);
    $this->assertDatabaseHas('invoices', ['number' => $this->invoice->number, 'status' => 'PAID']);
    $this->assertDatabaseHas('orders', ['number' => DB::table('orders')->value('number'), 'status' => 'CONFIRMED', 'payment_status' => 'PAID']);
    expect(DB::table('outbox_events')->where('event_type', 'InvoicePaid')->count())->toBe(1)
        ->and(array_map(fn ($table) => DB::table($table)->count(), ['payment_allocations', 'outbox_events', 'audit_logs']))->toBe($firstSnapshot);
    Http::assertSentCount(3);
});

it('captures a Komerce payment with its exact mixed-case payment id', function () {
    config([
        'services.komerce.payment_key' => 'fake-payment-key',
        'services.komerce.callback_key' => 'fake-callback-key',
    ]);
    $created = komerceFixture('documented-create-va.json');
    $created['data']['payment_id'] = 'bca-MixedCase-123';
    Cache::forget('komerce.payment.methods');
    Http::fake([
        '*api/v1/user/methods' => Http::response(komerceFixture('methods.json')),
        '*api/v1/user/payment/create' => Http::response($created),
        '*api/v1/user/payment/status/*' => Http::response(komerceFixture('documented-status-paid.json')),
    ]);
    [$number, $reference] = createKomerceIntent($this);
    expect($reference)->toBe('bca-MixedCase-123');
    $body = json_encode(['data' => ['payment_id' => $reference, 'status' => 'PAID']], JSON_THROW_ON_ERROR);

    $this->call('POST', '/api/v1/webhooks/komerce/payments', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_CALLBACK_API_KEY' => hash_hmac('sha256', $body, 'fake-callback-key'),
    ], $body)->assertOk();

    $this->assertDatabaseHas('payments', ['number' => $number, 'external_ref' => 'bca-MixedCase-123', 'status' => 'PAID']);
    $this->assertDatabaseHas('invoices', ['number' => $this->invoice->number, 'status' => 'PAID']);
    expect(DB::table('outbox_events')->where('event_type', 'InvoicePaid')->count())->toBe(1);
    Http::assertSentCount(3);
});

it('opens reconciliation without capture when Komerce reports a different paid amount', function () {
    config([
        'services.komerce.payment_key' => 'fake-payment-key',
        'services.komerce.callback_key' => 'fake-callback-key',
    ]);
    $methods = komerceFixture('methods.json');
    $created = komerceFixture('documented-create-va.json');
    $mismatch = komerceFixture('documented-status-paid.json');
    $mismatch['data']['paid_amount'] = 14999;
    DB::table('reason_codes')->updateOrInsert(
        ['domain' => 'payments', 'code' => 'AMOUNT_MISMATCH'],
        ['label' => 'Nominal tidak sesuai', 'active' => true],
    );
    Cache::forget('komerce.payment.methods');
    Http::fake([
        '*api/v1/user/methods' => Http::response($methods),
        '*api/v1/user/payment/create' => Http::response($created),
        '*api/v1/user/payment/status/*' => Http::response($mismatch),
    ]);
    [$number, $reference] = createKomerceIntent($this);
    $body = json_encode(['data' => ['payment_id' => $reference, 'status' => 'PAID']], JSON_THROW_ON_ERROR);

    $this->call('POST', '/api/v1/webhooks/komerce/payments', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_CALLBACK_API_KEY' => hash_hmac('sha256', $body, 'fake-callback-key'),
    ], $body)->assertOk();

    $this->assertDatabaseHas('payments', ['number' => $number, 'status' => 'UNPAID']);
    $this->assertDatabaseHas('invoices', ['number' => $this->invoice->number, 'status' => 'ISSUED']);
    $this->assertDatabaseCount('payment_reconciliations', 1);
    $this->assertDatabaseMissing('outbox_events', ['event_type' => 'InvoicePaid']);
});

it('expires a gateway intent and makes its invoice available for another payment', function () {
    config([
        'services.komerce.payment_key' => 'fake-payment-key',
        'services.komerce.callback_key' => 'fake-callback-key',
    ]);
    $methods = komerceFixture('methods.json');
    $created = komerceFixture('documented-create-va.json');
    $expired = komerceFixture('documented-status-expired.json');
    Cache::forget('komerce.payment.methods');
    Http::fake([
        '*api/v1/user/methods' => Http::response($methods),
        '*api/v1/user/payment/create' => Http::response($created),
        '*api/v1/user/payment/status/*' => Http::response($expired),
    ]);
    [$number, $reference] = createKomerceIntent($this);
    $body = json_encode(['data' => ['payment_id' => $reference, 'status' => 'EXPIRED']], JSON_THROW_ON_ERROR);
    $this->call('POST', '/api/v1/webhooks/komerce/payments', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_CALLBACK_API_KEY' => hash_hmac('sha256', $body, 'fake-callback-key'),
    ], $body)->assertOk();

    $this->assertDatabaseHas('payments', ['number' => $number, 'status' => 'EXPIRED']);
    expect(DB::transaction(fn () => PaymentFlow::reserveGateway($this->buyer->id, [$this->invoice->number], 'BCA', 'va')))
        ->toStartWith('PAY-');
});

it('reconciles a Komerce payment reported paid after local expiry without capturing it', function () {
    config(['services.komerce.payment_key' => 'fake-payment-key']);
    DB::table('reason_codes')->updateOrInsert(
        ['domain' => 'payments', 'code' => 'AMOUNT_MISMATCH'],
        ['label' => 'Nominal tidak sesuai', 'active' => true],
    );
    Cache::forget('komerce.payment.methods');
    Http::fake([
        '*api/v1/user/methods' => Http::response(komerceFixture('methods.json')),
        '*api/v1/user/payment/create' => Http::response(komerceFixture('documented-create-va.json')),
        '*api/v1/user/payment/status/*' => Http::response(komerceFixture('documented-status-paid.json')),
    ]);
    [$number, $reference] = createKomerceIntent($this);
    DB::table('payments')->where('number', $number)->update(['expires_at' => now()->subMinute()]);
    expect(PaymentFlow::expireDue())->toBe(1);

    app(KomercePaymentLifecycle::class)->confirm($reference);
    app(KomercePaymentLifecycle::class)->confirm($reference);

    $this->assertDatabaseHas('payments', ['number' => $number, 'status' => 'EXPIRED']);
    $this->assertDatabaseHas('invoices', ['number' => $this->invoice->number, 'status' => 'ISSUED']);
    $this->assertDatabaseCount('payment_reconciliations', 1);
    $this->assertDatabaseMissing('outbox_events', ['event_type' => 'InvoicePaid']);
    Http::assertSentCount(3);
});

it('applies an approved late-paid Komerce reconciliation exactly once', function () {
    config(['services.komerce.payment_key' => 'fake-payment-key']);
    DB::table('reason_codes')->updateOrInsert(
        ['domain' => 'payments', 'code' => 'AMOUNT_MISMATCH'],
        ['label' => 'Nominal tidak sesuai', 'active' => true],
    );
    Cache::forget('komerce.payment.methods');
    Http::fake([
        '*api/v1/user/methods' => Http::response(komerceFixture('methods.json')),
        '*api/v1/user/payment/create' => Http::response(komerceFixture('documented-create-va.json')),
        '*api/v1/user/payment/status/*' => Http::response(komerceFixture('documented-status-paid.json')),
    ]);
    [$number, $reference] = createKomerceIntent($this);
    DB::table('payments')->where('number', $number)->update(['expires_at' => now()->subMinute()]);
    expect(PaymentFlow::expireDue())->toBe(1);
    app(KomercePaymentLifecycle::class)->confirm($reference);
    $id = (int) DB::table('payment_reconciliations')->value('id');
    $case = "admin/payment-reconciliations/$id";

    ($this->finance)();
    $this->withSession(['staff.step_up' => now()->timestamp]);
    ($this->write)("$case/reviews", ['decision' => 'APPROVE', 'note' => 'Provider receipt verified'])->assertOk();

    ($this->finance)();
    $this->withSession(['staff.step_up' => now()->timestamp]);
    $apply = ['decision' => 'APPLY', 'note' => 'Recover late payment'];
    ($this->write)("$case/decisions", $apply, 'apply-late-komerce')->assertOk()->assertJsonPath('data.status', 'APPLIED');
    ($this->write)("$case/decisions", $apply, 'apply-late-komerce')->assertOk();

    $this->assertDatabaseHas('payments', ['number' => $number, 'status' => 'PAID']);
    $this->assertDatabaseHas('invoices', ['number' => $this->invoice->number, 'status' => 'PAID']);
    $this->assertDatabaseHas('orders', ['status' => 'CONFIRMED', 'payment_status' => 'PAID']);
    expect(DB::table('outbox_events')->where('event_type', 'InvoicePaid')->count())->toBe(1)
        ->and(DB::table('payment_allocations')->whereNotNull('applied_at')->count())->toBe(1);
});

it('does not reopen a rejected late Komerce reconciliation during polling', function () {
    config(['services.komerce.payment_key' => 'fake-payment-key']);
    DB::table('reason_codes')->updateOrInsert(
        ['domain' => 'payments', 'code' => 'AMOUNT_MISMATCH'],
        ['label' => 'Nominal tidak sesuai', 'active' => true],
    );
    Cache::forget('komerce.payment.methods');
    Http::fake([
        '*api/v1/user/methods' => Http::response(komerceFixture('methods.json')),
        '*api/v1/user/payment/create' => Http::response(komerceFixture('documented-create-va.json')),
        '*api/v1/user/payment/status/*' => Http::response(komerceFixture('documented-status-paid.json')),
    ]);
    [$number, $reference] = createKomerceIntent($this);
    DB::table('payments')->where('number', $number)->update(['expires_at' => now()->subMinute()]);
    expect(PaymentFlow::expireDue())->toBe(1);
    $lifecycle = app(KomercePaymentLifecycle::class);
    $lifecycle->confirm($reference);
    ($this->finance)();
    $this->withSession(['staff.step_up' => now()->timestamp]);
    $caseId = DB::table('payment_reconciliations')->where(['provider' => 'KOMERCE', 'provider_ref' => $reference])->value('id');
    $this->postJson('/api/v1/admin/payment-reconciliations/'.$caseId.'/reviews', [
        'decision' => 'REJECT',
        'reason_code' => 'AMOUNT_MISMATCH',
        'note' => 'Receipt could not be verified',
    ], ['Idempotency-Key' => 'reject-late-gateway-case'])->assertOk()->assertJsonPath('data.status', 'REJECTED');

    $lifecycle->poll();

    $this->assertDatabaseCount('payment_reconciliations', 1);
    Http::assertSentCount(3);
});

it('requires manual receipt fields when opening a manual reconciliation', function () {
    $number = ($this->open)();
    ($this->finance)();
    $this->withSession(['staff.step_up' => now()->timestamp]);

    $this->postJson("/api/v1/admin/payments/$number/reconciliations", [
        'received_amount' => $this->invoice->total_amount,
        'reason_code' => 'AMOUNT_MISMATCH',
    ], ['Idempotency-Key' => 'manual-reconciliation-missing-reference'])->assertUnprocessable();
});

it('prohibits manual receipt fields when opening a Komerce reconciliation', function () {
    config(['services.komerce.payment_key' => 'fake-payment-key']);
    Cache::forget('komerce.payment.methods');
    Http::fake([
        '*api/v1/user/methods' => Http::response(komerceFixture('methods.json')),
        '*api/v1/user/payment/create' => Http::response(komerceFixture('documented-create-va.json')),
    ]);
    [$number] = createKomerceIntent($this);
    ($this->finance)();
    $this->withSession(['staff.step_up' => now()->timestamp]);

    $this->postJson("/api/v1/admin/payments/$number/reconciliations", [
        'bank_tx_ref' => 'PROVIDER-REFERENCE',
        'received_amount' => $this->invoice->total_amount,
        'reason_code' => 'AMOUNT_MISMATCH',
    ], ['Idempotency-Key' => 'komerce-reconciliation-manual-fields'])->assertUnprocessable();
});

it('returns not found before validating reconciliation input for an unknown payment', function () {
    ($this->finance)();

    $this->postJson('/api/v1/admin/payments/MISSING/reconciliations', [], [
        'Idempotency-Key' => 'missing-payment-reconciliation',
    ])->assertNotFound();
});

it('reopens a rejected Komerce case after reconfirmation and permits approved recovery', function () {
    config(['services.komerce.payment_key' => 'fake-payment-key']);
    DB::table('reason_codes')->updateOrInsert(
        ['domain' => 'payments', 'code' => 'AMOUNT_MISMATCH'],
        ['label' => 'Nominal tidak sesuai', 'active' => true],
    );
    Cache::forget('komerce.payment.methods');
    Http::fake([
        '*api/v1/user/methods' => Http::response(komerceFixture('methods.json')),
        '*api/v1/user/payment/create' => Http::response(komerceFixture('documented-create-va.json')),
        '*api/v1/user/payment/status/*' => Http::response(komerceFixture('documented-status-paid.json')),
    ]);
    [$number, $reference] = createKomerceIntent($this);
    DB::table('payments')->where('number', $number)->update(['expires_at' => now()->subMinute()]);
    expect(PaymentFlow::expireDue())->toBe(1);
    app(KomercePaymentLifecycle::class)->confirm($reference);
    $oldCase = (int) DB::table('payment_reconciliations')->value('id');

    $reopenActor = ($this->finance)();
    $this->withSession(['staff.step_up' => now()->timestamp]);
    $this->postJson("/api/v1/admin/payment-reconciliations/$oldCase/reviews", [
        'decision' => 'REJECT',
        'reason_code' => 'AMOUNT_MISMATCH',
        'note' => 'Receipt was not verifiable',
    ], ['Idempotency-Key' => 'reject-before-reopen'])->assertOk();
    $this->getJson("/api/v1/admin/payments/$number")->assertOk()->assertJsonPath('data.latest_reconciliation_status', 'REJECTED');
    $this->withSession(['staff.step_up' => now()->timestamp]);
    $newCase = $this->postJson("/api/v1/admin/payments/$number/reconciliations", ['reason_code' => 'AMOUNT_MISMATCH'], [
        'Idempotency-Key' => 'reopen-komerce-case',
    ])->assertOk()->assertJsonPath('data.status', 'OPEN')->json('data.id');
    expect($newCase)->not->toBe($oldCase);
    expect((int) DB::table('payment_reconciliations')->where('id', $newCase)->value('amount'))->toBe(15000);

    ($this->finance)();
    $this->withSession(['staff.step_up' => now()->timestamp]);
    $this->postJson("/api/v1/admin/payment-reconciliations/$newCase/reviews", [
        'decision' => 'APPROVE',
        'note' => 'Provider receipt verified',
    ], ['Idempotency-Key' => 'approve-reopened-case'])->assertOk();
    $this->actingAs($reopenActor)->withHeader('Origin', 'http://admin.localhost')->withSession([
        DeviceSessions::SURFACE_KEY => 'STAFF',
        'staff.version' => $reopenActor->staff_session_version,
        'staff.started' => now()->timestamp,
        'staff.seen' => now()->timestamp,
        'staff.step_up' => now()->timestamp,
    ]);
    $this->postJson("/api/v1/admin/payment-reconciliations/$newCase/decisions", [
        'decision' => 'APPLY',
        'note' => 'Recover verified receipt',
    ], ['Idempotency-Key' => 'apply-reopened-case'])->assertOk();
    ($this->write)("admin/payments/$number/reconciliations", ['reason_code' => 'AMOUNT_MISMATCH'], 'reopen-komerce-case')
        ->assertOk()->assertJsonPath('data.id', $newCase)->assertJsonPath('data.status', 'OPEN');

    $this->assertDatabaseHas('payments', ['number' => $number, 'status' => 'PAID']);
    $this->assertDatabaseHas('invoices', ['number' => $this->invoice->number, 'status' => 'PAID']);
    $this->assertDatabaseCount('payment_reconciliations', 2);
});

it('rejects reopening while a Komerce case is open and when the provider has not paid', function () {
    config(['services.komerce.payment_key' => 'fake-payment-key']);
    DB::table('reason_codes')->updateOrInsert(
        ['domain' => 'payments', 'code' => 'AMOUNT_MISMATCH'],
        ['label' => 'Nominal tidak sesuai', 'active' => true],
    );
    Cache::forget('komerce.payment.methods');
    $paid = komerceFixture('documented-status-paid.json');
    $expired = komerceFixture('documented-status-expired.json');
    Http::fake([
        '*api/v1/user/methods' => Http::response(komerceFixture('methods.json')),
        '*api/v1/user/payment/create' => Http::response(komerceFixture('documented-create-va.json')),
        '*api/v1/user/payment/status/*' => Http::sequence()->push($paid)->push($expired),
    ]);
    [$number, $reference] = createKomerceIntent($this);
    DB::table('payments')->where('number', $number)->update(['expires_at' => now()->subMinute()]);
    expect(PaymentFlow::expireDue())->toBe(1);
    app(KomercePaymentLifecycle::class)->confirm($reference);

    ($this->finance)();
    $this->withSession(['staff.step_up' => now()->timestamp]);
    $this->postJson("/api/v1/admin/payments/$number/reconciliations", ['reason_code' => 'AMOUNT_MISMATCH'], [
        'Idempotency-Key' => 'reopen-open-case',
    ])->assertStatus(409);
    $caseId = (int) DB::table('payment_reconciliations')->value('id');
    $this->postJson("/api/v1/admin/payment-reconciliations/$caseId/reviews", [
        'decision' => 'REJECT',
        'reason_code' => 'AMOUNT_MISMATCH',
        'note' => 'Cannot confirm this receipt',
    ], ['Idempotency-Key' => 'reject-before-unpaid-reopen'])->assertOk();
    $this->withSession(['staff.step_up' => now()->timestamp]);
    $this->postJson("/api/v1/admin/payments/$number/reconciliations", ['reason_code' => 'AMOUNT_MISMATCH'], [
        'Idempotency-Key' => 'reopen-unpaid-provider',
    ])->assertStatus(409);
    $this->assertDatabaseCount('payment_reconciliations', 1);
});

it('returns a conflict when a gateway reconciliation is applied after seven days', function () {
    config(['services.komerce.payment_key' => 'fake-payment-key']);
    DB::table('reason_codes')->updateOrInsert(
        ['domain' => 'payments', 'code' => 'AMOUNT_MISMATCH'],
        ['label' => 'Nominal tidak sesuai', 'active' => true],
    );
    Cache::forget('komerce.payment.methods');
    Http::fake([
        '*api/v1/user/methods' => Http::response(komerceFixture('methods.json')),
        '*api/v1/user/payment/create' => Http::response(komerceFixture('documented-create-va.json')),
        '*api/v1/user/payment/status/*' => Http::response(komerceFixture('documented-status-paid.json')),
    ]);
    [$number, $reference] = createKomerceIntent($this);
    DB::table('settings')->where('key', 'payment.late_review_days')->update(['value' => 7]);
    DB::table('payments')->where('number', $number)->update(['expires_at' => now()->subDays(8)]);
    expect(PaymentFlow::expireDue())->toBe(1);
    app(KomercePaymentLifecycle::class)->confirm($reference);
    $id = (int) DB::table('payment_reconciliations')->value('id');

    ($this->finance)();
    $this->withSession(['staff.step_up' => now()->timestamp]);
    $this->postJson("/api/v1/admin/payment-reconciliations/$id/reviews", [
        'decision' => 'APPROVE',
        'note' => 'Provider receipt verified',
    ], ['Idempotency-Key' => 'approve-expired-reconciliation'])->assertOk();
    ($this->finance)();
    $this->withSession(['staff.step_up' => now()->timestamp]);
    $this->postJson("/api/v1/admin/payment-reconciliations/$id/decisions", [
        'decision' => 'APPLY',
        'note' => 'Too late to recover',
    ], ['Idempotency-Key' => 'apply-expired-reconciliation'])->assertStatus(409);

    $this->assertDatabaseHas('payments', ['number' => $number, 'status' => 'EXPIRED']);
    $this->assertDatabaseHas('invoices', ['number' => $this->invoice->number, 'status' => 'ISSUED']);
    $this->assertDatabaseHas('payment_reconciliations', ['id' => $id, 'status' => 'APPROVED']);
    $this->assertDatabaseMissing('outbox_events', ['event_type' => 'InvoicePaid']);
    expect(DB::table('payment_allocations')->where('payment_id', DB::table('payments')->where('number', $number)->value('id'))
        ->whereNull('applied_at')->count())->toBe(1);
});

it('keeps a cancelled Komerce invoice payable through order expiry and recovers a late payment', function () {
    config([
        'services.komerce.payment_key' => 'fake-payment-key',
        'services.komerce.callback_key' => 'fake-callback-key',
    ]);
    DB::table('reason_codes')->updateOrInsert(
        ['domain' => 'payments', 'code' => 'AMOUNT_MISMATCH'],
        ['label' => 'Nominal tidak sesuai', 'active' => true],
    );
    Cache::forget('komerce.payment.methods');
    Http::fake([
        '*api/v1/user/methods' => Http::response(komerceFixture('methods.json')),
        '*api/v1/user/payment/create' => Http::response(komerceFixture('documented-create-va.json')),
        '*api/v1/user/payment/status/*' => Http::response(komerceFixture('documented-status-paid.json')),
    ]);
    [$number, $reference] = createKomerceIntent($this);
    ($this->write)("payments/$number/cancellations")->assertOk();
    DB::table('stock_expiry_work')->where('order_id', $this->invoice->order_id)->update(['due_at' => now()->subMinute()]);
    expect(app(StockExpiry::class)->run(app(StockReservations::class)))->toBe(1);
    $this->assertDatabaseHas('orders', ['id' => $this->invoice->order_id, 'status' => 'EXPIRED']);
    $this->assertDatabaseHas('invoices', ['number' => $this->invoice->number, 'status' => 'ISSUED']);

    $body = json_encode(['data' => ['payment_id' => $reference, 'status' => 'PAID']], JSON_THROW_ON_ERROR);
    $headers = [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_CALLBACK_API_KEY' => hash_hmac('sha256', $body, 'fake-callback-key'),
    ];
    $this->call('POST', '/api/v1/webhooks/komerce/payments', [], [], [], $headers, $body)->assertOk();
    $duplicateBody = json_encode(['data' => ['payment_id' => $reference, 'status' => 'PAID', 'amount' => 15000]], JSON_THROW_ON_ERROR);
    $headers['HTTP_X_CALLBACK_API_KEY'] = hash_hmac('sha256', $duplicateBody, 'fake-callback-key');
    $this->call('POST', '/api/v1/webhooks/komerce/payments', [], [], [], $headers, $duplicateBody)->assertOk();

    $this->assertDatabaseHas('payments', ['number' => $number, 'status' => 'CANCELLED']);
    $this->assertDatabaseCount('payment_reconciliations', 1);
    $this->assertDatabaseMissing('outbox_events', ['event_type' => 'InvoicePaid']);

    $reconciliation = (int) DB::table('payment_reconciliations')->value('id');
    ($this->finance)();
    $this->withSession(['staff.step_up' => now()->timestamp]);
    $this->postJson("/api/v1/admin/payment-reconciliations/$reconciliation/reviews", [
        'decision' => 'APPROVE',
        'note' => 'Provider receipt verified',
    ], ['Idempotency-Key' => 'approve-cancelled-komerce-recovery'])->assertOk();
    ($this->finance)();
    $this->withSession(['staff.step_up' => now()->timestamp]);
    $this->postJson("/api/v1/admin/payment-reconciliations/$reconciliation/decisions", [
        'decision' => 'APPLY',
        'note' => 'Recover paid receipt',
    ], ['Idempotency-Key' => 'apply-cancelled-komerce-recovery'])->assertOk();

    $this->assertDatabaseHas('payments', ['number' => $number, 'status' => 'PAID']);
    $this->assertDatabaseHas('invoices', ['number' => $this->invoice->number, 'status' => 'PAID']);
    expect(DB::table('outbox_events')->where('event_type', 'InvoicePaid')->count())->toBe(1);
    expect(DB::table('payment_allocations')->where('payment_id', DB::table('payments')->where('number', $number)->value('id'))
        ->whereNotNull('applied_at')->count())->toBe(1);
    Http::assertSentCount(3);
});

it('does not preserve Komerce cancellations without a provider reference during order expiry', function () {
    $number = DB::transaction(fn () => PaymentFlow::reserveGateway($this->buyer->id, [$this->invoice->number], 'BCA', 'va'));
    PaymentFlow::gatewayFailed($number);
    $this->assertDatabaseHas('payments', ['number' => $number, 'provider' => 'KOMERCE', 'status' => 'CANCELLED', 'external_ref' => null]);

    DB::table('stock_expiry_work')->where('order_id', $this->invoice->order_id)->update(['due_at' => now()->subMinute()]);
    expect(app(StockExpiry::class)->run(app(StockReservations::class)))->toBe(1);
    $this->assertDatabaseHas('orders', ['id' => $this->invoice->order_id, 'status' => 'EXPIRED']);
    $this->assertDatabaseHas('invoices', ['number' => $this->invoice->number, 'status' => 'VOID']);
});

it('cancels failed gateway statuses, leaves invoices payable and rejects staff decisions', function () {
    config([
        'services.komerce.payment_key' => 'fake-payment-key',
        'services.komerce.callback_key' => 'fake-callback-key',
    ]);
    $methods = komerceFixture('methods.json');
    $created = komerceFixture('documented-create-va.json');
    $failed = komerceFixture('documented-status-failed.json');
    $failed['data']['payment_status'] = 'failed';
    unset($failed['data']['status']);
    Cache::forget('komerce.payment.methods');
    Http::fake([
        '*api/v1/user/methods' => Http::response($methods),
        '*api/v1/user/payment/create' => Http::response($created),
        '*api/v1/user/payment/status/*' => Http::response($failed),
    ]);
    [$number, $reference] = createKomerceIntent($this);
    $body = json_encode(['data' => ['payment_id' => $reference, 'status' => 'failed']], JSON_THROW_ON_ERROR);
    $this->call('POST', '/api/v1/webhooks/komerce/payments', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_CALLBACK_API_KEY' => hash_hmac('sha256', $body, 'fake-callback-key'),
    ], $body)->assertOk();
    $this->assertDatabaseHas('payments', ['number' => $number, 'status' => 'CANCELLED']);

    $managed = DB::transaction(fn () => PaymentFlow::reserveGateway($this->buyer->id, [$this->invoice->number], 'BCA', 'va'));
    ($this->finance)();
    $this->withSession(['staff.step_up' => now()->timestamp]);
    $this->postJson('/api/v1/admin/payments/'.$managed.'/review-claims', ['action' => 'CLAIM'], ['Idempotency-Key' => 'provider-managed-claim'])
        ->assertStatus(409)->assertJsonPath('code', 'PROVIDER_MANAGED');
    $this->postJson('/api/v1/admin/payments/'.$managed.'/decisions', ['decision' => 'REJECT', 'reason_code' => 'FAILED'], ['Idempotency-Key' => 'provider-managed-decision'])
        ->assertStatus(409)->assertJsonPath('code', 'PROVIDER_MANAGED');
});

it('processes due Komerce payments through the scheduled poll event', function () {
    config(['services.komerce.payment_key' => 'fake-payment-key']);
    $methods = komerceFixture('methods.json');
    $created = komerceFixture('documented-create-va.json');
    $paid = komerceFixture('documented-status-paid.json');
    Cache::forget('komerce.payment.methods');
    Http::fake([
        '*api/v1/user/methods' => Http::response($methods),
        '*api/v1/user/payment/create' => Http::response($created),
        '*api/v1/user/payment/status/*' => Http::response($paid),
    ]);
    [$number] = createKomerceIntent($this);
    DB::table('payments')->where('number', $number)->update(['created_at' => now()->subMinutes(3)]);
    $event = collect(app(Schedule::class)->events())
        ->first(fn ($scheduled) => $scheduled->description === 'payments:komerce-poll');

    expect($event)->not->toBeNull();
    $event->run(app());
    $this->assertDatabaseHas('payments', ['number' => $number, 'status' => 'PAID']);
    $this->assertDatabaseHas('invoices', ['number' => $this->invoice->number, 'status' => 'PAID']);
    Http::assertSentCount(3);
});

it('polls all 25 Komerce payments fairly across two runs and stamps failed checks', function () {
    config(['services.komerce.payment_key' => 'fake-payment-key']);
    $references = [];
    foreach (range(1, 25) as $index) {
        $reference = 'POLL-'.str_pad((string) $index, 2, '0', STR_PAD_LEFT);
        $references[] = $reference;
        DB::table('payments')->insert([
            'number' => 'PAY-POLL-'.str_pad((string) $index, 2, '0', STR_PAD_LEFT),
            'user_id' => $this->buyer->id,
            'bank_account_id' => null,
            'instruction_snapshot_ciphertext' => 'test-ciphertext',
            'provider' => 'KOMERCE',
            'channel' => 'BCA',
            'amount' => 15000,
            'status' => 'UNPAID',
            'expires_at' => now()->addHour(),
            'external_ref' => $reference,
            'created_at' => now()->subMinutes(5),
        ]);
    }
    Http::fake(function ($request) use ($references) {
        if (str_ends_with($request->url(), '/'.$references[0])) {
            return Http::response(['meta' => ['status' => 'error']], 500);
        }

        return Http::response(['data' => ['payment_id' => basename(parse_url($request->url(), PHP_URL_PATH)), 'status' => 'PENDING']]);
    });

    $lifecycle = app(KomercePaymentLifecycle::class);
    $lifecycle->poll();
    expect(DB::table('payments')->whereNotNull('provider_checked_at')->count())->toBe(20);
    expect(DB::table('payments')->where('external_ref', $references[0])->value('provider_checked_at'))->not->toBeNull();
    $lifecycle->poll();

    expect(DB::table('payments')->whereNotNull('provider_checked_at')->count())->toBe(25)
        ->and(Http::recorded()->map(fn ($record) => basename((string) parse_url($record[0]->url(), PHP_URL_PATH)))->unique()->count())->toBe(25);
});

it('keeps payment-methods in manual mode', function () {
    $this->getJson('/api/v1/payment-methods?amount=15000')->assertOk()->assertJsonPath('data.0.code', 'MAIN');
});

it('rejects Komerce proof submission after switching back to manual mode', function () {
    Http::fake([
        '*api/v1/user/methods' => Http::response(komerceFixture('methods.json')),
        '*api/v1/user/payment/create' => Http::response(komerceFixture('documented-create-va.json')),
    ]);
    [$number] = createKomerceIntent($this);
    DB::table('provider_modes')->where('key', 'payment')->update(['value' => 'manual']);

    ($this->write)("payments/$number/proofs", ['file_id' => (string) Str::ulid()], 'provider-managed-proof')
        ->assertStatus(409)->assertJsonPath('code', 'PROVIDER_MANAGED');
    expect(fn () => PaymentFlow::submit($number, $this->buyer->id, (string) Str::ulid()))
        ->toThrow(ApiProblem::class);
});

it('requires ready bound evidence, extends only once and enforces a live reviewer lease', function () {
    $first = ($this->open)();
    $wrong = ($this->file)($first);
    ($this->write)("payments/$first/cancellations")->assertOk();
    $number = ($this->open)();
    $url = "payments/$number";
    ($this->write)("$url/proofs", ['file_id' => $wrong])->assertNotFound();
    $file = ($this->file)($number, 'QUARANTINED');
    ($this->write)("$url/proofs", ['file_id' => $file])->assertConflict();
    expect(DB::table('payment_hold_extensions')->exists())->toBeFalse();
    DB::table('stored_files')->where('public_id', $file)->update(['status' => 'READY']);
    ($this->write)("$url/proofs", ['file_id' => $file], 'submit')->assertOk()->assertJsonPath('data.status', 'WAITING_CONFIRMATION');
    ($this->write)("$url/proofs", ['file_id' => $file], 'submit')->assertOk();
    $this->assertDatabaseCount('payment_hold_extensions', 1);
    ($this->write)("$url/cancellations")->assertConflict();
    ($this->finance)();
    $this->getJson("/api/v1/admin/$url")->assertOk()->assertJsonMissingPath('data.account_number');
    ($this->write)("admin/$url/review-claims", ['action' => 'CLAIM'])->assertOk();
    ($this->finance)();
    ($this->write)("admin/$url/review-claims", ['action' => 'CLAIM'])->assertConflict();
    DB::table('payments')->where('number', $number)->update(['claim_until' => now()->subSecond()]);
    ($this->write)("admin/$url/review-claims", ['action' => 'CLAIM'])->assertOk();
    DB::table('reason_codes')->insert(['code' => 'WRONG', 'label' => 'Wrong reference', 'domain' => 'payments']);
    ($this->write)("admin/$url/decisions", ['decision' => 'REJECT', 'reason_code' => 'WRONG'])->assertOk()->assertJsonPath('data.status', 'REJECTED');
    expect(DB::table('order_transition_holds')->exists())->toBeFalse();
    $this->assertDatabaseHas('invoices', ['status' => 'ISSUED']);
});

it('serializes competing intents against one invoice in PostgreSQL', function () {
    $id = $this->buyer->id;
    $number = $this->invoice->number;
    $worker = competingIntentWorker($id, $number);
    $results = Concurrency::driver('process')->run([$worker, $worker]);
    expect($results)->toContain(409)->toContain(DB::table('payments')->sole()->number);
});

function competingIntentWorker(int $id, string $number): Closure
{
    return static function () use ($id, $number) {
        if (DB::connection()->getDatabaseName() !== 'snowego_test') {
            throw new LogicException('Expected test database');
        }
        try {
            return DB::transaction(fn () => PaymentFlow::create($id, [$number], 'MAIN'));
        } catch (ApiProblem $e) {
            return $e->getStatusCode();
        }
    };
}

it('returns a mismatched receipt only with checker approval and private READY transfer evidence', function () {
    $number = ($this->open)();
    $maker = ($this->finance)();
    $url = "admin/payments/$number/reconciliations";
    $input = ['bank_tx_ref' => 'EXTRA', 'received_amount' => 1, 'reason_code' => 'WRONG'];
    DB::table('reason_codes')->insert(['code' => 'WRONG', 'label' => 'Wrong amount', 'domain' => 'payments']);
    ($this->write)($url, $input)->assertForbidden()->assertJsonPath('code', 'STEP_UP_REQUIRED');
    $this->withSession(['staff.step_up' => now()->timestamp]);
    $id = ($this->write)($url, $input)->assertOk()->json('data.id');
    ($this->finance)();
    $this->withSession(['staff.step_up' => now()->timestamp]);
    $case = "admin/payment-reconciliations/$id";
    ($this->write)("$case/reviews", ['decision' => 'APPROVE', 'note' => 'Receipt verified'])->assertOk();
    $this->actingAs($maker)->withSession(['staff.version' => $maker->staff_session_version]);
    ($this->write)("$case/decisions", ['decision' => 'APPLY', 'note' => 'Mismatch'])->assertConflict();
    $file = (string) Str::ulid();
    DB::table('stored_files')->insert(['public_id' => $file, 'owner_type' => 'payment_reconciliation', 'owner_id' => $id, 'collection' => 'reconciliation_proof', 'uploaded_by' => $maker->id, 'status' => 'QUARANTINED', 'object_key' => 'returns/'.$file, 'mime' => 'image/png', 'size_bytes' => 10, 'sha256' => str_repeat('a', 64)]);
    $body = ['decision' => 'RETURN', 'note' => 'Returned', 'refund_transfer_ref' => 'RET1', 'proof_file_id' => $file];
    ($this->write)("$case/decisions", $body)->assertConflict();
    DB::table('stored_files')->where('public_id', $file)->update(['status' => 'READY']);
    ($this->write)("$case/decisions", $body, 'return')->assertOk()->assertJsonPath('data.status', 'RETURNED');
    ($this->write)("$case/decisions", $body, 'return')->assertOk();
    $this->assertDatabaseHas('invoices', ['status' => 'ISSUED']);
    expect(DB::table('payment_allocations')->whereNotNull('applied_at')->count())->toBe(0);
});

it('posts an exact bank receipt once and never deducts physical stock on capture', function () {
    $number = ($this->open)();
    ($this->write)("payments/$number/proofs", ['file_id' => ($this->file)($number)])->assertOk();
    ($this->finance)();
    ($this->write)("admin/payments/$number/review-claims", ['action' => 'CLAIM'])->assertOk();
    $url = "admin/payments/$number/decisions";
    $body = ['decision' => 'APPROVE', 'bank_tx_ref' => 'bank-ref', 'received_amount' => $this->invoice->total_amount];
    ($this->write)($url, ['received_amount' => 1] + $body)->assertConflict();
    $before = DB::table('inventory_levels')->sum('on_hand');
    ($this->write)($url, $body, 'capture')->assertOk()->assertJsonPath('data.status', 'PAID');
    ($this->write)($url, $body, 'capture')->assertOk();
    $this->assertDatabaseHas('orders', ['status' => 'CONFIRMED', 'payment_status' => 'PAID']);
    $this->assertDatabaseHas('invoices', ['status' => 'PAID']);
    expect(DB::table('payment_allocations')->whereNotNull('applied_at')->count())->toBe(1)
        ->and(DB::table('inventory_levels')->sum('on_hand'))->toBe($before);
    $this->assertDatabaseHas('stock_reservations', ['status' => 'COMMITTED']);
});

it('requires a separate checker before recovering a late exact receipt', function () {
    $number = ($this->open)();
    DB::table('payments')->update(['expires_at' => now()->subHour()]);
    PaymentFlow::expireDue();
    DB::table('stock_expiry_work')->update(['due_at' => now()->subHour()]);
    app(StockExpiry::class)->run(app(StockReservations::class));
    $this->assertDatabaseHas('orders', ['status' => 'EXPIRED']);
    $maker = ($this->finance)();
    $this->withSession(['staff.step_up' => now()->timestamp]);
    DB::table('reason_codes')->insert(['code' => 'LATE', 'label' => 'Late', 'domain' => 'payments']);
    $input = ['bank_tx_ref' => 'LATE-1', 'received_amount' => $this->invoice->total_amount, 'reason_code' => 'LATE'];
    $id = ($this->write)("admin/payments/$number/reconciliations", $input)->assertOk()->json('data.id');
    $url = "admin/payment-reconciliations/$id";
    $review = ['decision' => 'APPROVE', 'note' => 'Matched bank'];
    $apply = ['decision' => 'APPLY', 'note' => 'Recover'];
    ($this->write)("$url/reviews", $review)->assertForbidden();
    ($this->finance)();
    $this->withSession(['staff.step_up' => now()->timestamp]);
    ($this->write)("$url/reviews", $review)->assertOk();
    ($this->write)("$url/decisions", $apply)->assertForbidden();
    $this->actingAs($maker)->withSession(['staff.version' => $maker->staff_session_version]);
    ($this->write)("$url/decisions", $apply)->assertOk()->assertJsonPath('data.status', 'APPLIED');
    ($this->write)("admin/payments/$number/reconciliations", $input)->assertConflict();
    $this->assertDatabaseHas('payments', ['number' => $number, 'status' => 'PAID', 'reconciliation_id' => $id]);
});

it('holds refund caps, separates approval from transfer and replays a confirmed refund once', function () {
    $payment = ($this->open)();
    ($this->write)("payments/$payment/proofs", ['file_id' => ($this->file)($payment)])->assertOk();
    ($this->finance)();
    ($this->write)("admin/payments/$payment/review-claims", ['action' => 'CLAIM'])->assertOk();
    $amount = $this->invoice->total_amount;
    ($this->write)("admin/payments/$payment/decisions", ['decision' => 'APPROVE', 'received_amount' => $amount, 'bank_tx_ref' => 'RFD-IN'])->assertOk();
    DB::table('reason_codes')->insert(['domain' => 'refunds', 'code' => 'CANCEL', 'label' => 'Cancel order']);
    ($this->login)($this->buyer);
    $request = ['order_number' => DB::table('orders')->sole()->number, 'kind' => 'FULL', 'reason_code' => 'CANCEL', 'requested_amount' => $amount, 'cancel_order' => true];
    $this->getJson('/api/v1/orders/'.$request['order_number'])->assertOk()->assertJsonPath('data.refundable_amount', $amount);
    $refund = ($this->write)('refunds', $request, 'refund')->assertCreated()->json('data.number');
    ($this->write)('refunds', $request, 'refund')->assertCreated()->assertJsonPath('data.number', $refund);
    $other = ($this->write)('refunds', $request)->assertCreated()->json('data.number');
    $case = "admin/refunds/$refund";
    ($this->finance)();
    ($this->write)("$case/reviews", ['decision' => 'START', 'note' => 'Review'])->assertForbidden()->assertJsonPath('code', 'STEP_UP_REQUIRED');
    $this->withSession(['staff.step_up' => now()->timestamp]);
    foreach ([$refund, $other] as $number) {
        ($this->write)("admin/refunds/$number/reviews", ['decision' => 'START', 'note' => 'Review'])->assertOk();
    }
    $approve = ['decision' => 'APPROVE', 'approved_amount' => $amount, 'note' => 'Matched'];
    ($this->write)("$case/reviews", $approve)->assertOk();
    ($this->write)("admin/refunds/$other/reviews", $approve)->assertConflict();
    $start = ['action' => 'START', 'bank_checked' => true];
    ($this->write)("$case/execution-attempts", $start)->assertForbidden();
    $executor = ($this->finance)();
    ($this->write)("$case/execution-attempts", $start)->assertOk();
    ($this->write)("$case/execution-attempts", ['action' => 'FAIL', 'reason_code' => 'CANCEL'])->assertOk();
    ($this->write)("admin/refunds/$other/reviews", $approve)->assertConflict();
    ($this->write)("$case/execution-attempts", ['action' => 'RETRY', 'bank_checked' => true])->assertOk();
    $proof = (string) Str::ulid();
    DB::table('stored_files')->insert(['public_id' => $proof, 'owner_type' => 'refund', 'owner_id' => DB::table('refunds')->where('number', $refund)->value('id'),
        'collection' => 'refund_transfer_proof', 'uploaded_by' => $executor->id, 'status' => 'QUARANTINED', 'object_key' => 'refund/'.$proof, 'mime' => 'image/png', 'size_bytes' => 10, 'sha256' => str_repeat('c', 64)]);
    $transfer = ['transfer_ref' => 'bank-out', 'proof_file_id' => $proof, 'transferred_at' => now()->subSecond()->toISOString(),
        'allocations' => [['payment_number' => $payment, 'invoice_number' => $this->invoice->number, 'amount' => $amount]]];
    ($this->write)("$case/transfers", $transfer)->assertConflict();
    DB::table('stored_files')->where('public_id', $proof)->update(['status' => 'READY']);
    ($this->write)("$case/transfers", $transfer, 'out')->assertOk()->assertJsonPath('data.status', 'COMPLETED');
    ($this->write)("$case/transfers", $transfer, 'out')->assertOk();
    ($this->write)("$case/transfers", $transfer)->assertConflict();
    $this->assertDatabaseCount('refund_transactions', 1);
    $this->assertDatabaseHas('payments', ['number' => $payment, 'status' => 'REFUNDED']);
    $this->assertDatabaseHas('orders', ['status' => 'CANCELLED', 'payment_status' => 'REFUNDED']);
    $this->assertDatabaseHas('stock_reservations', ['status' => 'RELEASED']);
    $date = now('Asia/Jakarta')->toDateString();
    $report = "/api/v1/admin/transaction-reports?from=$date&to=$date";
    $this->getJson('/api/v1/admin/dashboard')->assertOk()->assertJsonPath('data.net_amount', 0)->assertJsonPath('data.paid_amount', $amount)->assertJsonPath('data.refund_amount', $amount);
    $this->getJson($report)->assertOk()->assertJsonPath('meta.total', 2)->assertJsonMissingPath('data.0.bank_tx_ref');
    $this->getJson($report.'&method=preorder')->assertOk()->assertJsonPath('meta.total', 0);
    $this->getJson('/api/v1/admin/dashboard?from=2026-01-01&to=2026-06-30')->assertUnprocessable();
    $executor->syncRoles(['warehouse']);
    $this->getJson('/api/v1/admin/dashboard')->assertOk();
    $this->getJson($report)->assertForbidden();
    ($this->login)($this->buyer);
    $this->getJson('/api/v1/orders/'.$request['order_number'])->assertOk()->assertJsonPath('data.refundable_amount', 0);
});

it('isolates store settings and audit access, and refuses stale configuration updates', function () {
    $staff = ($this->finance)();
    $base = '/api/v1/admin/settings';
    $url = $base.'/returns.window_hours';
    $this->getJson($base)->assertForbidden();
    $staff->syncRoles(['admin']);
    $r = $this->getJson($url)->assertOk()->json('data');
    $write = fn (int $value) => $this->putJson($url, ['value' => $value, 'revision' => $r['revision']], ['Idempotency-Key' => (string) Str::uuid()]);
    $write(999)->assertUnprocessable();
    $write(96)->assertOk()->assertJsonPath('data.value', 96);
    $write(72)->assertConflict();
    $this->getJson('/api/v1/admin/audit-logs?action=SettingChanged&per_page=1')->assertOk()->assertJsonPath('data.0.actor_id', $staff->id)->assertJsonMissingPath('data.0.ip');
    $this->assertDatabaseHas('audit_logs', ['action' => 'AuditLogViewed', 'actor_id' => $staff->id]);
    $this->getJson('/api/v1/admin/audit-logs?cursor=invalid')->assertUnprocessable();
    $staff->syncRoles(['warehouse']);
    $this->getJson('/api/v1/admin/audit-logs')->assertForbidden();
    $this->getJson($url)->assertForbidden();
});

it('serializes cancellation-bearing bank attempts before an executor sends funds', function () {
    $o = DB::table('orders')->sole();
    DB::table('orders')->where('id', $o->id)->update(['status' => 'CONFIRMED']);
    $reason = DB::table('reason_codes')->insertGetId(['domain' => 'refunds', 'code' => 'CANCEL', 'label' => 'Cancel order']);
    $reviewer = ($this->finance)();
    ($this->finance)();
    $this->withSession(['staff.step_up' => now()->timestamp]);
    foreach (['FIRST', 'SECOND'] as $number) {
        DB::table('refunds')->insert(['number' => $number, 'order_id' => $o->id, 'requested_by' => $this->buyer->id, 'reason_id' => $reason, 'kind' => 'PARTIAL',
            'requested_amount' => 10, 'approved_amount' => 10, 'cancel_order' => true, 'status' => 'APPROVED', 'reviewed_by' => $reviewer->id]);
    }
    $start = ['action' => 'START', 'bank_checked' => true];
    ($this->write)('admin/refunds/FIRST/execution-attempts', $start)->assertOk();
    ($this->write)('admin/refunds/SECOND/execution-attempts', $start)->assertConflict();
    ($this->write)('admin/refunds/FIRST/execution-attempts', ['action' => 'FAIL', 'reason_code' => 'CANCEL'])->assertOk();
    ($this->write)('admin/refunds/SECOND/execution-attempts', $start)->assertConflict();
    ($this->login)($this->buyer);
    ($this->write)('payments', $this->intent)->assertConflict()->assertJsonPath('code', 'INVOICE_NOT_PAYABLE');
    $this->assertDatabaseCount('payments', 0);
});

it('uses the review timeout without shortening the original order and stock deadlines', function () {
    DB::table('settings')->where('key', 'payment.verification_unlimited')->update(['value' => 0]);
    DB::table('settings')->where('key', 'payment.verification_hold_hours')->update(['value' => 1]);
    $original = now()->addHours(3)->toISOString();
    DB::table('orders')->update(['payment_due_at' => $original]);
    DB::table('stock_expiry_work')->update(['due_at' => $original]);
    DB::table('stock_reservations')->update(['expires_at' => $original]);
    $number = ($this->open)();
    ($this->write)("payments/$number/proofs", ['file_id' => ($this->file)($number)])->assertOk();
    expect(strtotime(DB::table('payment_hold_extensions')->value('expires_at')))->toBe(strtotime($original))
        ->and(strtotime(DB::table('stock_expiry_work')->value('due_at')))->toBe(strtotime($original))
        ->and(strtotime(DB::table('payments')->value('expires_at')))->toBeLessThan(strtotime($original));
});

it('keeps submitted proofs reviewable without a deadline by default', function () {
    DB::statement("SET TIME ZONE 'Asia/Jakarta'");
    $number = ($this->open)();
    ($this->write)("payments/$number/proofs", ['file_id' => ($this->file)($number)])->assertOk();
    expect(DB::table('payments')->value('expires_at'))->toStartWith('9999-12-31');
});

it('returns an unlimited proof hold to a fresh reservation window after rejection', function () {
    DB::table('reason_codes')->updateOrInsert(['domain' => 'payments', 'code' => 'AMOUNT_MISMATCH'], ['label' => 'Nominal tidak sesuai', 'active' => true]);
    $number = ($this->open)();
    ($this->write)("payments/$number/proofs", ['file_id' => ($this->file)($number)])->assertOk();
    expect(DB::table('stock_expiry_work')->value('due_at'))->toStartWith('9999');
    ($this->finance)();
    ($this->write)("admin/payments/$number/review-claims", ['action' => 'CLAIM'])->assertOk();
    ($this->write)("admin/payments/$number/decisions", ['decision' => 'REJECT', 'reason_code' => 'AMOUNT_MISMATCH'])->assertOk();
    $limit = now()->addMinutes(61)->timestamp;
    expect(strtotime(DB::table('stock_expiry_work')->value('due_at')))->toBeLessThan($limit)
        ->and(strtotime(DB::table('payment_hold_extensions')->value('expires_at')))->toBeLessThan($limit)
        ->and(strtotime(DB::table('stock_reservations')->max('expires_at')))->toBeLessThan($limit);

    ($this->login)($this->buyer);
    $retry = ($this->open)();
    ($this->write)("payments/$retry/proofs", ['file_id' => ($this->file)($retry)])->assertOk();
    expect(DB::table('payments')->where('number', $retry)->value('expires_at'))->toStartWith('9999')
        ->and(DB::table('stock_expiry_work')->value('due_at'))->toStartWith('9999');
});

it('filters staff payments by customer and search terms', function () {
    $number = ($this->open)();
    $staff = ($this->finance)();
    $url = '/api/v1/admin/payments';

    $this->getJson($url.'?customer_id='.$this->buyer->id)->assertOk()
        ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.number', $number)->assertJsonPath('data.0.customer_name', 'Buyer');
    $this->getJson($url.'?customer_id='.$staff->id)->assertOk()->assertJsonPath('meta.total', 0);
    $this->getJson($url.'?q='.urlencode($number))->assertOk()->assertJsonPath('meta.total', 1);
    $this->getJson($url.'?q=Buyer')->assertOk()->assertJsonPath('meta.total', 1);
    $this->getJson($url.'?q=tidak-ada')->assertOk()->assertJsonPath('meta.total', 0);
});

it('reports paid net purchases and active orders on the customer support summary', function () {
    $number = ($this->open)();
    ($this->write)("payments/$number/proofs", ['file_id' => ($this->file)($number)])->assertOk();
    $staff = ($this->finance)();
    ($this->write)("admin/payments/$number/review-claims", ['action' => 'CLAIM'])->assertOk();
    ($this->write)("admin/payments/$number/decisions", [
        'decision' => 'APPROVE',
        'bank_tx_ref' => 'TRX-1',
        'received_amount' => $this->invoice->total_amount,
    ])->assertOk()->assertJsonPath('data.status', 'PAID');

    $staff->givePermissionTo('customers.customer.view');
    $this->getJson('/api/v1/admin/customers/'.$this->buyer->id)->assertOk()
        ->assertJsonPath('data.paid_total_amount', $this->invoice->total_amount)
        ->assertJsonPath('data.active_order_count', 1);
});

it('hides latest Komerce reconciliation status from staff without reconciliation access', function () {
    config(['services.komerce.payment_key' => 'fake-payment-key']);
    Cache::forget('komerce.payment.methods');
    Http::fake([
        '*api/v1/user/methods' => Http::response(komerceFixture('methods.json')),
        '*api/v1/user/payment/create' => Http::response(komerceFixture('documented-create-va.json')),
    ]);
    [$number] = createKomerceIntent($this);

    $staff = ($this->finance)();
    $staff->syncRoles([]);
    $staff->givePermissionTo('payments.payment.view');
    expect($staff->can('payments.payment.view'))->toBeTrue()
        ->and($staff->can('payments.reconciliation.view'))->toBeFalse();
    $this->getJson("/api/v1/admin/payments/$number")->assertOk()->assertJsonMissingPath('data.latest_reconciliation_status');
});
