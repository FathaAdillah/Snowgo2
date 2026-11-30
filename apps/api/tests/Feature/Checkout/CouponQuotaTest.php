<?php

use App\Models\User;
use App\Modules\Promotions\CouponQuota;
use App\Support\Http\ApiProblem;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\Concurrency;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(DatabaseTruncation::class);

function quotaCheckout(int $user, int $version): int
{
    $cart = DB::table('carts')->insertGetId(['user_id' => $user, 'version' => $version, 'status' => 'CONVERTED']);

    return DB::table('checkouts')->insertGetId(['user_id' => $user, 'public_id' => (string) Str::ulid(), 'cart_id' => $cart,
        'cart_version' => $version, 'quote_hash' => str_repeat('0', 64), 'intent_hash' => str_repeat('1', 64)]);
}

function quotaCoupon(int $quota, int $perUser): int
{
    $promotion = DB::table('promotions')->insertGetId(['name' => 'Trial', 'kind' => 'FIXED', 'fixed_amount' => 50,
        'starts_at' => now()->subDay(), 'ends_at' => now()->addDay(), 'active' => true]);

    return DB::table('coupons')->insertGetId(['promotion_id' => $promotion, 'code' => 'TRY', 'quota' => $quota, 'per_user_limit' => $perUser]);
}

function competingCouponWorker(int $coupon, int $checkout, string $until): Closure
{
    return static function () use ($coupon, $checkout, $until) {
        if (DB::connection()->getDatabaseName() !== 'snowego_test') {
            throw new LogicException('Expected test database.');
        }
        try {
            DB::transaction(fn () => CouponQuota::hold($coupon, $checkout, 50, new DateTimeImmutable($until)));

            return 'HELD';
        } catch (ApiProblem $e) {
            return $e->errorCode;
        }
    };
}

it('serializes the final global or per-customer coupon slot in separate PostgreSQL sessions', function (bool $sameBuyer) {
    $buyer = User::factory()->create()->id;
    $coupon = quotaCoupon($sameBuyer ? 2 : 1, 1);
    $until = now()->addHour()->toISOString();
    $a = quotaCheckout($buyer, 1);
    $b = quotaCheckout($sameBuyer ? $buyer : User::factory()->create()->id, 2);
    $result = Concurrency::driver('process')->run([competingCouponWorker($coupon, $a, $until), competingCouponWorker($coupon, $b, $until)]);
    sort($result);
    expect($result)->toBe(['HELD', 'QUOTA_FULL']);
    $this->assertDatabaseHas('coupons', ['id' => $coupon, 'held_qty' => 1, 'used_qty' => 0]);
    $this->assertDatabaseCount('coupon_usages', 1);
})->with([true, false]);

it('rolls back with checkout and replays holds, release and settlement without quota drift', function () {
    $coupon = quotaCoupon(1, 1);
    $buyer = User::factory()->create()->id;
    $a = quotaCheckout($buyer, 1);
    $b = quotaCheckout($buyer, 2);
    $expires = now()->toImmutable()->addHour();
    $hold = fn (int $id) => CouponQuota::hold($coupon, $id, 50, $expires);
    expect(fn () => $hold($a))->toThrow(LogicException::class);
    expect(fn () => DB::transaction(function () use ($hold, $a) {
        $hold($a);
        throw new RuntimeException('Checkout aborted');
    }))->toThrow(RuntimeException::class, 'Checkout aborted');
    $this->assertDatabaseCount('coupon_usages', 0);
    $this->assertDatabaseHas('coupons', ['id' => $coupon, 'held_qty' => 0]);
    DB::transaction(function () use ($coupon, $a, $b, $hold) {
        $hold($a);
        $hold($a);
        CouponQuota::release($coupon, $a);
        CouponQuota::release($coupon, $a);
        $hold($b);
        CouponQuota::consume($coupon, $b);
        CouponQuota::consume($coupon, $b);
    });
    $this->assertDatabaseHas('coupons', ['id' => $coupon, 'held_qty' => 0, 'used_qty' => 1]);
    $this->assertDatabaseHas('coupon_usages', ['checkout_id' => $a, 'status' => 'RELEASED']);
    $this->assertDatabaseHas('coupon_usages', ['checkout_id' => $b, 'status' => 'USED', 'user_id' => $buyer]);
    expect(fn () => DB::transaction(fn () => $hold($a)))->toThrow(ApiProblem::class)
        ->and(fn () => DB::transaction(fn () => CouponQuota::release($coupon, $b)))->toThrow(ApiProblem::class);
});

it('rejects expired, inactive and changed holds without consuming quota', function () {
    $coupon = quotaCoupon(1, 1);
    $id = quotaCheckout(User::factory()->create()->id, 1);
    $until = now()->toImmutable()->addHour();
    $hold = fn ($expiry, $amount = 50) => DB::transaction(fn () => CouponQuota::hold($coupon, $id, $amount, $expiry));
    expect(fn () => $hold(now()->toImmutable()->subMinute()))->toThrow(ApiProblem::class);
    DB::table('promotions')->update(['active' => false]);
    expect(fn () => $hold($until))->toThrow(ApiProblem::class);
    DB::table('promotions')->update(['active' => true]);
    $hold($until);
    expect(fn () => $hold($until, 51))->toThrow(ApiProblem::class);
    $this->assertDatabaseHas('coupons', ['id' => $coupon, 'held_qty' => 1, 'used_qty' => 0]);
});
