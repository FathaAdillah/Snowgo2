<?php

namespace App\Modules\Shipping;

use App\Support\Http\ApiProblem;
use App\Support\Providers\KomerceClient;
use App\Support\Providers\KomerceFailure;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

final class KomerceFreight
{
    public static function withLookup(Closure $operation): mixed
    {
        try {
            return $operation(true);
        } catch (KomerceFreightLookup $lookup) {
            if (DB::transactionLevel() !== 0) {
                throw new LogicException('Cannot request Komerce freight inside a transaction.');
            }
            self::refresh($lookup);

            return $operation(false);
        }
    }

    /** @return Collection<int,\stdClass> */
    public static function offers(?int $origin, ?int $destination, int $grams, bool $lookup, ?int $selected = null, int $itemValue = 0, ?string $receiver = null): Collection
    {
        if (! filled(config('services.komerce.delivery_key')) || ! $origin || ! $destination || $grams <= 0) {
            return collect();
        }
        $ids = DB::table('komerce_destinations')->whereIn('region_id', [$origin, $destination])->pluck('destination_id', 'region_id');
        $receiver ??= $ids[$destination] ?? null;
        if (! isset($ids[$origin]) || ! $receiver) {
            return collect();
        }
        $rows = DB::table('provider_freights as f')->join('courier_services as s', 's.id', '=', 'f.service_id')
            ->join('couriers as c', 'c.id', '=', 's.courier_id')
            ->where([
                'f.provider' => 'KOMERCE',
                'f.origin_code' => (string) $ids[$origin],
                'f.destination_code' => $receiver,
                'f.weight_g' => $grams,
                's.active' => true,
                'c.active' => true,
            ])->whereRaw("coalesce(f.provider_details->>'simulation', 'false') <> 'true'")
            ->where('f.expires_at', '>', now())
            ->when($selected !== null, fn ($query) => $query->where('f.id', $selected))
            ->orderBy('f.amount')->orderBy('f.id')->sharedLock()->get([
                'f.*', 's.id as service_id', 's.code as service_code', 'c.name as carrier_label', 'c.id as carrier_id',
            ]);
        if ($rows->isEmpty() && $lookup && $selected === null) {
            throw new KomerceFreightLookup((int) $origin, (int) $destination, $grams, max(0, $itemValue), $receiver);
        }

        return $rows;
    }

    private static function refresh(KomerceFreightLookup $lookup): void
    {
        $key = "komerce:freight:$lookup->origin:$lookup->destination:$lookup->receiver:$lookup->grams:$lookup->itemValue";
        if (Cache::has("$key:recent")) {
            return;
        }
        try {
            Cache::lock("$key:fetch", 20)->block(8, fn () => self::fetch($lookup, $key));
        } catch (LockTimeoutException) {
        }
    }

    private static function fetch(KomerceFreightLookup $lookup, string $key): void
    {
        if (Cache::has("$key:recent")) {
            return;
        }
        $mapping = DB::table('komerce_destinations')->whereIn('region_id', [$lookup->origin, $lookup->destination])->pluck('destination_id', 'region_id');
        if (! isset($mapping[$lookup->origin])) {
            Cache::put("$key:recent", true, 30);

            return;
        }
        try {
            $response = app(KomerceClient::class)->request('delivery', 'GET', '/tariff/api/v1/calculate', [
                'shipper_destination_id' => $mapping[$lookup->origin],
                'receiver_destination_id' => $lookup->receiver,
                'weight' => $lookup->grams / 1000,
                'item_value' => $lookup->itemValue,
                'cod' => 'no',
            ]);
        } catch (KomerceFailure $failure) {
            Cache::put("$key:recent", true, 30);
            if ($failure->upstreamStatus === 429) {
                throw new ApiProblem(
                    409,
                    'NO_SHIPPING_RATE',
                    'Tarif Komerce sementara tidak tersedia.',
                    $failure->retryAfter === null ? [] : ['retry_after' => $failure->retryAfter],
                    $failure->retryAfter === null ? [] : ['Retry-After' => (string) $failure->retryAfter],
                );
            }

            return;
        }
        $data = $response['data'] ?? null;
        if (! is_array($data) || ($response['meta']['status'] ?? null) !== 'success') {
            Cache::put("$key:recent", true, 30);

            return;
        }
        DB::transaction(function () use ($data, $lookup, $mapping) {
            $until = now()->addMinutes(15);
            $seen = [];
            foreach ($data as $group) {
                if (! is_array($group)) {
                    continue;
                }
                foreach ($group as $rate) {
                    if (! is_array($rate) || ! ($fields = self::fields($rate))) {
                        continue;
                    }
                    $courierCode = mb_strtoupper(trim($rate['shipping_name']));
                    $serviceName = trim($rate['shipping_type'] ?? $rate['service_name'] ?? '');
                    $serviceCode = mb_strtoupper(substr((string) Str::slug($serviceName, '_'), 0, 32));
                    if ($serviceCode === '') {
                        continue;
                    }
                    if (isset($seen[$courierCode.':'.$serviceCode])) {
                        continue;
                    }
                    $seen[$courierCode.':'.$serviceCode] = true;
                    DB::table('couriers')->insertOrIgnore(['code' => $courierCode, 'name' => $courierCode]);
                    $courier = DB::table('couriers')->where('code', $courierCode)->value('id');
                    if (! $courier) {
                        continue;
                    }
                    DB::table('courier_services')->insertOrIgnore([
                        'courier_id' => $courier, 'code' => $serviceCode, 'name' => $serviceName,
                    ]);
                    $service = DB::table('courier_services')->where(['courier_id' => $courier, 'code' => $serviceCode])->value('id');
                    if (! $service || ! DB::table('courier_services')->where(['id' => $service, 'active' => true])->exists()) {
                        continue;
                    }
                    $details = $rate;
                    $details['shipping_type'] = $rate['shipping_type'] ?? $rate['service_name'];
                    DB::table('provider_freights')->insert($fields + [
                        'provider' => 'KOMERCE',
                        'origin_code' => (string) $mapping[$lookup->origin],
                        'destination_code' => (string) $lookup->receiver,
                        'weight_g' => $lookup->grams,
                        'service_id' => $service,
                        'quote_id' => 'KOMERCE-'.(string) Str::ulid(),
                        'expires_at' => $until,
                        'provider_details' => json_encode($details, JSON_THROW_ON_ERROR),
                    ]);
                }
            }
        });
        Cache::put("$key:recent", true, 30);
    }

    /** @param array<string,mixed> $rate
     * @return array{price:int,handling_fee:int,amount:int,eta_min_days:int,eta_max_days:int}|null */
    private static function fields(array $rate): ?array
    {
        $shippingName = $rate['shipping_name'] ?? null;
        $serviceName = $rate['shipping_type'] ?? $rate['service_name'] ?? null;
        $price = $rate['shipping_cost'] ?? null;
        $fee = $rate['service_fee'] ?? 0;
        if (! is_string($shippingName) || ! preg_match('/^[\pL0-9 .&_-]{1,32}$/uD', trim($shippingName))
            || ! is_string($serviceName) || ! trim($serviceName) || mb_strlen($serviceName) > 120
            || ! is_int($price) || $price < 0 || $price > 1_000_000_000_000
            || ! is_int($fee) || $fee < 0 || $fee > 1_000_000_000_000) {
            return null;
        }
        $amount = $price + $fee;
        if ($amount <= 0 || $amount > 1_000_000_000_000) {
            return null;
        }
        $eta = is_string($rate['etd'] ?? null) ? trim($rate['etd']) : '';
        if (preg_match('/^(\d{1,3})(?:\s*-\s*(\d{1,3}))?(?:\s*(?:hari|days?))?$/Di', $eta, $matches)) {
            $minimum = (int) $matches[1];
            $maximum = (int) ($matches[2] ?? $minimum);
        } else {
            $minimum = $maximum = 0;
        }

        return $maximum < $minimum ? null : [
            'price' => $price,
            'handling_fee' => $fee,
            'amount' => $amount,
            'eta_min_days' => $minimum,
            'eta_max_days' => $maximum,
        ];
    }
}
