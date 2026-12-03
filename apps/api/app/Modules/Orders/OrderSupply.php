<?php

namespace App\Modules\Orders;

use App\Modules\Foundation\Audit\Journal;
use App\Modules\Foundation\Audit\Subject;
use App\Support\Http\ApiProblem;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class OrderSupply
{
    /** Packing readiness is separate from dispatch: package-level payment and hold guards still apply. */
    public static function refreshPackingReadiness(int $orderId, ?int $actor): void
    {
        $order = DB::table('orders')->where('id', $orderId)->lockForUpdate()->firstOrFail();
        if ($order->status !== 'CONFIRMED' || $order->fulfillment_status !== 'AWAITING_STOCK' || $order->payment_status !== 'PAID'
            || DB::table('order_transition_holds')->where('order_id', $orderId)->exists()
            || DB::table('invoices')->where(['order_id' => $orderId, 'status' => 'ISSUED'])->exists()) {
            return;
        }
        $items = DB::table('order_items')->where('order_id', $orderId)->whereColumn('qty', '>', 'cancelled_qty');
        if (! (clone $items)->exists() || (clone $items)->whereRaw('received_qty < qty-cancelled_qty')->exists()) {
            return;
        }
        DB::table('orders')->where('id', $orderId)->update(['fulfillment_status' => 'READY_TO_PACK']);
        app(Journal::class)->transition(Subject::Order, $orderId, 'fulfillment_status', 'AWAITING_STOCK', 'READY_TO_PACK', 'supply-ready', $actor);
        app(Journal::class)->audit('OrderReadyToPack', Subject::Order, $orderId, $actor,
            ['fulfillment_status' => 'AWAITING_STOCK'], ['fulfillment_status' => 'READY_TO_PACK']);
    }

    /** @param array{campaign_id:int}|array{request_order_id:int} $source
     * @param list<string> $refs
     * @return Collection<string,\stdClass> */
    public static function lockLines(array $source, array $refs): Collection
    {
        $requested = DB::table('order_items')->whereIn('public_id', $refs);
        $orders = DB::table('orders')->where($source)->whereIn('id', (clone $requested)->select('order_id'))
            ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $items = $requested->whereIn('order_id', $orders->keys())->orderBy('id')->lockForUpdate()->get()->keyBy('public_id');
        abort_unless($items->count() === count($refs), 404);
        foreach ($orders as $order) {
            $eligible = isset($source['campaign_id'])
                ? $order->selling_method === 'PREORDER' && in_array($order->status, ['PENDING_PAYMENT', 'CONFIRMED'], true)
                : $order->selling_method === 'REQUEST_ORDER' && $order->status === 'CONFIRMED'
                    && DB::table('invoices')->where(['order_id' => $order->id, 'status' => 'PAID'])->whereIn('purpose', ['FULL_PAYMENT', 'DEPOSIT'])->exists();
            if (! $eligible) {
                throw new ApiProblem(409, 'INVALID_STATE_TRANSITION', 'Only confirmed supply is eligible.');
            }
        }

        return $items;
    }

    /** Called with the order and item locked by lockLines, in the receipt transaction. */
    public static function receive(object $item, int $received, int $failed, string $receiptRef): void
    {
        DB::table('order_items')->where('id', $item->id)->update(['received_qty' => $item->received_qty + $received, 'cancelled_qty' => $item->cancelled_qty + $failed]);
        if ($failed) {
            DB::table('order_transition_holds')->insert(['order_id' => $item->order_id, 'kind' => 'DISPUTE', 'source_ref' => $receiptRef]);
        }
    }
}
