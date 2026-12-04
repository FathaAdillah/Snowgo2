<?php

namespace App\Modules\Shipping;

use App\Modules\Customers\Addresses\AddressSnapshot;
use App\Support\Http\ApiProblem;
use App\Support\Providers\KomerceClient;
use App\Support\Providers\KomerceFailure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class CheckoutDestination
{
    /** Match a saved address outside the checkout transaction using the provider directory. */
    public static function prepare(int $owner, string $id): void
    {
        $address = DB::transaction(fn () => app(AddressSnapshot::class)->capture($owner, $id));
        $parts = $address['region_snapshot'];
        $expected = ['zip_code' => $address['postal_code'], 'district_name' => $parts['district']['name'],
            'city_name' => preg_replace('/^(KOTA|KABUPATEN|KAB\.)\s+/i', '', $parts['city']['name']),
            'subdistrict_name' => $parts['subdistrict']['name'] ?? '', 'province_name' => $parts['province']['name']];
        if (in_array('', $expected, true) || blank(config('services.komerce.delivery_key'))) {
            return;
        }
        Cache::remember(self::key($address), 86400, function () use ($expected) {
            try {
                $response = app(KomerceClient::class)->request('delivery', 'GET', '/tariff/api/v1/destination/search', ['keyword' => $expected['zip_code']]);
            } catch (KomerceFailure) {
                throw new ApiProblem(503, 'PROVIDER_UNAVAILABLE', 'Lokasi pengiriman belum dapat diperiksa. Coba lagi.');
            }
            $matches = [];
            foreach ($response['data'] ?? [] as $row) {
                foreach ($expected as $field => $value) {
                    if (strcasecmp(trim((string) ($row[$field] ?? '')), trim($value)) !== 0) {
                        continue 2;
                    }
                }
                if (ctype_digit((string) ($row['id'] ?? ''))) {
                    $matches[] = (string) $row['id'];
                }
            }
            if (count($matches) !== 1) {
                throw new ApiProblem(409, 'NO_SHIPPING_RATE', 'Lokasi penerima belum dapat dicocokkan. Periksa kelurahan dan kode pos pada alamat.');
            }

            return $matches[0];
        });
    }

    public static function key(array $address): string
    {
        return 'checkout-destination:'.hash('sha256', json_encode([$address['region_snapshot'], $address['postal_code']], JSON_THROW_ON_ERROR));
    }
}
