<?php

use App\Models\User;
use App\Modules\Cart\CustomerCart;
use App\Modules\Identity\Sessions\DeviceSessions;
use App\Modules\Shipping\DomesticQuotes;
use App\Support\Http\ApiProblem;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\DatabaseTruncation;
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

    expect(fn () => app(DomesticQuotes::class)->resolve(
        $cart,
        ['district_id' => $this->district],
        501,
        null,
        CarbonImmutable::now()->addDay(),
        true,
        2010,
    ))->toThrow(ApiProblem::class, 'Ongkir belum tersedia untuk rute ini.');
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
