<?php

use App\Models\User;
use App\Modules\Cart\CustomerCart;
use App\Modules\Identity\Sessions\DeviceSessions;
use App\Modules\Shipping\DomesticQuotes;
use App\Modules\Shipping\KomerceFreight;
use App\Modules\Shipping\ProviderFreight;
use App\Support\Http\ApiProblem;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Checkout\PreparesCheckout;

uses(DatabaseTruncation::class, PreparesCheckout::class);

beforeEach(function () {
    $this->prepareCheckout();
    config(['services.komerce.delivery_key' => 'test-only']);
    config(['sanctum.stateful' => ['localhost', 'admin.localhost'], 'auth.admin_url' => 'http://admin.localhost']);
    $this->seed(PermissionSeeder::class);
    $staff = User::factory()->staff()->create(['two_factor_confirmed_at' => now()])->refresh();
    $this->staff = $staff;
    $staff->assignRole('admin');
    $this->actingAs($staff)->withHeader('Origin', 'http://admin.localhost')->withSession([
        DeviceSessions::SURFACE_KEY => 'STAFF',
        'staff.version' => $staff->staff_session_version,
        'staff.started' => now()->timestamp,
        'staff.seen' => now()->timestamp,
    ]);
    Http::preventStrayRequests();
});

it('proxies Komerce destinations and persists an audited idempotent region mapping', function () {
    DB::table('provider_modes')->updateOrInsert(['key' => 'shipping'], ['value' => 'api_co_id', 'revision' => 1]);
    Http::fake(['*destination/search*' => Http::response(['meta' => ['status' => 'success'], 'data' => [
        ['id' => 987654, 'label' => 'Kecamatan Contoh, Kota Contoh'],
    ]])]);
    $this->getJson('/api/v1/admin/komerce-destinations?keyword=Contoh')->assertOk()
        ->assertJsonPath('data.0.id', '987654');
    $this->putJson('/api/v1/admin/regions/'.$this->district.'/komerce-destination', [
        'destination_id' => '987654',
        'label' => 'Kecamatan Contoh, Kota Contoh',
    ], ['Idempotency-Key' => (string) Str::uuid()])->assertOk()
        ->assertJsonPath('data.destination_id', '987654');
    $this->assertDatabaseHas('komerce_destinations', ['region_id' => $this->district, 'destination_id' => '987654']);
    $this->assertDatabaseHas('audit_logs', ['action' => 'KomerceDestinationMapped', 'subject_type' => 'region']);
    Http::assertSentCount(1);
});

it('requires the delivery key only for Komerce destination search', function () {
    config(['services.komerce.delivery_key' => null]);
    Http::fake();

    $this->getJson('/api/v1/admin/komerce-destinations?keyword=Contoh')
        ->assertStatus(409)
        ->assertJsonPath('code', 'KOMERCE_DELIVERY_KEY_MISSING')
        ->assertJsonPath('message', 'KOMERCE_DELIVERY_KEY belum diisi');
    $this->putJson('/api/v1/admin/regions/'.$this->district.'/komerce-destination', [
        'destination_id' => '987654',
        'label' => 'Kecamatan Contoh, Kota Contoh',
    ], ['Idempotency-Key' => (string) Str::uuid()])->assertOk();
    Http::assertNothingSent();
});

it('returns upstream retry-after details for destination rate limits', function () {
    Http::fake(['*destination/search*' => Http::response(['message' => 'rate limited'], 429, ['Retry-After' => '30'])]);

    $this->getJson('/api/v1/admin/komerce-destinations?keyword=Contoh')
        ->assertStatus(429)
        ->assertHeader('Retry-After', '30')
        ->assertJsonPath('meta.retry_after', 30);
});

it('does not fall back to manual rates in RajaOngkir shipping mode', function () {
    DB::table('provider_modes')->updateOrInsert(['key' => 'shipping'], ['value' => 'rajaongkir', 'revision' => 1]);
    app(CustomerCart::class)->set($this->buyer->id, $this->rts);
    $cart = DB::table('carts')->where('user_id', $this->buyer->id)->first();

    expect(fn () => ProviderFreight::withLookup(fn (bool $lookup) => app(DomesticQuotes::class)->resolve(
        $cart,
        ['district_id' => $this->district],
        501,
        null,
        CarbonImmutable::now()->addDay(),
        $lookup,
        2010,
    )))->toThrow(ApiProblem::class, 'Ongkir belum tersedia untuk rute ini.');
    Http::assertNothingSent();
});

it('returns no rate on Komerce quote failures instead of falling back to manual rates', function () {
    DB::table('provider_modes')->updateOrInsert(['key' => 'shipping'], ['value' => 'rajaongkir', 'revision' => 1]);
    $warehouse = DB::table('warehouses')->where(['is_default' => true, 'active' => true])->firstOrFail();
    foreach (array_unique([$warehouse->district_id, $this->district]) as $index => $region) {
        DB::table('komerce_destinations')->insert([
            'region_id' => $region,
            'destination_id' => (string) (987650 + $index),
            'label' => 'Test region',
            'mapped_by' => $this->staff->id,
        ]);
    }
    app(CustomerCart::class)->set($this->buyer->id, $this->rts);
    $cart = DB::table('carts')->where('user_id', $this->buyer->id)->first();
    Cache::flush();
    Http::fake(['*tariff/api/v1/calculate*' => Http::response(['meta' => ['status' => 'error']], 503)]);

    expect(fn () => ProviderFreight::withLookup(fn (bool $lookup) => app(DomesticQuotes::class)->resolve(
        $cart,
        ['district_id' => $this->district],
        501,
        null,
        CarbonImmutable::now()->addDay(),
        $lookup,
        2010,
    )))->toThrow(ApiProblem::class, 'Ongkir belum tersedia untuk rute ini.');
    Http::assertSentCount(1);
});

it('isolates Komerce and api.co.id freight rows in both query directions', function () {
    config(['services.api_co_id.key' => 'test-only']);
    $courier = DB::table('couriers')->where('code', 'LOCAL')->firstOrFail();
    $service = DB::table('courier_services')->where(['courier_id' => $courier->id, 'code' => 'REG'])->firstOrFail();
    DB::table('courier_region_codes')->updateOrInsert(['region_id' => $this->district], ['code' => 'API-TEST']);
    DB::table('komerce_destinations')->updateOrInsert(['region_id' => $this->district], [
        'destination_id' => '987654',
        'label' => 'Kecamatan Contoh',
        'mapped_by' => $this->staff->id,
    ]);
    foreach ([
        ['provider' => 'API_CO_ID', 'origin_code' => 'API-TEST', 'destination_code' => 'API-TEST', 'quote_id' => 'API-QUOTE'],
        ['provider' => 'KOMERCE', 'origin_code' => '987654', 'destination_code' => '987654', 'quote_id' => 'KOM-QUOTE'],
    ] as $row) {
        DB::table('provider_freights')->insert($row + [
            'weight_g' => 501,
            'service_id' => $service->id,
            'price' => 10000,
            'handling_fee' => 0,
            'provider_details' => json_encode(['shipping_name' => 'LOCAL', 'shipping_type' => 'REG', 'shipping_cost' => 10000]),
            'amount' => 10000,
            'eta_min_days' => 1,
            'eta_max_days' => 2,
            'expires_at' => now()->addDay(),
        ]);
    }

    $apiRows = ProviderFreight::offers($this->district, $this->district, 501, false);
    $komerceRows = KomerceFreight::offers($this->district, $this->district, 501, false);
    expect($apiRows)->toHaveCount(1)->and($apiRows->first()->provider)->toBe('API_CO_ID')
        ->and($komerceRows)->toHaveCount(1)->and($komerceRows->first()->provider)->toBe('KOMERCE');
});

it('reports missing Komerce readiness, gates inactive endpoints and checks staff permissions', function () {
    config(['services.komerce.delivery_key' => null, 'services.komerce.shipper_phone' => null]);
    $this->getJson('/api/v1/admin/provider-modes')->assertOk()
        ->assertJsonPath('data.shipping.options.1.ready', false)
        ->assertJsonPath('data.shipping.options.1.reasons.0', 'KOMERCE_DELIVERY_KEY belum diisi')
        ->assertJsonPath('data.shipping.options.1.reasons.1', 'KOMERCE_SHIPPER_PHONE belum diisi')
        ->assertJsonPath('data.shipping.options.1.reasons.2', 'Wilayah gudang belum dipetakan ke Komerce');

    DB::table('provider_modes')->updateOrInsert(['key' => 'shipping'], ['value' => 'api_co_id', 'revision' => 1]);
    $this->postJson('/api/v1/admin/shipments/SHP-MISSING/komerce-orders', [], ['Idempotency-Key' => 'inactive-awb'])
        ->assertStatus(409)->assertJsonPath('code', 'PROVIDER_MODE_INACTIVE');
    $this->postJson('/api/v1/admin/komerce-pickups', [], ['Idempotency-Key' => 'inactive-pickup'])
        ->assertStatus(409)->assertJsonPath('code', 'PROVIDER_MODE_INACTIVE');
    $this->getJson('/api/v1/admin/shipment-labels?page=page_1')
        ->assertStatus(409)->assertJsonPath('code', 'PROVIDER_MODE_INACTIVE');

    DB::table('provider_modes')->updateOrInsert(['key' => 'shipping'], ['value' => 'rajaongkir', 'revision' => 2]);
    $this->staff->syncRoles([]);
    $this->postJson('/api/v1/admin/shipments/SHP-MISSING/komerce-orders', [], ['Idempotency-Key' => 'denied-awb'])
        ->assertForbidden();
    Http::assertNothingSent();
});

it('deduplicates delivery webhook payloads before refreshing provider history', function () {
    $payload = ['order_no' => 'KOM-UNKNOWN', 'cnote' => 'AWB-UNKNOWN', 'status' => 'Dikirim'];

    $this->postJson('/api/v1/webhooks/komerce/delivery', $payload)->assertOk();
    $this->postJson('/api/v1/webhooks/komerce/delivery', $payload)->assertOk();
    $this->postJson('/api/v1/webhooks/komerce/delivery', ['order_no' => '', 'cnote' => 'x', 'status' => ''])->assertStatus(422);

    $this->assertDatabaseCount('provider_webhook_events', 1);
    Http::assertNothingSent();
});
