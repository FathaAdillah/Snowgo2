<?php

namespace App\Modules\Administration;

use Illuminate\Support\Facades\DB;

final class ProviderModes
{
    public function payment(): PaymentMode
    {
        $value = DB::table('provider_modes')->where('key', 'payment')->value('value');

        return PaymentMode::from((string) ($value ?? PaymentMode::Manual->value));
    }

    public function shipping(): ShippingMode
    {
        return ShippingMode::RajaOngkir;
    }

    /** @return list<string> */
    public function readiness(string $area, string $value): array
    {
        if ($area === 'payment' && $value === PaymentMode::RajaOngkir->value) {
            $reasons = [];
            if (blank(config('services.komerce.payment_key'))) {
                $reasons[] = 'KOMERCE_PAYMENT_KEY belum diisi';
            }
            if (blank(config('services.komerce.callback_key'))) {
                $reasons[] = 'KOMERCE_CALLBACK_KEY belum diisi';
            }

            return $reasons;
        }

        if ($area === 'shipping' && $value === ShippingMode::RajaOngkir->value) {
            $reasons = blank(config('services.komerce.delivery_key'))
                ? ['KOMERCE_DELIVERY_KEY belum diisi']
                : [];
            if (blank(config('services.rajaongkir.cost_key'))) {
                $reasons[] = 'RAJAONGKIR_COST_KEY belum diisi';
            }
            if (blank(config('services.komerce.shipper_phone'))) {
                $reasons[] = 'KOMERCE_SHIPPER_PHONE belum diisi';
            }
            $district = DB::table('warehouses')->where(['is_default' => true, 'active' => true])->value('district_id');
            if (! $district || ! DB::table('komerce_destinations')->where('region_id', $district)->exists()) {
                $reasons[] = 'Wilayah gudang belum dipetakan ke Komerce';
            }

            return $reasons;
        }

        return [];
    }
}
