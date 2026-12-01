<?php

use App\Modules\Promotions\CheckoutCoupon;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Checkout\PreparesCheckout;

uses(DatabaseTruncation::class, PreparesCheckout::class);

it('reconciles held coupon quota using only winning groups and their initial invoice chains', function (
    string $first, string $second, bool $secondWins, string $expected
) {
    $this->prepareCheckout();
    $buyer = $this->buyer->id;
    $cart = DB::table('carts')->insertGetId(['user_id' => $buyer, 'version' => 1, 'status' => 'CONVERTED']);
    $checkout = DB::table('checkouts')->insertGetId(['user_id' => $buyer, 'public_id' => (string) Str::ulid(), 'cart_id' => $cart,
        'cart_version' => 1, 'quote_hash' => str_repeat('a', 64), 'intent_hash' => str_repeat('b', 64)]);
    $promo = DB::table('promotions')->insertGetId(['name' => 'Coupon', 'kind' => 'FIXED', 'fixed_amount' => 100,
        'starts_at' => now()->subDay(), 'ends_at' => now()->addDay(), 'active' => true]);
    $coupon = DB::table('coupons')->insertGetId(['code' => 'TEST', 'promotion_id' => $promo, 'quota' => 1, 'per_user_limit' => 1]);
    $groups = [];
    foreach ([$first, $second] as $k => $state) {
        $wins = ! $k || $secondWins;
        $due = now()->addHours($k + 1)->startOfSecond()->toIso8601String();
        $status = match ($state) {
            'VOID', 'OPEN_RECOVERY' => 'EXPIRED',
            'CANCELLED' => 'CANCELLED',
            'PAID', 'REPLACEMENT_PAID', 'OTHER_PAID' => 'CONFIRMED',
            default => 'PENDING_PAYMENT',
        };
        $order = DB::table('orders')->insertGetId(['number' => "TEST-$k", 'user_id' => $buyer, 'checkout_id' => $checkout, 'status' => $status,
            'selling_method' => $k ? 'PREORDER' : 'READY_TO_SHIP', 'campaign_id' => $k ? DB::table('preorder_campaigns')->value('id') : null,
            'payment_due_at' => $due, 'subtotal_amount' => 500, 'discount_amount' => $wins ? 100 : 0, 'total_amount' => $wins ? 400 : 500]);
        $line = ['coupon_id' => $wins ? $coupon : null, 'promotion_id' => $wins ? $promo : null, 'discount_amount' => $wins ? 100 : 0];
        DB::table('order_items')->insert($line + ['order_id' => $order, 'public_id' => (string) Str::ulid(), 'qty' => 1, 'unit_amount' => 500]);
        $invoice = ['order_id' => $order, 'purpose' => 'FULL_PAYMENT', 'status' => match ($state) {
            'VOID', 'CANCELLED', 'REPLACEMENT_PAID' => 'VOID', 'PAID' => 'PAID', default => 'ISSUED'
        }, 'subtotal_amount' => 500, 'discount_amount' => $wins ? 100 : 0, 'total_amount' => $wins ? 400 : 500,
            'shipping_amount' => 0, 'tax_amount' => 0, 'due_at' => $due];
        $initial = DB::table('invoices')->insertGetId(['number' => "INV-$k", 'source_ref' => 'checkout:initial'] + $invoice);
        if (in_array($state, ['REPLACEMENT_PAID', 'OTHER_PAID'], true)) {
            DB::table('invoices')->insert(['number' => "INV-FOLLOW-$k", 'status' => 'PAID', 'purpose' => $state === 'OTHER_PAID' ? 'ADDITIONAL_CHARGE' : 'FULL_PAYMENT',
                'replaces_invoice_id' => $state === 'OTHER_PAID' ? null : $initial, 'source_ref' => "follow:$initial"] + $invoice);
        }
        $groups[] = ['lines' => [$line], 'payment_due_at' => $due];
    }
    DB::transaction(fn () => CheckoutCoupon::reserve($checkout, $groups));
    DB::transaction(fn () => CheckoutCoupon::reserve($checkout, $groups));
    $usage = DB::table('coupon_usages')->where('checkout_id', $checkout)->first();
    expect($usage->discount_amount)->toBe($secondWins ? 200 : 100)
        ->and(new DateTimeImmutable($usage->expires_at))->toEqual(new DateTimeImmutable($groups[(int) $secondWins]['payment_due_at']));
    DB::table('coupon_usages')->where('id', $usage->id)->update(['expires_at' => now()->subMinute()]);
    expect(CheckoutCoupon::reconcile())->toBe((int) ($expected !== 'HELD'))->and(CheckoutCoupon::reconcile())->toBe(0);
    $this->assertDatabaseHas('coupon_usages', ['id' => $usage->id, 'status' => $expected]);
    $this->assertDatabaseHas('coupons', ['id' => $coupon, 'held_qty' => (int) ($expected === 'HELD'), 'used_qty' => (int) ($expected === 'USED')]);
    expect(DB::table('outbox_events')->where('event_type', 'CouponUsageChanged')->count())->toBe($expected === 'HELD' ? 1 : 2)
        ->and(DB::table('audit_logs')->where('action', 'CouponUsageChanged')->count())->toBe($expected === 'HELD' ? 1 : 2);
    expect(fn () => DB::table('order_items')->whereNotNull('coupon_id')->update(['coupon_id' => null]))->toThrow(QueryException::class);
})->with([
    ['PAID', 'REPLACEMENT_PAID', true, 'USED'], ['PAID', 'PENDING', false, 'USED'],
    ['CANCELLED', 'VOID', true, 'RELEASED'], ['VOID', 'PENDING', false, 'RELEASED'],
    ['PAID', 'PENDING', true, 'HELD'], ['PAID', 'CANCELLED', true, 'HELD'],
    ['PAID', 'OTHER_PAID', true, 'HELD'], ['VOID', 'OPEN_RECOVERY', true, 'HELD'], ['PENDING', 'PENDING', true, 'HELD'],
]);
