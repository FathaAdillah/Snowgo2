<?php

namespace App\Modules\Customers\Http;

use App\Support\Http\ApiProblem;
use Dedoc\Scramble\Attributes\Response;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

final class AddressEstimate
{
    #[Response(200, 'Indicative shipping costs, not a checkout quote', type: 'array{success:bool,message:string,data:list<array{carrier:string,service:string,amount:float,currency:string,eta:string}>,meta:array{request_id:string}}')]
    public function __invoke(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['weight' => 'required|integer|between:1,100000']);
        $address = DB::table('addresses')->where(['user_id' => $request->user()->id, 'public_id' => $id])->whereNull('deleted_at')->first(['destination']) ?? abort(404);
        $location = json_decode($address->destination ?? '{}', true);
        $foreign = ($location['scope'] ?? '') === 'international';
        $mode = $foreign ? 'international' : (isset($location['search_id']) ? 'domestic' : 'district');
        $destination = $location[$foreign ? 'country_id' : ($mode === 'district' ? 'district_id' : 'search_id')] ?? null;
        if (! $destination) {
            throw new ApiProblem(409, 'DESTINATION_REQUIRED', 'Pilih ulang wilayah alamat melalui RajaOngkir untuk melihat estimasi.');
        }
        $key = config('services.rajaongkir.cost_key');
        $origin = config("services.rajaongkir.{$mode}_origin");
        $courier = config('services.rajaongkir.'.($foreign ? 'international' : 'domestic').'_couriers');
        if (blank($key) || blank($origin) || blank($courier)) {
            throw new ApiProblem(503, 'COST_NOT_CONFIGURED', 'Estimasi belum tersedia. Toko perlu melengkapi konfigurasi ongkir.');
        }
        $params = ['origin' => $origin, 'destination' => $destination, 'courier' => $courier, 'weight' => $data['weight'], 'price' => 'lowest'];
        $rates = Cache::remember('address-estimate:'.$mode.':'.hash('sha256', json_encode($params, JSON_THROW_ON_ERROR)), 300, function () use ($mode, $params, $key, $foreign) {
            $path = match ($mode) {
                'district' => 'district/domestic-cost',
                'international' => 'international-cost',
                default => 'domestic-cost',
            };
            try {
                $r = Http::asForm()->acceptJson()->withHeaders(['key' => $key])->withoutRedirecting()->connectTimeout(2)->timeout(8)
                    ->post('https://rajaongkir.komerce.id/api/v1/calculate/'.$path, $params);
            } catch (ConnectionException) {
                throw new ApiProblem(503, 'COST_UNAVAILABLE', 'RajaOngkir belum dapat dihubungi.');
            }
            if (! $r->successful() || ! is_array($r->json('data'))) {
                throw new ApiProblem(503, 'COST_UNAVAILABLE', 'Estimasi ongkir belum tersedia untuk rute ini.');
            }
            $rates = [];
            foreach ($r->json('data') as $row) {
                $currency = $row['currency'] ?? ($foreign ? null : 'IDR');
                if (! is_string($currency) || ! preg_match('/^[A-Z]{3}$/D', $currency) || ! is_numeric($row['cost'] ?? null) || $row['cost'] < 0) {
                    continue;
                }
                $rates[] = ['carrier' => (string) ($row['name'] ?? ''), 'service' => (string) ($row['service'] ?? ''),
                    'amount' => (float) $row['cost'], 'currency' => $currency, 'eta' => (string) ($row['etd'] ?? '')];
            }

            return $rates;
        });

        return CustomerResponse::ok($rates);
    }
}
