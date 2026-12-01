<?php

use App\Models\User;
use App\Modules\Cart\CustomerCart;
use App\Modules\Identity\Sessions\DeviceSessions;
use App\Modules\Payments\BankAccounts;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Checkout\PreparesCheckout;

uses(DatabaseTruncation::class, PreparesCheckout::class);

beforeEach(function () {
    config([
        'services.komerce.payment_key' => null,
        'services.komerce.callback_key' => null,
        'services.komerce.delivery_key' => null,
    ]);
    DB::table('provider_modes')->insertOrIgnore([
        ['key' => 'payment', 'value' => 'manual', 'revision' => 0],
        ['key' => 'shipping', 'value' => 'api_co_id', 'revision' => 0],
    ]);
    $this->prepareCheckout();
    ($this->login)($this->buyer);
    app(CustomerCart::class)->set($this->buyer->id, $this->rts);
    [$quote] = ($this->finalQuote)($this->body);
    ($this->confirm)($quote)->assertCreated();
    $this->invoice = DB::table('invoices')->sole();
    DB::transaction(fn () => BankAccounts::save(null, ['code' => 'MAIN', 'bank_code' => 'BANK', 'account_number' => '123456789', 'holder_name' => 'Shop', 'active' => true], $this->buyer->id));
    $this->openSession = function (array $permissions = [], bool $stepUp = false, ?string $role = null) {
        $this->seed(PermissionSeeder::class);
        config(['sanctum.stateful' => ['localhost', 'admin.localhost'], 'auth.admin_url' => 'http://admin.localhost']);
        $staff = User::factory()->staff()->create(['two_factor_confirmed_at' => now()])->refresh();
        if ($permissions !== []) {
            $staff->givePermissionTo($permissions);
        }
        if ($role !== null) {
            $staff->assignRole($role);
        }
        $session = [
            DeviceSessions::SURFACE_KEY => 'STAFF',
            'staff.version' => $staff->staff_session_version,
            'staff.started' => now()->timestamp,
            'staff.seen' => now()->timestamp,
        ];
        if ($stepUp) {
            $session['staff.step_up'] = now()->timestamp;
        }
        $this->actingAs($staff)->withHeader('Origin', 'http://admin.localhost')->withSession($session);

        return $staff;
    };
    $this->adminWrite = fn (string $path, array $body, string $key = 'mode-test') => $this->putJson('/api/v1/admin/provider-modes/'.$path, $body, ['Idempotency-Key' => $key]);
});

it('returns defaults, readiness details, staff identity modes, and public modes', function () {
    $this->assertDatabaseHas('provider_modes', ['key' => 'payment', 'value' => 'manual', 'revision' => 0]);
    $this->assertDatabaseHas('provider_modes', ['key' => 'shipping', 'value' => 'api_co_id', 'revision' => 0]);
    $this->getJson('/api/v1/provider-modes')->assertOk()
        ->assertJsonPath('data.payment', 'manual')
        ->assertJsonPath('data.shipping', 'api_co_id');

    ($this->openSession)(['admin.setting.view', 'admin.setting.manage']);
    $this->getJson('/api/v1/admin/provider-modes')->assertOk()
        ->assertJsonPath('data.payment.value', 'manual')
        ->assertJsonPath('data.payment.revision', 0)
        ->assertJsonPath('data.payment.options.0.label', 'Manual (transfer + verifikasi staf)')
        ->assertJsonPath('data.payment.options.0.ready', true)
        ->assertJsonPath('data.payment.options.1.label', 'RajaOngkir (VA & QRIS)')
        ->assertJsonPath('data.payment.options.1.reasons.0', 'KOMERCE_PAYMENT_KEY belum diisi')
        ->assertJsonPath('data.payment.options.1.reasons.1', 'KOMERCE_CALLBACK_KEY belum diisi')
        ->assertJsonPath('data.payment.options.1.reasons.2', 'Adapter Payment Service belum tersedia')
        ->assertJsonPath('data.shipping.value', 'api_co_id')
        ->assertJsonPath('data.shipping.options.0.label', 'api.co.id (ongkir realtime, resi manual)')
        ->assertJsonPath('data.shipping.options.1.label', 'RajaOngkir penuh (AWB, pickup, label, tracking)')
        ->assertJsonPath('data.shipping.options.1.reasons.0', 'KOMERCE_DELIVERY_KEY belum diisi')
        ->assertJsonPath('data.shipping.options.1.reasons.1', 'KOMERCE_SHIPPER_PHONE belum diisi')
        ->assertJsonPath('data.shipping.options.1.reasons.2', 'Wilayah gudang belum dipetakan ke Komerce');
    $this->getJson('/api/v1/admin/auth/me')->assertOk()
        ->assertJsonPath('data.modes.payment', 'manual')
        ->assertJsonPath('data.modes.shipping', 'api_co_id');
});

it('requires step-up, blocks unready providers, audits successful revisions, and rejects stale edits', function () {
    ($this->openSession)([], false, 'admin');
    $body = ['value' => 'rajaongkir', 'revision' => 0];
    ($this->adminWrite)('payment', $body, 'no-step-up')->assertForbidden()->assertJsonPath('code', 'STEP_UP_REQUIRED');
    $this->withSession(['staff.step_up' => now()->timestamp]);
    ($this->adminWrite)('unknown', ['value' => 'manual', 'revision' => 0], 'unknown-area')->assertNotFound();
    ($this->adminWrite)('payment', ['value' => 'invalid', 'revision' => 0], 'invalid-value')->assertUnprocessable();
    ($this->adminWrite)('payment', $body, 'not-ready')->assertStatus(409)->assertJsonPath('code', 'PROVIDER_NOT_READY')
        ->assertJsonPath('errors.reasons.2', 'Adapter Payment Service belum tersedia');
    $this->assertDatabaseHas('provider_modes', ['key' => 'payment', 'value' => 'manual', 'revision' => 0]);
    $this->assertDatabaseMissing('audit_logs', ['action' => 'ProviderModeChanged']);
    ($this->adminWrite)('payment', ['value' => 'manual', 'revision' => 0], 'same-value')->assertOk()
        ->assertJsonPath('data.value', 'manual')
        ->assertJsonPath('data.revision', 1);
    $this->assertDatabaseHas('audit_logs', ['action' => 'ProviderModeChanged', 'subject_type' => 'setting']);
    $this->assertDatabaseHas('outbox_events', ['event_type' => 'ProviderModeChanged', 'aggregate_type' => 'provider_mode']);
    $audit = DB::table('audit_logs')->where('action', 'ProviderModeChanged')->sole();
    expect(json_decode($audit->before, true))->toBe(['key' => 'payment', 'value' => 'manual'])
        ->and(json_decode($audit->after, true))->toBe(['key' => 'payment', 'value' => 'manual']);
    ($this->adminWrite)('payment', ['value' => 'manual', 'revision' => 0], 'stale')->assertStatus(409)->assertJsonPath('code', 'REVISION_CONFLICT');
});

it('denies mode changes without manage permission', function () {
    ($this->openSession)(['admin.setting.view']);
    $this->withSession(['staff.step_up' => now()->timestamp]);
    ($this->adminWrite)('payment', ['value' => 'manual', 'revision' => 0])->assertForbidden();
});

it('blocks customer manual payment and shipping-master writes while preserving staff proof review', function () {
    $intent = ['invoice_numbers' => [$this->invoice->number], 'bank_account_code' => 'MAIN'];
    $number = $this->postJson('/api/v1/payments', $intent, ['Idempotency-Key' => 'open-before-mode'])->assertOk()->json('data.number');
    $file = (string) Str::ulid();
    DB::table('stored_files')->insert([
        'public_id' => $file, 'owner_type' => 'payment', 'owner_id' => DB::table('payments')->where('number', $number)->value('id'),
        'collection' => 'payment_proof', 'uploaded_by' => $this->buyer->id, 'status' => 'READY', 'object_key' => 'proof/'.$file,
        'mime' => 'image/png', 'size_bytes' => 100, 'sha256' => str_repeat('a', 64),
    ]);
    $this->postJson("/api/v1/payments/$number/proofs", ['file_id' => $file], ['Idempotency-Key' => 'proof-before-mode'])->assertOk();
    DB::table('provider_modes')->where('key', 'payment')->update(['value' => 'rajaongkir']);
    DB::table('provider_modes')->where('key', 'shipping')->update(['value' => 'rajaongkir']);
    $this->postJson('/api/v1/payments', $intent, ['Idempotency-Key' => 'open-after-mode'])->assertStatus(409)->assertJsonPath('code', 'PROVIDER_MODE_INACTIVE');
    $this->postJson("/api/v1/payments/$number/proofs", ['file_id' => $file], ['Idempotency-Key' => 'proof-after-mode'])->assertStatus(409)->assertJsonPath('code', 'PROVIDER_MODE_INACTIVE');
    $this->getJson('/api/v1/bank-accounts')->assertOk()->assertJsonPath('data', []);

    ($this->openSession)([], false, 'admin');
    DB::table('reason_codes')->insert(['code' => 'WRONG', 'label' => 'Wrong reference', 'domain' => 'payments']);
    $this->postJson("/api/v1/admin/payments/$number/review-claims", ['action' => 'CLAIM'], ['Idempotency-Key' => 'claim-after-mode'])->assertOk();
    $this->postJson("/api/v1/admin/payments/$number/decisions", ['decision' => 'REJECT', 'reason_code' => 'WRONG'], ['Idempotency-Key' => 'decision-after-mode'])->assertOk()
        ->assertJsonPath('data.status', 'REJECTED');
    $this->postJson('/api/v1/admin/couriers', ['code' => 'test-courier', 'name' => 'Test Courier', 'active' => true], ['Idempotency-Key' => 'courier-after-mode'])->assertStatus(409)->assertJsonPath('code', 'PROVIDER_MODE_INACTIVE');
    $this->getJson('/api/v1/admin/couriers')->assertOk();
});
