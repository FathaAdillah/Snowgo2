<?php

use App\Models\User;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\DatabaseTruncation;

uses(DatabaseTruncation::class);

it('does not grant cross-origin browser reads or preflights', function () {
    $this->withHeader('Origin', 'https://external.example');

    foreach ([
        $this->getJson('/api/v1/products')->assertOk(),
        $this->get('/sanctum/csrf-cookie')->assertNoContent(),
        $this->options('/api/v1/auth/login', [], ['Access-Control-Request-Method' => 'POST'])->assertNoContent(),
    ] as $response) {
        $response->assertHeaderMissing('Access-Control-Allow-Origin')
            ->assertHeaderMissing('Access-Control-Allow-Credentials');
    }
});

it('accepts a first-party session login with its CSRF cookie and rejects a missing token without fetch metadata', function () {
    config(['sanctum.stateful' => ['localhost']]);
    $customer = User::factory()->create();
    $credentials = ['email' => $customer->email, 'password' => UserFactory::PASSWORD];
    $this->withHeader('Origin', 'http://localhost')->withCredentials();
    $bootstrap = $this->get('http://localhost/sanctum/csrf-cookie')->assertNoContent();
    $cookie = config('session.cookie');
    $this->withCookie($cookie, $bootstrap->getCookie($cookie)->getValue());
    $xsrf = $bootstrap->getCookie('XSRF-TOKEN', decrypt: false)->getValue();
    $login = function (array $headers = []) use ($credentials) {
        app('auth')->forgetGuards();
        app('session')->forgetDrivers();
        app()->forgetInstance('session.store');

        return $this->postJson('http://localhost/api/v1/auth/login', $credentials, $headers);
    };

    // Laravel skips CSRF validation in the testing environment.
    app()->detectEnvironment(fn () => 'local');
    try {
        $login()->assertStatus(419)->assertJsonPath('code', 'CSRF_TOKEN_MISMATCH');
        $this->assertDatabaseMissing('sessions', ['user_id' => $customer->id]);

        $login(['X-XSRF-TOKEN' => $xsrf])->assertOk();
        $this->assertDatabaseHas('sessions', ['user_id' => $customer->id, 'surface' => 'CUSTOMER']);
    } finally {
        app()->detectEnvironment(fn () => 'testing');
    }
});
