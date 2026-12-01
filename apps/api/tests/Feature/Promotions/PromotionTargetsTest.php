<?php

use App\Models\User;
use App\Modules\Identity\Sessions\DeviceSessions;
use App\Modules\Promotions\CartDiscounts;
use App\Modules\Promotions\Http\PromotionTargetController;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;

uses(DatabaseTruncation::class);

it('replaces draft targets with explicit intent, permission checks and a revision check', function () {
    $this->seed(PermissionSeeder::class);
    config(['sanctum.stateful' => ['admin.localhost'], 'auth.admin_url' => 'http://admin.localhost']);
    $staff = User::factory()->staff()->create(['two_factor_confirmed_at' => now()])->refresh();
    $customer = User::factory()->create();
    $id = DB::table('promotions')->insertGetId(['name' => 'Target', 'kind' => 'FIXED', 'fixed_amount' => 5000,
        'starts_at' => now()->subHour(), 'ends_at' => now()->addHour()]);
    $this->actingAs($staff)->withHeader('Origin', 'http://admin.localhost')->withSession([
        DeviceSessions::SURFACE_KEY => 'STAFF', 'staff.version' => $staff->staff_session_version,
        'staff.seen' => now()->timestamp, 'staff.started' => now()->timestamp,
    ]);
    $url = "/api/v1/admin/promotions/$id/targets";
    $staff->givePermissionTo(array_diff(PromotionTargetController::GRANTS, ['promotions.promotion.target']));
    $this->getJson($url)->assertForbidden();
    $staff->givePermissionTo('promotions.promotion.target');
    $rev = $this->getJson($url)->assertOk()->assertJsonPath('data.rule', null)->json('data.revision');
    $patch = fn ($rule, $key, $revision = null, $audience = 'SELECTED') => $this->patchJson($url, ['rule' => $rule, 'audience' => $audience,
        'revision' => $revision ?? $rev], ['Idempotency-Key' => $key]);
    foreach ([null, ['version' => 1], ['version' => 2, 'customer_ids' => [$customer->id]], ['version' => 1, 'customer_ids' => []],
        ['version' => 1, 'customer_ids' => [$staff->id]], ['version' => 1, 'category_ids' => [9876]], ['version' => 1, 'bad' => [1]]] as $n => $rule) {
        $patch($rule, "bad-$n")->assertUnprocessable();
    }
    $product = DB::table('products')->insertGetId(['name' => 'Test', 'slug' => 'test-target']);
    $category = DB::table('categories')->insertGetId(['name' => 'Test', 'slug' => 'test-target']);
    $rule = ['version' => 1, 'product_ids' => [$product], 'category_ids' => [$category], 'customer_ids' => [$customer->id]];
    $next = $patch($rule, 'select')->assertOk()->assertJsonPath('data.rule.customer_ids', [$customer->id])->json('data.revision');
    $patch($rule, 'select')->assertOk()->assertJsonPath('data.revision', $next);
    $patch(null, 'stale', $rev, 'ALL')->assertConflict();
    DB::table('promotions')->where('id', $id)->update(['active' => true]);
    $patch(null, 'active', $next, 'ALL')->assertConflict();
    DB::table('promotions')->where('id', $id)->update(['active' => false]);
    $patch(null, 'clear', $next, 'ALL')->assertOk()->assertJsonPath('data.rule', null);
    expect(DB::table('audit_logs')->where('action', 'PromotionTargetsChanged')->count())->toBe(2)
        ->and(DB::table('outbox_events')->where('event_type', 'PromotionChanged')->count())->toBe(2);
    $audit = DB::table('audit_logs')->where('action', 'PromotionTargetsChanged')->orderBy('id')->first();
    expect(json_decode($audit->after, true))->toBe(['scope_revision' => $next]);
    $staff->revokePermissionTo('customers.customer.view');
    $this->getJson($url)->assertForbidden();
    $patch($rule, 'select')->assertForbidden();
});

it('prices only matching merchandise and attributes a coupon only to a winning nonautomatic offer', function () {
    $promo = fn ($name, $changes) => DB::table('promotions')->insertGetId($changes + [
        'name' => $name, 'kind' => 'FIXED', 'fixed_amount' => 100, 'automatic' => true, 'active' => true,
        'starts_at' => '2026-12-01T00:00:00Z', 'ends_at' => '2026-12-02T00:00:00Z',
    ]);
    $scope = ['version' => 1, 'product_ids' => [1], 'category_ids' => [8], 'customer_ids' => [5]];
    $auto = $promo('Automatic', ['min_spend_amount' => 3000, 'rule' => json_encode($scope)]);
    $coded = $promo('Requires code', ['automatic' => false, 'priority' => 1, 'fixed_amount' => 399, 'rule' => json_encode($scope)]);
    $coupon = DB::table('coupons')->insertGetId(['code' => 'SAVE', 'promotion_id' => $coded, 'quota' => 3, 'per_user_limit' => 1]);
    $lines = [
        10 => ['product_id' => 1, 'category_ids' => [8], 'subtotal_amount' => 1000],
        11 => ['product_id' => 15, 'category_ids' => [8], 'subtotal_amount' => 2000],
        12 => ['product_id' => 16, 'category_ids' => [9], 'subtotal_amount' => 90000],
    ];
    $at = new DateTimeImmutable('2026-12-01T12:00:00Z');
    $service = new CartDiscounts;
    $base = $service->quote(5, $lines, $at);
    expect(array_column($base, 'promotion_id'))->toBe([$auto, $auto, null])
        ->and($service->quote(4, $lines, $at, 'SAVE')[10]['promotion_id'])->toBeNull()
        ->and($service->quote(5, [10 => $lines[10], 12 => $lines[12]], $at)[10]['promotion_id'])->toBeNull()
        ->and($service->quote(5, $lines, $at, 'nope'))->toBe($base)
        ->and($service->quote(5, $lines, $at, 'save')[11])->toBe(['promotion_id' => $coded, 'discount_amount' => 399, 'coupon_id' => $coupon]);
    DB::table('coupons')->where('id', $coupon)->update(['active' => false]);
    expect($service->quote(5, $lines, $at, 'save'))->toBe($base)
        ->and($service->quote(5, $lines, new DateTimeImmutable('2026-12-02T00:00:00Z'))[11]['promotion_id'])->toBeNull();
});
