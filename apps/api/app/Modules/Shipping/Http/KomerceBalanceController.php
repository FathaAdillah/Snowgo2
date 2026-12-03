<?php

namespace App\Modules\Shipping\Http;

use App\Support\Http\ApiInput;
use App\Support\Http\ApiProblem;
use App\Support\Http\ApiResponse;
use App\Support\Providers\KomerceClient;
use App\Support\Providers\KomerceFailure;
use Dedoc\Scramble\Attributes\Response;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;

final class KomerceBalanceController
{
    #[Response(200, type: 'array{success:bool,message:string,data:array{balance:int,currency:string,status:string,environment:string,updated_at:string,checked_at:string},meta:array{request_id:string}}')]
    #[Response(403, 'Permission denied', type: ApiResponse::ERROR_SCHEMA)]
    #[Response(409, 'Delivery key missing', type: ApiResponse::ERROR_SCHEMA)]
    #[Response(429, 'Rate limited', type: ApiResponse::ERROR_SCHEMA)]
    #[Response(502, 'Invalid provider response', type: ApiResponse::ERROR_SCHEMA)]
    #[Response(503, 'Provider unavailable', type: ApiResponse::ERROR_SCHEMA)]
    public function __invoke(Request $request, KomerceClient $komerce): JsonResponse
    {
        ApiInput::fields($request, []);
        if (blank(config('services.komerce.delivery_key'))) {
            throw new ApiProblem(409, 'KOMERCE_DELIVERY_KEY_MISSING', 'Kunci Shipping Delivery belum dikonfigurasi.', headers: ['Cache-Control' => 'private, no-store']);
        }
        try {
            // Use the delivery key and its configured environment, never a production fallback.
            $response = $komerce->request('delivery', 'GET', '/user/api/v1/wallet/balance');
        } catch (KomerceFailure $exception) {
            $limited = $exception->upstreamStatus === 429;
            throw new ApiProblem(
                $limited ? 429 : 503,
                $limited ? 'PROVIDER_RATE_LIMITED' : 'PROVIDER_UNAVAILABLE',
                $limited ? 'Batas pemeriksaan saldo tercapai. Coba lagi beberapa saat.' : 'Saldo pengiriman belum dapat dibaca dari Komerce. Periksa koneksi dan akses API akun, lalu coba lagi.',
                headers: ['Cache-Control' => 'private, no-store']
                    + ($exception->retryAfter === null ? [] : ['Retry-After' => (string) $exception->retryAfter]),
            );
        }
        $data = $response['data'] ?? null;
        if (($response['meta']['status'] ?? null) !== 'success' || ! is_array($data)
            || ! is_int($data['balance'] ?? null) || $data['balance'] < 0 || $data['balance'] > 9_007_199_254_740_991
            || Validator::make($data, [
                'currency' => 'required|string|in:IDR',
                'status' => 'required|string|max:40',
                'updated_at' => 'required|string|date',
            ])->fails()) {
            throw new ApiProblem(502, 'PROVIDER_RESPONSE_INVALID', 'Respons saldo Komerce tidak valid. Saldo belum diperbarui.', headers: ['Cache-Control' => 'private, no-store']);
        }

        return ApiResponse::success([
            'balance' => $data['balance'],
            'currency' => $data['currency'],
            'status' => $data['status'],
            'environment' => config('services.komerce.env') === 'production' ? 'production' : 'sandbox',
            'updated_at' => Carbon::parse($data['updated_at'])->toISOString(),
            'checked_at' => now()->toISOString(),
        ])->header('Cache-Control', 'private, no-store');
    }
}
