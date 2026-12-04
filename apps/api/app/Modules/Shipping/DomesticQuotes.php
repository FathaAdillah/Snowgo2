<?php

namespace App\Modules\Shipping;

use App\Support\Http\ApiProblem;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class DomesticQuotes
{
    /** @param array<string,mixed> $address
     * @return list<array<string,mixed>> */
    public function resolve(object $cart, array $address, int $weight, ?string $selection, CarbonImmutable $expires, bool $lookup = false, int $itemValue = 0): array
    {
        $saved = null;
        if ($selection !== null) {
            $saved = DB::table('shipping_quotes')->where(['public_id' => $selection, 'user_id' => $cart->user_id])
                ->lockForUpdate()->first() ?? abort(404);
            if ($saved->cart_id !== $cart->id || $saved->used_at !== null) {
                throw $this->changed();
            }
            if (now()->gte($saved->expires_at)) {
                throw new ApiProblem(409, 'QUOTE_EXPIRED', 'The shipping quote expired.');
            }
        }
        $warehouse = DB::table('warehouses')->where(['is_default' => true, 'active' => true])->sharedLock()->first();
        if (($saved && ! $saved->provider_freight_id) || ! $warehouse) {
            throw $this->changed();
        }
        $external = KomerceFreight::offers(
            $warehouse->district_id,
            $address['district_id'],
            $weight,
            $lookup && ! $saved,
            $saved?->provider_freight_id,
            $itemValue,
            $address['region_snapshot']['komerce_destination_id'] ?? null,
        );
        if ($external->isEmpty()) {
            throw $saved ? $this->changed() : new ApiProblem(409, 'NO_SHIPPING_RATE', 'Ongkir belum tersedia untuk rute ini.');
        }

        return $external->map(function ($rate) use ($cart, $address, $warehouse, $weight, $saved) {
            $context = hash('sha256', json_encode([$warehouse->id, $cart->id, $cart->version, $address, $weight, $rate], JSON_THROW_ON_ERROR));
            if ($saved && ! hash_equals($saved->context_hash, $context)) {
                throw $this->changed();
            }
            $id = $saved->public_id ?? (string) Str::ulid();
            if (! $saved) {
                DB::table('shipping_quotes')->insert([
                    'public_id' => $id, 'user_id' => $cart->user_id, 'cart_id' => $cart->id,
                    'service_id' => $rate->service_id, 'provider_freight_id' => $rate->id,
                    'context_hash' => $context, 'amount' => $rate->amount,
                    'estimated_days_from' => $rate->eta_min_days, 'estimated_days_to' => $rate->eta_max_days,
                    'expires_at' => $rate->expires_at,
                ]);
            }

            return [
                'id' => $id, 'source' => 'KOMERCE', 'service_code' => $rate->service_code,
                'carrier_label' => $rate->carrier_label, 'amount' => $rate->amount,
                'estimated_days_from' => $rate->eta_min_days, 'estimated_days_to' => $rate->eta_max_days,
                'expires_at' => CarbonImmutable::parse($rate->expires_at)->toIso8601String(),
            ];
        })->all();
    }

    /** @param array{id:string,carrier_label:string,service_code:string} $option */
    public function consume(int $cartId, array $option): void
    {
        if (! DB::table('shipping_quotes')->where(['cart_id' => $cartId, 'public_id' => $option['id']])->whereNull('used_at')
            ->whereRaw('expires_at > clock_timestamp()')->update(['used_at' => DB::raw('clock_timestamp()'),
                'carrier_label_snapshot' => $option['carrier_label'], 'service_code_snapshot' => $option['service_code']])) {
            throw new ApiProblem(409, 'QUOTE_EXPIRED', 'The shipping quote expired.');
        }
    }

    private function changed(): ApiProblem
    {
        return new ApiProblem(409, 'QUOTE_CHANGED', 'Select a current shipping quote.');
    }
}
