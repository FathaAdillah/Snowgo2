<?php

use App\Models\User;
use App\Modules\Administration\Http\Middleware\LocalOperatorAccess;
use App\Modules\Foundation\Outbox\Relay;
use App\Modules\Identity\Http\Middleware\EnsureIdentity;
use App\Modules\Identity\Http\Middleware\StaffOrigin;
use App\Modules\Identity\Mail\StaffEmailChange;
use App\Modules\Identity\Mail\StaffInvitation;
use App\Modules\Identity\Staff\StaffAccess;
use Database\Factories\UserFactory;
use Database\Seeders\PermissionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use PragmaRX\Google2FA\Google2FA;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(DatabaseTruncation::class);

beforeEach(function () {
    config(['queue.default' => 'sync', 'sanctum.stateful' => ['admin.localhost', 'localhost'], 'auth.admin_url' => 'http://admin.localhost']);
    $this->seed(PermissionSeeder::class);
    Mail::fake();
    $this->cookie = null;
    $this->send = function ($method, $path, $data = [], $origin = 'http://admin.localhost', $headers = []) {
        app('auth')->forgetGuards();
        app('session')->forgetDrivers();
        app()->forgetInstance('session.store');
        $this->defaultCookies = $this->cookie ? [config('session.cookie') => $this->cookie] : [];
        $this->defaultHeaders = ['Origin' => $origin, 'Idempotency-Key' => 'staff-test-key', ...$headers];
        $response = $this->withCredentials()->json($method, $origin.$path, $data);
        $this->cookie = $response->getCookie(config('session.cookie'))?->getValue() ?? $this->cookie;

        return $response;
    };
    $this->auth = fn ($path, $data = []) => ($this->send)('POST', '/api/v1/admin/auth/'.$path, $data);
    $this->otp = fn ($secret) => app(Google2FA::class)->oathTotp($secret, intdiv(now()->timestamp, 30));
    $this->staff = function ($role) {
        $user = User::factory()->staff()->create(['two_factor_secret' => app(Google2FA::class)->generateSecretKey(32), 'two_factor_confirmed_at' => now()]);
        $user->assignRole($role);

        return $user;
    };
    $this->login = function ($user) {
        ($this->auth)('login', ['email' => $user->email, 'password' => UserFactory::PASSWORD])->assertOk();

        return ($this->auth)('mfa-challenges', ['code' => ($this->otp)($user->two_factor_secret)])->assertOk();
    };
});

it('invites a superadmin without a default password and consumes enrollment and recovery exactly once', function () {
    $this->freezeTime();
    $email = 'root@example.test';
    $this->artisan('staff:invite', ['email' => $email, '--role' => StaffAccess::SUPER])->assertSuccessful();
    $credentials = ['email' => $email, 'password' => UserFactory::PASSWORD];
    ($this->auth)('login', $credentials)->assertUnauthorized();
    app(Relay::class)->publish();
    $token = Mail::sent(StaffInvitation::class)->sole()->token;
    $enroll = ($this->auth)('mfa-enrollments', ['token' => $token, 'password' => UserFactory::PASSWORD])->assertOk();
    $enroll->assertHeaderContains('Cache-Control', 'no-store');
    $uri = parse_url($enroll->json('data.otpauth_uri'));
    expect([$uri['scheme'], $uri['host'], rawurldecode($uri['path'])])->toBe(['otpauth', 'totp', '/Snowego Admin:'.$email]);
    parse_str($uri['query'], $options);
    expect([$options['issuer'], $options['digits'], $options['period'], $options['algorithm']])->toBe(['Snowego Admin', '6', '30', 'SHA1']);
    $secret = $options['secret'];
    expect($secret)->toBe($enroll->json('data.secret'));
    $code = ($this->otp)($secret);
    $step = intdiv(now()->timestamp, 30);
    $valid = array_map(fn ($offset) => app(Google2FA::class)->oathTotp($secret, $step + $offset), [-1, 0, 1]);
    $wrong = collect(['000000', '000001', '000002', '000003'])->first(fn ($candidate) => ! in_array($candidate, $valid, true));
    ($this->auth)('mfa-enrollment-verifications', ['token' => $token, 'code' => 'xxxxxx'])->assertUnprocessable();
    ($this->auth)('mfa-enrollment-verifications', ['token' => $token, 'code' => $wrong])->assertUnprocessable()->assertJsonPath('code', 'INVALID_CHALLENGE')->assertJsonMissingPath('data.recovery_codes');
    $codes = ($this->auth)('mfa-enrollment-verifications', compact('token', 'code'))->assertOk()->json('data.recovery_codes');
    expect($codes)->toHaveCount(8);
    expect(DB::table('users')->sole()->two_factor_secret)->not->toContain($secret);
    expect(DB::table('users')->sole()->two_factor_recovery_codes)->not->toContain($codes[0]);
    $this->assertDatabaseEmpty('staff_invitations');
    ($this->auth)('mfa-enrollment-verifications', compact('token', 'code'))->assertUnprocessable();
    ($this->auth)('login', $credentials)->assertOk()->assertJsonPath('data.challenge_required', true);
    ($this->send)('GET', '/api/v1/admin/auth/me')->assertUnauthorized();
    ($this->auth)('mfa-challenges', compact('code'))->assertUnprocessable();
    $before = $this->cookie;
    ($this->auth)('mfa-challenges', ['code' => $codes[0]])->assertOk()->assertJsonPath('data.surface', 'STAFF');
    expect($this->cookie)->not->toBe($before);
    ($this->send)('GET', '/api/v1/admin/auth/me')->assertOk();
    ($this->auth)('logout')->assertOk();
    ($this->auth)('login', $credentials)->assertOk();
    ($this->auth)('mfa-challenges', ['code' => $codes[0]])->assertUnprocessable();
    $this->travel(6)->minutes();
    ($this->auth)('mfa-challenges', ['code' => $codes[1]])->assertUnprocessable();
});

it('rejects a customer session, incomplete MFA, disabled staff, bad passwords and the storefront origin', function () {
    ($this->send)('GET', '/api/v1/admin/auth/me')->assertUnauthorized();
    $customer = User::factory()->create();
    $staff = ($this->staff)(StaffAccess::SUPER);
    foreach ([$customer, User::factory()->staff()->create(), User::factory()->staff()->disabled()->create(['two_factor_confirmed_at' => now()])] as $account) {
        ($this->auth)('login', ['email' => $account->email, 'password' => UserFactory::PASSWORD])->assertUnauthorized()->assertJsonPath('code', 'BAD_CREDENTIALS');
    }
    ($this->auth)('login', ['email' => $staff->email, 'password' => 'wrong'])->assertUnauthorized();
    ($this->send)('POST', '/api/v1/admin/auth/login', ['email' => $staff->email, 'password' => UserFactory::PASSWORD], 'http://localhost')->assertForbidden();
    ($this->send)('POST', '/api/v1/auth/login', ['email' => $customer->email, 'password' => UserFactory::PASSWORD], 'http://localhost')->assertOk();
    ($this->send)('GET', '/api/v1/admin/auth/me')->assertForbidden();
    ($this->send)('GET', '/api/v1/admin/staff')->assertForbidden();
});

it('retains the MFA account limit across a new password challenge', function () {
    $staff = ($this->staff)('admin');
    $credentials = ['email' => $staff->email, 'password' => UserFactory::PASSWORD];
    ($this->auth)('login', $credentials)->assertOk();
    foreach (range(1, 5) as $_) {
        ($this->auth)('mfa-challenges', ['code' => 'invalid-recovery'])->assertUnprocessable();
    }
    ($this->auth)('login', $credentials)->assertOk();
    ($this->auth)('mfa-challenges', ['code' => ($this->otp)($staff->two_factor_secret)])->assertTooManyRequests()->assertJsonPath('code', 'THROTTLED');
    ($this->send)('GET', '/api/v1/admin/auth/me')->assertUnauthorized();
    $this->travel(5)->minutes();
    ($this->login)($staff);
});

it('expires an idle or absolutely expired staff session', function (bool $keepActive) {
    ($this->login)(($this->staff)('admin'));
    if ($keepActive) {
        foreach (range(1, 24) as $_) {
            $this->travel(29)->minutes();
            ($this->send)('GET', '/api/v1/admin/auth/me')->assertOk();
        }
    }
    $this->travel($keepActive ? 24 : 30)->minutes();
    ($this->send)('GET', '/api/v1/admin/auth/me')->assertUnauthorized();
})->with([false, true]);

it('limits settings and step-up independently to five requests per minute per staff account', function () {
    $this->freezeTime();
    $staff = ($this->staff)('admin')->givePermissionTo('admin.profile.update');
    ($this->login)($staff);
    $this->travel(31)->seconds();
    $name = ['display_name' => 'Name'];
    foreach (range(1, 5) as $_) {
        ($this->auth)('profile/name', $name)->assertOk();
    }
    ($this->auth)('profile/name', $name)->assertTooManyRequests();
    ($this->auth)('step-up', ['password' => UserFactory::PASSWORD, 'code' => ($this->otp)($staff->two_factor_secret)])->assertOk();
    foreach (range(1, 4) as $_) {
        ($this->auth)('step-up')->assertUnprocessable();
    }
    ($this->auth)('step-up')->assertTooManyRequests();

    ($this->login)(($this->staff)('admin')->givePermissionTo('admin.profile.update'));
    ($this->auth)('profile/name', $name)->assertOk();
    ($this->auth)('step-up')->assertUnprocessable();
    $this->travel(1)->minute();
    ($this->login)($staff);
    ($this->auth)('profile/name', $name)->assertOk();
    ($this->auth)('step-up')->assertUnprocessable();
});

it('keeps each action default-deny and never delegates operator consoles to staff', function () {
    $staff = ($this->staff)('admin');
    $staff->givePermissionTo('admin.staff.view', StaffAccess::LOGS, StaffAccess::DB);
    $effective = ($this->login)($staff)->json('data.permissions');
    expect($effective)->toContain('admin.staff.view')->not->toContain('admin.staff.create', 'admin.staff.sessions.delete', StaffAccess::LOGS, StaffAccess::DB);
    ($this->send)('GET', '/api/v1/admin/staff')->assertOk()->assertJsonPath('data.0.email', $staff->email);
    ($this->send)('POST', '/api/v1/admin/staff', [])->assertForbidden();
    ($this->send)('DELETE', "/api/v1/admin/staff/{$staff->id}/sessions")->assertForbidden();
    $staff->revokePermissionTo('admin.staff.view');
    ($this->send)('GET', '/api/v1/admin/staff')->assertForbidden();
});

it('applies the registered permission bypass only after MFA and protects the last superadmin', function () {
    $root = ($this->staff)(StaffAccess::SUPER);
    $other = ($this->staff)('admin');
    Permission::findOrCreate('future.feature.create', 'web');
    expect($root->getAllPermissions())->toBeEmpty();
    expect(($this->login)($root)->json('data.permissions'))->toContain('future.feature.create')->not->toContain(StaffAccess::LOGS, StaffAccess::DB);
    ($this->send)('GET', '/api/v1/admin/staff')->assertOk();
    ($this->send)('PATCH', "/api/v1/admin/staff/{$other->id}", ['active' => false])->assertForbidden()->assertJsonPath('code', 'STEP_UP_REQUIRED');
    $this->travel(31)->seconds();
    ($this->auth)('step-up', ['password' => UserFactory::PASSWORD, 'code' => ($this->otp)($root->two_factor_secret)])->assertOk();
    ($this->send)('PATCH', "/api/v1/admin/staff/{$root->id}", ['active' => false])->assertConflict();
    ($this->send)('PATCH', "/api/v1/admin/staff/{$root->id}", ['roles' => ['admin']])->assertConflict();
    ($this->send)('PATCH', "/api/v1/admin/staff/{$other->id}", ['active' => false])->assertOk();
    ($this->send)('POST', '/api/v1/admin/staff', ['email' => 'new@example.test', 'role' => 'admin'])->assertCreated();
    ($this->send)('DELETE', "/api/v1/admin/staff/{$other->id}/sessions")->assertOk();
    $this->travel(10)->minutes();
    ($this->send)('DELETE', "/api/v1/admin/staff/{$other->id}/sessions")->assertForbidden();
});

it('manages staff roles with revision checks, protected roles and idempotent writes', function () {
    $roles = '/api/v1/admin/roles';
    ($this->send)('GET', $roles)->assertUnauthorized();
    $root = ($this->staff)(StaffAccess::SUPER);
    ($this->login)($root);
    $catalog = ($this->send)('GET', '/api/v1/admin/permissions')->assertOk()->json('data');
    expect(collect($catalog)->pluck('name'))->toContain('admin.roles.assign_permissions')->not->toContain(...StaffAccess::OPERATOR_TOOLS);
    $data = ['name' => 'packing', 'display_name' => 'Packing', 'description' => 'Pengepakan', 'permissions' => ['reporting.dashboard.view']];
    ($this->send)('POST', $roles, $data)->assertForbidden()->assertJsonPath('code', 'STEP_UP_REQUIRED');
    $this->travel(31)->seconds();
    ($this->auth)('step-up', ['password' => UserFactory::PASSWORD, 'code' => ($this->otp)($root->two_factor_secret)])->assertOk();
    ($this->send)('POST', $roles, $data)->assertCreated();
    ($this->send)('POST', $roles, $data)->assertCreated();
    $role = Role::findByName('packing', 'web');
    $id = $role->getKey();
    $path = "$roles/$id";
    ($this->send)('GET', $path)->assertOk()->assertJsonPath('data.revision', 1)->assertJsonPath('data.deletable', true);
    $changes = ['display_name' => 'Packing Team', 'permissions' => [], 'revision' => 1];
    foreach ([StaffAccess::DB, 'missing.permission'] as $denied) {
        ($this->send)('PATCH', $path, [...$changes, 'permissions' => [$denied]])->assertForbidden();
    }
    $staff = ($this->staff)('packing');
    $version = $staff->fresh()->staff_session_version;
    ($this->send)('PATCH', $path, $changes)->assertOk();
    expect($staff->fresh()->staff_session_version)->toBe($version + 1);
    ($this->send)('PATCH', $path, $changes, headers: ['Idempotency-Key' => 'stale'])->assertConflict();
    ($this->send)('PATCH', "$roles/".Role::findByName(StaffAccess::SUPER)->getKey(), $changes, headers: ['Idempotency-Key' => 'protected'])->assertForbidden();
    ($this->send)('DELETE', "$roles/".Role::findByName('admin')->getKey(), ['revision' => 1])->assertConflict();
    ($this->send)('DELETE', $path, ['revision' => 2])->assertConflict();
    $staff->removeRole($role);
    ($this->send)('DELETE', $path, ['revision' => 2])->assertOk();
    ($this->send)('DELETE', $path, ['revision' => 2])->assertOk();
    ($this->send)('GET', $path)->assertNotFound();
    expect(DB::table('audit_logs')->where('subject_type', 'role')->count())->toBe(3);
});

it('limits read access and delegation to registered grants on staff accounts', function () {
    $staff = ($this->staff)('admin');
    $customer = User::factory()->create();
    ($this->login)($staff);
    ($this->send)('GET', '/api/v1/admin/roles')->assertForbidden();
    ($this->send)('GET', '/api/v1/admin/permissions')->assertForbidden();
    ($this->send)('GET', '/api/v1/admin/staff/role-options')->assertForbidden();
    $staff->givePermissionTo('admin.staff.view', 'admin.staff.assign_roles', 'admin.roles.view', 'admin.roles.create');
    ($this->send)('GET', '/api/v1/admin/staff?search='.urlencode($customer->email))->assertOk()->assertJsonCount(0, 'data');
    $options = ($this->send)('GET', '/api/v1/admin/staff/role-options')->assertOk()->json('data');
    expect(array_column($options, 'value'))->toContain('admin')->not->toContain(StaffAccess::SUPER);
    $data = ['name' => 'new_role', 'display_name' => 'New', 'permissions' => ['admin.staff.update']];
    ($this->send)('POST', '/api/v1/admin/roles', $data)->assertForbidden();
    $staff->givePermissionTo('admin.roles.assign_permissions');
    $this->travel(31)->seconds();
    ($this->auth)('step-up', ['password' => UserFactory::PASSWORD, 'code' => ($this->otp)($staff->two_factor_secret)])->assertOk();
    ($this->send)('POST', '/api/v1/admin/roles', $data)->assertForbidden();
    ($this->send)('POST', '/api/v1/admin/roles', [...$data, 'permissions' => []])->assertCreated();
});

it('finds and paginates staff by display name and persists a delegated role change', function () {
    $root = ($this->staff)(StaffAccess::SUPER);
    $accounts = User::factory()->staff()->count(26)->create(['staff_display_name' => 'Packing Crew']);
    $first = $accounts->first();
    ($this->login)($root);
    $staff = '/api/v1/admin/staff';
    ($this->send)('GET', "$staff?search=packing&status=invited&page=2")->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('meta.last_page', 2)->assertJsonPath('meta.page', 2)->assertJsonPath('meta.per_page', 25)->assertJsonPath('meta.total', 26);
    ($this->send)('GET', "$staff?search=".urlencode($root->email))->assertOk()->assertJsonPath('data.0.manageable', false);
    $this->travel(31)->seconds();
    ($this->auth)('step-up', ['password' => UserFactory::PASSWORD, 'code' => ($this->otp)($root->two_factor_secret)])->assertOk();
    ($this->send)('PATCH', "$staff/$first->id", ['display_name' => 'Team Lead', 'roles' => ['warehouse']])->assertOk();
    ($this->send)('GET', "$staff?search=team%20lead")->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.display_name', 'Team Lead')->assertJsonPath('data.0.roles.0', 'warehouse');
});

it('combines staff status and search without widening delegation or including customers', function () {
    $viewer = ($this->staff)('inventory_staff')->givePermissionTo('admin.staff.view');
    $root = ($this->staff)(StaffAccess::SUPER);
    $root->forceFill(['staff_display_name' => 'Crew lead'])->save();
    $invited = User::factory()->staff()->create(['staff_display_name' => 'Crew member']);
    $disabled = User::factory()->staff()->disabled()->create(['staff_display_name' => 'Crew manager', 'two_factor_confirmed_at' => now()]);
    $disabled->givePermissionTo('admin.staff.update');
    User::factory()->create(['staff_display_name' => 'Crew outsider']);
    ($this->login)($viewer);
    $url = '/api/v1/admin/staff?search=crew&status=';
    foreach (['active' => [$root, false], 'invited' => [$invited, true], 'disabled' => [$disabled, false]] as $status => [$account, $manageable]) {
        ($this->send)('GET', $url.$status)->assertOk()->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $account->id)->assertJsonPath('data.0.manageable', $manageable);
    }
    ($this->send)('GET', $url.'unknown')->assertUnprocessable();
});

it('advertises only enabled operator actions to an MFA-authenticated superadmin', function (string $env, string $role, bool $horizon = false, bool $logs = false, bool $database = false) {
    config(['operator-tools.horizon' => $horizon, 'operator-tools.logs' => $logs, 'operator-tools.database' => $database]);
    $user = ($this->staff)($role);
    if ($role !== StaffAccess::SUPER) {
        $user->givePermissionTo(StaffAccess::OPERATOR_TOOLS);
    }
    ($this->login)($user);
    $previousEnv = app()->environment();
    app()->detectEnvironment(fn () => $env);
    try {
        $permissions = ($this->send)('GET', '/api/v1/admin/auth/me')->assertOk()->json('data.permissions');
        expect($permissions)->toContain('admin.profile.view');
        foreach (StaffAccess::OPERATOR_TOOLS as $ability) {
            $enabled = ($ability === StaffAccess::DB && $env === 'local' && $database) || ($ability === StaffAccess::HORIZON && $horizon) || ($ability === StaffAccess::LOGS && $logs);
            expect(in_array($ability, $permissions, true))->toBe($enabled && $role === StaffAccess::SUPER);
        }
    } finally {
        app()->detectEnvironment(fn () => $previousEnv);
    }
})->with([['local', StaffAccess::SUPER], ['local', StaffAccess::SUPER, true, true], ['local', StaffAccess::SUPER, false, false, true], ['production', StaffAccess::SUPER, false, false, true], ['production', StaffAccess::SUPER], ['local', 'admin', true, true, true], ['production', StaffAccess::SUPER, true, false], ['production', StaffAccess::SUPER, false, true], ['production', StaffAccess::SUPER, true, true], ['production', 'admin', true, true]]);

it('guards each operator console even with explicit operator grants or basic credentials', function ($ability) {
    config(['operator-tools.horizon' => true, 'operator-tools.logs' => true, 'operator-tools.database' => true]);
    Route::get('/operator-check', fn () => response()->noContent())->middleware(['web', LocalOperatorAccess::class.':'.$ability]);
    $console = function ($expected) {
        app()->detectEnvironment(fn () => 'local');
        try {
            ($this->send)('GET', '/operator-check', headers: ['Authorization' => 'Basic '.base64_encode('dbadmin:test')])->assertStatus($expected);
        } finally {
            app()->detectEnvironment(fn () => 'testing');
        }
    };
    $console(401);
    $customer = User::factory()->create();
    ($this->send)('POST', '/api/v1/auth/login', ['email' => $customer->email, 'password' => UserFactory::PASSWORD], 'http://localhost')->assertOk();
    $console(401);
    $staff = ($this->staff)('admin')->givePermissionTo($ability);
    ($this->login)($staff);
    $console(403);
    $root = ($this->staff)(StaffAccess::SUPER);
    ($this->auth)('login', ['email' => $root->email, 'password' => UserFactory::PASSWORD])->assertOk();
    $console(401);
    ($this->auth)('mfa-challenges', ['code' => ($this->otp)($root->two_factor_secret)])->assertOk();
    $console(204);
    ($this->send)('GET', '/operator-check')->assertNotFound();
    $root->removeRole(StaffAccess::SUPER);
    $console(403);
})->with([StaffAccess::LOGS, StaffAccess::DB]);

it('serves the real Horizon page and stats only to an active local superadmin session', function () {
    $read = function (string $path, string $host = 'http://admin.localhost') {
        app()->detectEnvironment(fn () => 'local');
        try {
            return ($this->send)('GET', $path, origin: $host);
        } finally {
            app()->detectEnvironment(fn () => 'testing');
        }
    };
    $paths = ['/horizon', '/horizon/api/stats'];
    foreach ($paths as $path) {
        $read($path)->assertUnauthorized();
    }
    ($this->login)(($this->staff)('admin')->givePermissionTo(StaffAccess::HORIZON));
    foreach ($paths as $path) {
        $read($path)->assertForbidden();
    }
    $root = ($this->staff)(StaffAccess::SUPER);
    ($this->login)($root);
    $page = $read('/horizon')->assertOk()->assertSee('<title>Horizon', false)->assertHeaderContains('Cache-Control', 'no-store');
    $read('/horizon/api/stats')->assertOk()->assertJsonStructure(['status', 'jobsPerMinute']);
    foreach ($paths as $path) {
        $read($path, 'http://localhost')->assertNotFound();
        ($this->send)('GET', $path)->assertNotFound();
    }
    preg_match('/<meta name="csrf-token" content="([^"]+)"/', $page->getContent(), $matches);
    app()->detectEnvironment(fn () => 'local');
    try {
        ($this->send)('POST', '/horizon/api/monitoring', ['tag' => 'example'], headers: ['X-CSRF-TOKEN' => $matches[1]])->assertForbidden();
    } finally {
        app()->detectEnvironment(fn () => 'testing');
    }
    $root->removeRole(StaffAccess::SUPER);
    $read('/horizon/api/stats')->assertForbidden();
    $root->assignRole(StaffAccess::SUPER);
    $this->travel(20)->minutes();
    $read('/horizon/api/stats')->assertOk();
    $this->travel(11)->minutes();
    $read('/horizon/api/stats')->assertUnauthorized();
    ($this->send)('GET', '/api/v1/admin/auth/me')->assertUnauthorized();
});

it('requires every admin business endpoint to have a seeded permission and preserves custom role grants on reseed', function () {
    $role = Role::findByName('admin', 'web');
    $role->revokePermissionTo('foundation.file.create');
    $count = Permission::count();
    $this->seed(PermissionSeeder::class);
    expect(Permission::count())->toBe($count)->and($role->fresh()->hasPermissionTo('foundation.file.create'))->toBeFalse();
    foreach (Route::getRoutes() as $route) {
        if (! str_starts_with($route->uri(), 'api/v1/admin/') || str_starts_with($route->uri(), 'api/v1/admin/auth/')) {
            continue;
        }
        $middleware = $route->gatherMiddleware();
        expect($middleware)->toContain('auth:web');
        if (str_starts_with($route->uri(), 'api/v1/admin/files')) {
            expect($middleware)->toContain('can:files.surface.staff');
        } else {
            expect($middleware)->toContain(StaffOrigin::class, EnsureIdentity::class.':staff');
        }
        $names = collect($middleware)->filter(fn ($m) => str_starts_with($m, 'can:') && ! str_starts_with($m, 'can:files.surface.'));
        expect($names->isNotEmpty())->toBeTrue($route->uri());
        foreach ($names as $name) {
            $this->assertDatabaseHas('permissions', ['name' => substr($name, 4), 'guard_name' => 'web']);
        }
    }
});

it('rejects bypass on another role and refuses to promote a preexisting role with the reserved name', function () {
    expect(fn () => Role::findByName('admin', 'web')->update(['bypasses_permissions' => true]))
        ->toThrow(QueryException::class);
    $reserved = Role::findByName(StaffAccess::SUPER, 'web');
    $reserved->update(['bypasses_permissions' => false]);
    expect(fn () => app(PermissionSeeder::class)->run())->toThrow(LogicException::class);
    expect($reserved->fresh()->getAttribute('bypasses_permissions'))->toBeFalse();
});

it('allows an enrolled ordinary staff member to toggle login MFA only with a grant and fresh credentials', function () {
    $this->freezeTime();
    $staff = ($this->staff)('warehouse');
    $credentials = ['email' => $staff->email, 'password' => UserFactory::PASSWORD];
    ($this->login)($staff);
    $this->travel(31)->seconds();
    $proof = ['current_password' => UserFactory::PASSWORD, 'code' => ($this->otp)($staff->two_factor_secret)];
    ($this->auth)('profile/mfa', ['enabled' => false, ...$proof])->assertForbidden();
    $staff->givePermissionTo('admin.profile.manage_mfa');
    ($this->auth)('profile/mfa', ['enabled' => false, ...$proof, 'current_password' => 'incorrect'])->assertUnprocessable();
    ($this->auth)('profile/mfa', ['enabled' => false, ...$proof])->assertOk();
    ($this->send)('GET', '/api/v1/admin/auth/me')->assertUnauthorized();
    ($this->auth)('login', $credentials)->assertOk()->assertJsonPath('data.challenge_required', false);
    expect(session()->has('staff.version'))->toBeFalse();
    ($this->send)('GET', '/api/v1/admin/auth/me')->assertOk()->assertJsonPath('data.login_mfa_required', false);
    $this->travel(31)->seconds();
    ($this->auth)('profile/mfa', ['enabled' => true, ...$proof, 'code' => ($this->otp)($staff->two_factor_secret)])->assertOk();
    ($this->auth)('login', $credentials)->assertOk()->assertJsonPath('data.challenge_required', true);
    ($this->send)('GET', '/api/v1/admin/auth/me')->assertUnauthorized();
});

it('blocks password-only sessions on promotion and forbids even the superadmin from opting out', function () {
    $this->freezeTime();
    $staff = ($this->staff)('admin');
    $staff->forceFill(['staff_password_only' => true])->save();
    $credentials = ['email' => $staff->email, 'password' => UserFactory::PASSWORD];
    ($this->auth)('login', $credentials)->assertOk()->assertJsonPath('data.challenge_required', false);
    $staff->assignRole(StaffAccess::SUPER);
    ($this->send)('GET', '/api/v1/admin/auth/me')->assertUnauthorized();
    ($this->auth)('login', $credentials)->assertOk()->assertJsonPath('data.challenge_required', true);
    ($this->auth)('mfa-challenges', ['code' => ($this->otp)($staff->two_factor_secret)])->assertOk()->assertJsonPath('data.login_mfa_required', true);
    $this->travel(31)->seconds();
    ($this->auth)('profile/mfa', ['enabled' => false, 'current_password' => UserFactory::PASSWORD, 'code' => ($this->otp)($staff->two_factor_secret)])->assertForbidden();
});

it('updates only the signed-in staff name and rejects a password change without current credentials', function () {
    $this->freezeTime();
    $staff = ($this->staff)('admin');
    $other = ($this->staff)('admin');
    ($this->login)($staff);
    ($this->auth)('profile/name', ['display_name' => 'Nama baru'])->assertForbidden();
    $staff->givePermissionTo('admin.profile.update', 'admin.profile.change_password');
    ($this->auth)('profile/name', ['display_name' => 'Nama baru', 'id' => $other->id])->assertOk();
    ($this->send)('GET', '/api/v1/admin/auth/me')->assertOk()->assertJsonPath('data.display_name', 'Nama baru');
    expect($other->fresh()->getAttribute('staff_display_name'))->toBeNull();
    $this->travel(31)->seconds();
    $data = ['password' => 'replacement-password', 'password_confirmation' => 'replacement-password', 'code' => ($this->otp)($staff->two_factor_secret)];
    ($this->auth)('profile/password', [...$data, 'current_password' => 'incorrect'])->assertUnprocessable();
    ($this->auth)('profile/password', [...$data, 'current_password' => UserFactory::PASSWORD])->assertOk();
    ($this->auth)('login', ['email' => $staff->email, 'password' => UserFactory::PASSWORD])->assertUnauthorized();
    ($this->auth)('login', ['email' => $staff->email, 'password' => $data['password']])->assertOk()->assertJsonPath('data.challenge_required', true);
});

it('changes the login email only after mailbox proof and consumes the request once', function () {
    $this->freezeTime();
    $staff = ($this->staff)(StaffAccess::SUPER);
    ($this->login)($staff);
    $this->travel(31)->seconds();
    $email = 'updated-login@example.test';
    $proof = ['current_password' => UserFactory::PASSWORD, 'code' => ($this->otp)($staff->two_factor_secret)];
    ($this->auth)('profile/email', [...$proof, 'email' => strtoupper($staff->email)])->assertConflict()->assertJsonPath('code', 'IDENTITY_CONFLICT');
    ($this->auth)('profile/email', [...$proof, 'email' => $email])->assertOk();
    expect($staff->fresh()->email)->toBe($staff->email);
    app(Relay::class)->publish();
    $mail = Mail::sent(StaffEmailChange::class)->sole();
    expect($mail->hasTo($email))->toBeTrue();
    ($this->auth)('profile/email/confirm', ['token' => str_repeat('0', 24)])->assertUnprocessable();
    ($this->auth)('profile/email/confirm', ['token' => $mail->token])->assertOk();
    $this->assertDatabaseEmpty('staff_email_changes');
    ($this->auth)('login', ['email' => $staff->email, 'password' => UserFactory::PASSWORD])->assertUnauthorized();
    $this->travel(31)->seconds();
    ($this->login)($staff->fresh());
    ($this->auth)('profile/email/confirm', ['token' => $mail->token])->assertUnprocessable();
});

it('binds a login email change to its owner, expiry and security version', function (string $invalidatedBy) {
    $this->freezeTime();
    $owner = ($this->staff)(StaffAccess::SUPER);
    ($this->login)($owner);
    $this->travel(31)->seconds();
    ($this->auth)('profile/email', ['email' => 'new@example.test', 'current_password' => UserFactory::PASSWORD,
        'code' => ($this->otp)($owner->two_factor_secret)])->assertOk();
    app(Relay::class)->publish();
    $proof = ['token' => Mail::sent(StaffEmailChange::class)->sole()->token];
    if ($invalidatedBy === 'different account') {
        ($this->login)(($this->staff)(StaffAccess::SUPER));
    } elseif ($invalidatedBy === 'expired') {
        $this->travel(16)->minutes();
    } else {
        $owner->increment('staff_session_version');
        $this->travel(31)->seconds();
        ($this->login)($owner->fresh());
    }
    ($this->auth)('profile/email/confirm', $proof)->assertUnprocessable();
    expect($owner->fresh()->email)->toBe($owner->email);
})->with(['different account', 'expired', 'revoked sessions']);

it('returns an identity conflict if another account claims the email before confirmation', function () {
    $this->freezeTime();
    $owner = ($this->staff)(StaffAccess::SUPER);
    ($this->login)($owner);
    $this->travel(31)->seconds();
    $email = 'claimed@example.test';
    ($this->auth)('profile/email', ['email' => $email, 'current_password' => UserFactory::PASSWORD,
        'code' => ($this->otp)($owner->two_factor_secret)])->assertOk();
    app(Relay::class)->publish();
    User::factory()->create(['email' => $email]);
    ($this->auth)('profile/email/confirm', ['token' => Mail::sent(StaffEmailChange::class)->sole()->token])
        ->assertConflict()->assertJsonPath('code', 'IDENTITY_CONFLICT');
    expect($owner->fresh()->email)->toBe($owner->email);
});

it('delivers a replacement for an expired login email request', function () {
    $this->freezeTime();
    $owner = ($this->staff)(StaffAccess::SUPER);
    ($this->login)($owner);
    foreach (['old@example.test', 'replacement@example.test'] as $email) {
        $this->travel(16)->minutes();
        ($this->auth)('profile/email', ['email' => $email, 'current_password' => UserFactory::PASSWORD,
            'code' => ($this->otp)($owner->two_factor_secret)])->assertOk();
    }
    app(Relay::class)->publish();
    expect(Mail::sent(StaffEmailChange::class)->sole()->hasTo('replacement@example.test'))->toBeTrue();
});

it('protects production operator access and leaves database console unavailable', function () {
    foreach (StaffAccess::OPERATOR_TOOLS as $index => $ability) {
        Route::get('/operator-production-'.$index, fn () => response()->noContent())->middleware(['web', LocalOperatorAccess::class.':'.$ability]);
    }
    config(['operator-tools.horizon' => true, 'operator-tools.logs' => true]);
    $read = function (string $path, string $origin = 'http://admin.localhost') {
        $previousEnv = app()->environment();
        app()->detectEnvironment(fn () => 'production');
        try {
            return ($this->send)('GET', $path, origin: $origin);
        } finally {
            app()->detectEnvironment(fn () => $previousEnv);
        }
    };

    $read('/operator-production-0')->assertUnauthorized();
    ($this->login)(($this->staff)('admin')->givePermissionTo(StaffAccess::OPERATOR_TOOLS));
    $read('/operator-production-0')->assertForbidden();
    ($this->login)(($this->staff)(StaffAccess::SUPER));
    $read('/operator-production-0')->assertNoContent()->assertHeaderContains('Cache-Control', 'no-store');
    $read('/operator-production-1')->assertNotFound();
    $read('/operator-production-2')->assertNoContent();
    $read('/operator-production-2', 'http://localhost')->assertNotFound();
    $read('/horizon/api/stats')->assertOk();
    $read('/horizon/api/jobs/failed')->assertForbidden();
    $read('/horizon/api/batches')->assertForbidden();
    $read('/horizon/api/monitoring')->assertForbidden();
    config(['operator-tools.horizon' => false, 'operator-tools.logs' => false]);
    $read('/operator-production-0')->assertNotFound();
    $read('/horizon/api/stats')->assertNotFound();
});
