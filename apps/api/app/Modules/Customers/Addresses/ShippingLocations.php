<?php

namespace App\Modules\Customers\Addresses;

use App\Support\Http\ApiProblem;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

final class ShippingLocations
{
    private const LEVELS = ['province', 'city', 'district', 'sub-district'];

    /** @return list<array{id:string,name:string,zip:string}> */
    public static function options(string $level, string $parent, string $query): array
    {
        $key = config('services.rajaongkir.cost_key');
        if (blank($key)) {
            throw new ApiProblem(503, 'DIRECTORY_NOT_CONFIGURED', 'Direktori RajaOngkir belum diaktifkan toko.');
        }
        $international = $level === 'country';
        $search = $international || $level === 'domestic';
        $path = $search ? ($international ? 'international-destination' : 'domestic-destination') : $level.($level === 'province' ? '' : '/'.$parent);
        $rows = Cache::remember('shipping-locations:'.hash('sha256', "$path:$query"), 86400, function () use ($path, $key, $international, $search, $level, $query) {
            try {
                $response = Http::acceptJson()->withHeaders(['key' => $key])->withoutRedirecting()->connectTimeout(2)->timeout(8)
                    ->get('https://rajaongkir.komerce.id/api/v1/destination/'.$path, $search ? ['search' => $query, 'limit' => 50, 'offset' => 0] : []);
            } catch (ConnectionException) {
                throw new ApiProblem(503, 'DIRECTORY_UNAVAILABLE', 'RajaOngkir belum dapat dihubungi. Coba kembali.');
            }
            if ($response->status() === 404 || $response->json('meta.code') === 404) {
                return [];
            }
            if (! $response->successful() || ! is_array($response->json('data'))) {
                throw new ApiProblem(503, 'DIRECTORY_UNAVAILABLE', 'Daftar wilayah belum tersedia. Coba kembali.');
            }
            $rows = [];
            foreach ($response->json('data') as $item) {
                $id = $item[$international ? 'country_id' : 'id'] ?? null;
                $name = $item[$international ? 'country_name' : ($search ? 'label' : 'name')] ?? null;
                if (! ctype_digit((string) $id) || ! is_string($name) || trim($name) === '' || mb_strlen($name) > 255 || ($international && strcasecmp(trim($name), 'Indonesia') === 0)) {
                    continue;
                }
                $zip = (string) ($item['zip_code'] ?? '');
                if ($level === 'domestic') {
                    $details = [];
                    foreach (['province', 'city', 'district', 'subdistrict'] as $part) {
                        $text = $item[$part.'_name'] ?? '';
                        if (! is_string($text) || $text === '' || mb_strlen($text) > 120) {
                            continue 2;
                        }
                        $details[$part === 'subdistrict' ? 'sub-district' : $part] = $text;
                    }
                    Cache::put("shipping-domestic:$id", $details + ['scope' => 'domestic', 'search_id' => (string) $id], 172800);
                }
                $rows[] = ['id' => (string) $id, 'name' => trim($name), 'zip' => preg_match('/^\d{5}$/D', $zip) ? $zip : ''];
            }

            return $rows;
        });
        foreach ($rows as $row) {
            Cache::put("shipping-location:$level:$parent:".$row['id'], $row, 86400);
        }

        return $rows;
    }

    /** Resolve only upstream-issued choices along the same parent chain.
     * @param  array<string,string>  $input
     * @return array<string,string>
     */
    public static function resolve(array $input): array
    {
        $international = $input['scope'] === 'international';
        if (! $international && isset($input['search_id'])) {
            return Cache::get('shipping-domestic:'.$input['search_id']) ?? throw ValidationException::withMessages(['location' => 'Cari dan pilih kembali tujuan pengiriman.']);
        }
        $result = ['scope' => $input['scope']];
        $parent = '';
        foreach ($international ? ['country'] : self::LEVELS as $level) {
            $id = $input[$level] ?? '';
            if ($level === 'sub-district' && $id === '') {
                break;
            }
            $row = Cache::get("shipping-location:$level:$parent:$id");
            if (! $row) {
                throw ValidationException::withMessages(['location' => 'Pilih ulang wilayah dari daftar RajaOngkir.']);
            }
            $result[$level] = $row['name'];
            $result[$level.'_id'] = $id;
            $parent = $id;
        }
        if ($international) {
            $result['city'] = $input['locality'] ?? throw ValidationException::withMessages(['location' => 'Isi kota tujuan.']);
        }

        return $result;
    }

    /** @param array<string,string> $location */
    public static function district(array $location): int
    {
        $country = DB::table('regions')->where(['code' => 'ID', 'kind' => 'COUNTRY']);
        if (! $country->exists()) {
            DB::table('regions')->insertOrIgnore(['code' => 'ID', 'name' => 'Indonesia', 'kind' => 'COUNTRY']);
        }
        $parent = $country->where('active', true)->sharedLock()->value('id')
            ?? throw ValidationException::withMessages(['location' => 'Indonesia belum aktif pada wilayah toko.']);
        foreach (['province', 'city', 'district'] as $level) {
            $kind = strtoupper($level);
            $name = $location[$level];
            $code = 'RO-'.$kind.'-'.($location[$level.'_id'] ?? substr(hash('sha256', "$parent:$name"), 0, 22));
            $match = DB::table('regions')->where(['kind' => $kind, 'parent_id' => $parent])->whereRaw('lower(name) = lower(?)', [$name])->orderBy('id')->first();
            if (! $match) {
                DB::table('regions')->insertOrIgnore(['code' => $code, 'name' => $name, 'kind' => $kind, 'parent_id' => $parent]);
                $match = DB::table('regions')->where(['code' => $code, 'parent_id' => $parent])->first();
            }
            if (! $match?->active) {
                throw ValidationException::withMessages(['location' => 'Wilayah ini belum aktif untuk pengiriman toko.']);
            }
            $parent = $match->id;
        }

        return $parent;
    }
}
