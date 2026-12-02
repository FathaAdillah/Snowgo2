<?php

namespace App\Modules\Orders;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Customer-facing sourcing milestones for preorder/request-order items, derived
 * from procurement batch stages and receipts (never vendor names, resi or actors).
 */
final class OrderSourcing
{
    private const ORDERED = ['PURCHASED', 'SELLER_SHIPPED', 'AT_ORIGIN_WAREHOUSE', 'INTERNATIONAL_TRANSIT', 'AT_DESTINATION_WAREHOUSE', 'IMPORT_FEE_ASSESSMENT', 'RECEIVED'];

    private const ARRIVED = ['AT_DESTINATION_WAREHOUSE', 'IMPORT_FEE_ASSESSMENT', 'RECEIVED'];

    private const TITLES = ['ORDERED', 'ARRIVED_IN_INDONESIA', 'AT_WAREHOUSE'];

    /** @return list<array{order_item_id:string|null,name:string|null,milestones:list<array{key:string,reached_at:string|null}>}> */
    public static function for(object $order): array
    {
        if (! in_array($order->method ?? '', ['PREORDER', 'REQUEST_ORDER'], true)) {
            return [];
        }
        $items = json_decode($order->items ?? '[]', false);
        if (! is_array($items) || $items === []) {
            return [];
        }
        $internal = collect($items)->keyBy('id');
        // One grouped query across all items: earliest qualifying stage event per
        // milestone bucket plus the first positive receipt per batch item.
        $rows = DB::table('order_items as i')
            ->join('procurement_batch_items as bi', 'bi.order_item_id', '=', 'i.id')
            ->join('procurement_batches as b', 'b.id', '=', 'bi.batch_id')
            ->leftJoin('procurement_stage_events as e', 'e.batch_id', '=', 'b.id')
            ->leftJoin('procurement_receipt_lines as rl', function ($join) {
                $join->on('rl.batch_item_id', '=', 'bi.id')->where('rl.received_qty', '>', 0);
            })
            ->where('i.order_id', $order->id)->where('b.status', '<>', 'CANCELLED')
            ->select('i.public_id')
            ->selectRaw("min(e.occurred_at) FILTER (WHERE e.stage IN ('".implode("','", self::ORDERED)."')) AS ordered_at")
            ->selectRaw("min(e.occurred_at) FILTER (WHERE e.stage IN ('".implode("','", self::ARRIVED)."')) AS arrived_at")
            ->selectRaw("min(e.occurred_at) FILTER (WHERE e.stage = 'RECEIVED') AS stage_received_at")
            ->selectRaw('min(rl.occurred_at) AS receipt_at')
            ->groupBy('i.public_id')->get()->keyBy('public_id');
        $out = [];
        foreach ($internal as $publicId => $item) {
            $r = $rows->get($publicId);
            $warehouse = self::earliest($r?->receipt_at, $r?->stage_received_at);
            $arrived = self::earliest($r?->arrived_at, $warehouse);
            $ordered = self::earliest($r?->ordered_at, $arrived);
            $times = [$ordered, $arrived, $warehouse];
            $out[] = ['order_item_id' => $publicId, 'name' => $item->name ?? null,
                'milestones' => array_map(fn ($k, $t) => ['key' => $k, 'reached_at' => $t === null ? null : Carbon::parse($t)->toISOString()], self::TITLES, $times)];
        }

        return $out;
    }

    private static function earliest(?string ...$times): ?string
    {
        return collect($times)->filter()->min();
    }
}
