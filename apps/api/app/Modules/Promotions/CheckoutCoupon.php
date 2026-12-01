<?php

namespace App\Modules\Promotions;

use App\Modules\Invoicing\OrderInvoices;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use LogicException;

final class CheckoutCoupon
{
    /** Only called for a server-priced group; clients never supply usage, expiry or discount amounts.
     * @param array<string,array<string,mixed>> $groups */
    public static function reserve(int $checkout, array $groups): void
    {
        $coupon = $until = null;
        $amount = 0;
        foreach ($groups as $group) {
            foreach ($group['lines'] as $line) {
                if (! isset($line['coupon_id'])) {
                    continue;
                }
                if (($coupon !== null && $coupon !== $line['coupon_id']) || $line['discount_amount'] < 1) {
                    throw new LogicException('Expected one winning coupon per checkout and positive line discounts.');
                }
                $coupon = $line['coupon_id'];
                $amount += $line['discount_amount'];
                $due = new DateTimeImmutable($group['payment_due_at']);
                $until = $until === null || $due > $until ? $due : $until;
            }
        }
        if ($coupon !== null && $until !== null) {
            CouponQuota::hold($coupon, $checkout, $amount, $until);
        }
    }

    /** Re-read committed state; elapsed time alone never releases quota. */
    public static function reconcile(): int
    {
        $changed = 0;
        $candidates = DB::table('coupon_usages as u')->where('u.status', 'HELD')
            ->whereExists(fn ($q) => $q->from('orders as o')->join('order_items as l', 'l.order_id', '=', 'o.id')
                ->whereColumn('l.coupon_id', 'u.coupon_id')->whereColumn('o.checkout_id', 'u.checkout_id')->where('o.status', '!=', 'PENDING_PAYMENT'));
        foreach ($candidates->lazyById(100, 'u.id', 'id') as $usage) {
            $changed += (int) DB::transaction(fn () => self::settle($usage));
        }

        return $changed;
    }

    private static function settle(object $usage): bool
    {
        $lines = DB::table('order_items')->where('coupon_id', $usage->coupon_id);
        $orders = DB::table('orders')->where(['checkout_id' => $usage->checkout_id, 'user_id' => $usage->user_id])
            ->whereIn('id', (clone $lines)->select('order_id'))->orderBy('id')->lockForUpdate()->get(['id', 'status']);
        if ($orders->isEmpty() || (int) $lines->whereIn('order_id', $orders->pluck('id'))->sum('discount_amount') !== $usage->discount_amount ||
            DB::table('coupon_usages')->where('id', $usage->id)->value('status') !== 'HELD') {
            return false;
        }
        if ($orders->every(fn ($o) => app(OrderInvoices::class)->checkoutInitialPaid($o->id))) {
            CouponQuota::consume($usage->coupon_id, $usage->checkout_id);

            return true;
        }
        if (! $orders->every(fn ($o) => in_array($o->status, ['CANCELLED', 'EXPIRED'], true))) {
            return false;
        }
        $invoices = DB::table('invoices')->whereIn('order_id', $orders->pluck('id'));
        if ((clone $invoices)->where('source_ref', 'checkout:initial')->count() !== $orders->count()
            || (clone $invoices)->where('status', '!=', 'VOID')->exists()
            || DB::table('payment_allocations')->whereIn('invoice_id', $invoices->select('id'))->whereNotNull('applied_at')->exists()) {
            return false;
        }
        CouponQuota::release($usage->coupon_id, $usage->checkout_id);

        return true;
    }
}
