<?php

use App\Models\User;
use App\Modules\Identity\Sessions\DeviceSessions;
use App\Modules\Promotions\CouponQuota;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(DatabaseTruncation::class);

it('creates an inactive unique coupon and edits limits without changing or invalidating allocated uses', function () {
    $this->seed(PermissionSeeder::class);
    config(['sanctum.stateful' => ['admin.localhost'], 'auth.admin_url' => 'http://admin.localhost']);
    $staff = User::factory()->staff()->create(['two_factor_confirmed_at' => now()])->refresh();
    $this->actingAs($staff)->withHeader('Origin', 'http://admin.localhost')->withSession([
        DeviceSessions::SURFACE_KEY => 'STAFF', 'staff.version' => $staff->staff_session_version,
        'staff.seen' => now()->timestamp, 'staff.started' => now()->timestamp,
    ]);
    $promo = DB::table('promotions')->insertGetId(['name' => 'December', 'kind' => 'FIXED', 'fixed_amount' => 50,
        'active' => true, 'starts_at' => now()->subDay(), 'ends_at' => now()->addDay()]);
    $url = '/api/v1/admin/coupons';
    $body = ['promotion_id' => $promo, 'code' => 'SALE', 'quota' => 4, 'per_user_limit' => 3];
    $post = fn ($data, $key) => $this->postJson($url, $data, ['Idempotency-Key' => $key]);
    $staff->givePermissionTo('promotions.coupon.view', 'promotions.coupon.manage');
    $post($body, 'create')->assertForbidden();
    $staff->givePermissionTo('promotions.coupon.create');
    $post($body + ['active' => true], 'active-create')->assertUnprocessable();
    $post(array_replace($body, ['promotion_id' => $promo + 1]), 'invalid-promo')->assertUnprocessable();
    $this->postJson($url, $body)->assertUnprocessable();
    $id = $post($body, 'create')->assertCreated()->assertJsonPath('data.active', false)->json('data.id');
    $post($body, 'create')->assertCreated()->assertJsonPath('data.id', $id);
    $post(array_replace($body, ['quota' => 8]), 'create')->assertUnprocessable()->assertJsonPath('code', 'IDEMPOTENCY_KEY_REUSED');
    $post(array_replace($body, ['code' => 'sale']), 'duplicate')->assertConflict()->assertJsonPath('code', 'DUPLICATE_RESOURCE');
    $patch = fn ($data, $key) => $this->patchJson("$url/$id", $data, ['Idempotency-Key' => $key]);
    $patch(['quota' => 2], 'update')->assertForbidden();
    $staff->givePermissionTo('promotions.coupon.update');
    $patch(['active' => true], 'toggle')->assertForbidden();
    $patch(['held_qty' => 0], 'counter')->assertUnprocessable();
    $patch(['promotion_id' => $promo], 'immutable')->assertUnprocessable();
    $staff->givePermissionTo('promotions.coupon.archive');
    $patch(['active' => true], 'toggle')->assertOk()->assertJsonPath('data.active', true);
    $buyer = User::factory()->create()->id;
    foreach ([1, 2] as $version) {
        $cart = DB::table('carts')->insertGetId(['user_id' => $buyer, 'version' => $version, 'status' => 'CONVERTED']);
        $checkout = DB::table('checkouts')->insertGetId(['user_id' => $buyer, 'public_id' => (string) Str::ulid(),
            'cart_id' => $cart, 'cart_version' => $version, 'quote_hash' => str_repeat('a', 64), 'intent_hash' => str_repeat('b', 64)]);
        DB::transaction(fn () => CouponQuota::hold($id, $checkout, 50, now()->toImmutable()->addHour()));
        if ($version === 1) {
            DB::transaction(fn () => CouponQuota::consume($id, $checkout));
        }
    }
    $patch(['quota' => 1], 'below-total')->assertConflict();
    $patch(['per_user_limit' => 1], 'below-customer')->assertConflict();
    $patch(['per_user_limit' => 2, 'quota' => 2], 'lower')->assertOk();
    $patch(['active' => false], 'archive')->assertOk()->assertJsonPath('data.held_qty', 1)->assertJsonPath('data.used_qty', 1);
    DB::transaction(fn () => CouponQuota::release($id, $checkout));
    $patch(['per_user_limit' => 1], 'after-release')->assertOk();
    $staff->revokePermissionTo('promotions.coupon.create');
    $post($body, 'create')->assertForbidden();
    expect(DB::table('outbox_events')->where('event_type', 'CouponChanged')->count())->toBe(5);
    $logs = DB::table('audit_logs')->where(['subject_type' => 'coupon', 'subject_id' => $id, 'actor_id' => $staff->id])->orderBy('id')->get();
    expect($logs)->toHaveCount(5)->and(json_decode($logs[2]->before)->quota)->toBe(4)
        ->and(json_decode($logs[2]->after)->quota)->toBe(2)->and($logs[0]->after)->not->toContain('SALE');
});
