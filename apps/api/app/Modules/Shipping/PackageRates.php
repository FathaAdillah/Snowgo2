<?php

namespace App\Modules\Shipping;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class PackageRates
{
    /** @return Collection<int,\stdClass> */
    public static function available(object $order, object $warehouse, int $grams, bool $lookup): Collection
    {
        $dest = DB::table('order_addresses')->where('order_id', $order->id)->value('district_id');

        return KomerceFreight::offers($warehouse->district_id, $dest, $grams, $lookup, itemValue: (int) ($order->subtotal_amount ?? 0))
            ->each(function ($rate) use ($order, $warehouse, $dest, $grams) {
                $rate->source = 'KOMERCE';
                $rate->rate_key = hash('sha256', json_encode([$order->id, $warehouse->id, $warehouse->district_id, $dest, $grams, $rate], JSON_THROW_ON_ERROR));
            });
    }
}
