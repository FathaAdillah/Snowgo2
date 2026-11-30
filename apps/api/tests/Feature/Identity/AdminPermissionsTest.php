<?php

use App\Models\User;
use App\Modules\Identity\Sessions\DeviceSessions;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

uses(DatabaseTruncation::class);

it('denies every admin business route to an active staff session with no grants', function () {
    $staff = User::factory()->staff()->create(['two_factor_confirmed_at' => now()]);
    $this->actingAs($staff)->withHeader('Origin', config('auth.admin_url'))->withSession([
        DeviceSessions::SURFACE_KEY => 'STAFF',
        'staff.version' => $staff->staff_session_version,
        'staff.started' => now()->timestamp,
        'staff.seen' => now()->timestamp,
    ]);
    $this->getJson('/api/v1/admin/auth/me')->assertOk();

    $sessionOnlyRoutes = array_map(fn (string $name) => 'staff.auth.'.$name, ['login', 'enroll', 'confirm', 'verify', 'me', 'logout', 'step-up']);
    $checked = 0;
    foreach (Route::getRoutes() as $route) {
        if (! str_starts_with($route->uri(), 'api/v1/admin/') || in_array($route->getName(), $sessionOnlyRoutes, true)) {
            continue;
        }

        $parameters = [];
        foreach ($route->parameterNames() as $parameter) {
            $parameters[$parameter] = match ($parameter) {
                'id' => str_starts_with($route->uri(), 'api/v1/admin/files/') ? (string) Str::ulid() : '1',
                'action' => str_contains($route->uri(), 'preorder-campaigns') ? 'SCHEDULE' : 'CANCEL',
                default => '1',
            };
        }
        $method = $route->methods()[0];
        $url = route($route->getName(), $parameters, absolute: false);
        $response = $this->json($method, $url);
        $this->assertSame(403, $response->status(), "$method $url");
        $response->assertJsonPath('code', 'FORBIDDEN');
        $checked++;
    }

    expect($checked)->toBeGreaterThan(0);
});
