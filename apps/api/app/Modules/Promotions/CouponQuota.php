<?php

namespace App\Modules\Promotions;

use App\Modules\Foundation\Audit\Journal;
use App\Modules\Foundation\Audit\Subject;
use App\Modules\Foundation\Outbox\Outbox;
use App\Support\Http\ApiProblem;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use LogicException;

final class CouponQuota
{
    /** Call after checkout pricing confirms eligibility, inside the owning checkout transaction. */
    public static function hold(int $couponId, int $checkoutId, int $discount, DateTimeImmutable $expires): void
    {
        self::requireTransaction();
        $user = DB::table('checkouts')->where('id', $checkoutId)->value('user_id');
        if ($user === null || $discount < 1) {
            throw new LogicException('A coupon hold requires a checkout and a positive discount.');
        }
        $coupon = DB::table('coupons')->where('id', $couponId)->lockForUpdate()->first();
        if (! $coupon) {
            throw new ApiProblem(409, 'OFFER_UNAVAILABLE', 'Coupon is unavailable.');
        }
        $usages = DB::table('coupon_usages')->where('coupon_id', $couponId);
        $prior = (clone $usages)->where('checkout_id', $checkoutId)->first();
        if ($prior) {
            if ($prior->status === 'RELEASED' || (int) $prior->discount_amount !== $discount || new DateTimeImmutable($prior->expires_at) != $expires) {
                throw new ApiProblem(409, 'VERSION_CONFLICT', 'Coupon hold changed.');
            }

            return;
        }
        $now = new DateTimeImmutable(DB::scalar('SELECT clock_timestamp()'));
        if (! $coupon->active || $expires <= $now || ! DB::table('promotions')->where('id', $coupon->promotion_id)->where('active', true)
            ->where('starts_at', '<=', $now->format('Y-m-d H:i:s.uP'))->where('ends_at', '>', $now->format('Y-m-d H:i:s.uP'))->exists()) {
            throw new ApiProblem(409, 'OFFER_UNAVAILABLE', 'Coupon is unavailable.');
        }
        if ($coupon->held_qty + $coupon->used_qty >= $coupon->quota ||
            (clone $usages)->where('user_id', $user)->whereIn('status', ['HELD', 'USED'])->count() >= $coupon->per_user_limit) {
            throw new ApiProblem(409, 'QUOTA_FULL', 'Coupon quota is exhausted.');
        }
        $id = DB::table('coupon_usages')->insertGetId(['coupon_id' => $couponId, 'checkout_id' => $checkoutId, 'user_id' => $user,
            'discount_amount' => $discount, 'expires_at' => $expires->format('Y-m-d H:i:s.uP'), 'status' => 'HELD']);
        DB::table('coupons')->where('id', $couponId)->increment('held_qty');
        self::record($id, null, 'HELD', $user);
    }

    /** Caller has locked and verified that initial invoices of the eligible groups are paid. */
    public static function consume(int $couponId, int $checkoutId): void
    {
        self::transition($couponId, $checkoutId, 'USED');
    }

    /** Caller has verified all eligible groups cancelled/expired without capture; a timeout alone is not sufficient. */
    public static function release(int $couponId, int $checkoutId): void
    {
        self::transition($couponId, $checkoutId, 'RELEASED');
    }

    private static function transition(int $couponId, int $checkoutId, string $target): void
    {
        self::requireTransaction();
        $coupon = DB::table('coupons')->where('id', $couponId);
        (clone $coupon)->lockForUpdate()->firstOrFail();
        $usage = DB::table('coupon_usages')->where('coupon_id', $couponId)->where('checkout_id', $checkoutId);
        $row = (clone $usage)->first(['id', 'status']);
        $state = $row?->status;
        if ($state === $target) {
            return;
        }
        if ($state !== 'HELD') {
            throw new ApiProblem(409, 'INVALID_STATE_TRANSITION', 'Coupon usage is not held.');
        }
        $usage->update(['status' => $target]);
        $coupon->decrement('held_qty', 1, $target === 'USED' ? ['used_qty' => DB::raw('used_qty + 1')] : []);
        self::record($row->id, 'HELD', $target, null);
    }

    private static function record(int $id, ?string $from, string $to, ?int $actor): void
    {
        app(Journal::class)->audit('CouponUsageChanged', Subject::CouponUsage, $id, $actor, $from ? ['status' => $from] : null, ['status' => $to]);
        app(Outbox::class)->record('CouponUsageChanged', 'coupon_usage', $id, ['status' => $to]);
    }

    private static function requireTransaction(): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Coupon changes belong to the checkout or settlement transaction.');
        }
    }
}
