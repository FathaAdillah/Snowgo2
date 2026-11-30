<?php

use App\Models\User;
use App\Modules\Identity\Sessions\DeviceSessions;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;

uses(DatabaseTruncation::class);

it('keeps both directory and detail routes scoped to the corresponding view grant', function () {
    $this->seed(PermissionSeeder::class);
    $promo = fn ($name) => DB::table('promotions')->insertGetId(['name' => $name, 'kind' => 'FIXED', 'fixed_amount' => 15000,
        'starts_at' => '2026-11-30 00:00:00.123456+07', 'ends_at' => '2026-12-01 00:00:00+07', 'active' => true]);
    $id = $promo('Hemat 10%');
    $promo('Hemat biasa');
    $coupon = fn ($code, $active) => DB::table('coupons')->insertGetId(['code' => $code, 'active' => $active, 'promotion_id' => $id, 'quota' => 8, 'per_user_limit' => 2]);
    $first = $coupon('HEMAT-01', true);
    $second = $coupon('HEMAT-02', false);
    config(['sanctum.stateful' => ['admin.localhost'], 'auth.admin_url' => 'http://admin.localhost']);
    $user = User::factory()->staff()->create(['two_factor_confirmed_at' => now()]);
    $this->actingAs($user)->withHeader('Origin', 'http://admin.localhost')->withSession([
        DeviceSessions::SURFACE_KEY => 'STAFF', 'staff.version' => $user->staff_session_version,
        'staff.seen' => now()->timestamp, 'staff.started' => now()->timestamp,
    ]);
    $url = '/api/v1/admin';
    $user->givePermissionTo('promotions.promotion.view');
    $this->getJson("$url/promotions?q=%25")->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $id)
        ->assertJsonPath('data.0.starts_at', '2026-11-29T17:00:00.123456Z');
    $this->getJson("$url/promotions/$id")->assertOk()->assertJsonPath('data.fixed_amount', 15000)->assertJsonMissingPath('data.rule')
        ->assertJsonPath('data.ends_at', '2026-11-30T17:00:00.000000Z');
    $this->getJson("$url/promotions/999999")->assertNotFound()->assertJsonPath('code', 'NOT_FOUND');
    $this->getJson("$url/coupons")->assertForbidden();
    $this->getJson("$url/coupons/$first")->assertForbidden();
    $user->syncPermissions(['promotions.coupon.view']);
    $this->getJson("$url/promotions")->assertForbidden();
    $this->getJson("$url/promotions/$id")->assertForbidden();
    $this->getJson("$url/coupons?q=hemat&active=false")->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $second);
    $this->getJson("$url/coupons?per_page=1&page=2")->assertOk()->assertJsonPath('data.0.id', $first)->assertJsonPath('meta.last_page', 2);
    $this->getJson("$url/coupons/$first")->assertOk()->assertJsonPath('data.per_user_limit', 2)->assertJsonPath('data.held_qty', 0)
        ->assertJsonPath('data.used_qty', 0)->assertHeader('Cache-Control', 'no-store, private');
    $this->getJson("$url/coupons/999999")->assertNotFound()->assertJsonPath('code', 'NOT_FOUND');
    $this->getJson("$url/coupons?active=all")->assertUnprocessable();
    $this->getJson("$url/coupons?user_id=1")->assertUnprocessable();
    $this->getJson("$url/coupons?per_page=101")->assertUnprocessable();
});

it('gives initial directory grants only to the documented roles and preserves existing grants', function () {
    $this->seed(PermissionSeeder::class);
    foreach (['admin', 'content_manager', 'product_manager', 'warehouse', 'finance'] as $role) {
        $r = Role::findByName($role);
        foreach (['promotions.promotion.view', 'promotions.coupon.view'] as $p) {
            expect($r->hasPermissionTo($p))->toBe(in_array($role, ['admin', 'content_manager'], true));
        }
    }
    $role = Role::findByName('content_manager');
    $role->revokePermissionTo('promotions.coupon.view');
    $this->seed(PermissionSeeder::class);
    expect($role->fresh()->hasPermissionTo('promotions.coupon.view'))->toBeFalse();
});
