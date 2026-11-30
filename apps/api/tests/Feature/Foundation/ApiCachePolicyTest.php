<?php

use App\Models\User;
use App\Modules\Identity\Sessions\DeviceSessions;
use Illuminate\Foundation\Testing\DatabaseTruncation;

uses(DatabaseTruncation::class);

it('prevents storing private data, authentication responses and API errors', function () {
    $this->getJson('/api/v1/cart')->assertUnauthorized()->assertHeaderContains('Cache-Control', 'no-store');
    $this->getJson('/api/v1/missing-resource')->assertNotFound()->assertHeaderContains('Cache-Control', 'no-store');
    $this->get('/sanctum/csrf-cookie')->assertNoContent()->assertHeaderContains('Cache-Control', 'no-store');
    $this->postJson('/api/v1/auth/login')->assertUnprocessable()->assertHeaderContains('Cache-Control', 'no-store');

    $customer = User::factory()->create();
    $this->actingAs($customer)->withHeader('Origin', 'http://localhost')->withSession([DeviceSessions::SURFACE_KEY => 'CUSTOMER'])
        ->getJson('/api/v1/cart')->assertOk()->assertHeaderContains('Cache-Control', 'no-store');
});
