<?php

namespace App\Modules\Payments\Http;

use App\Modules\Payments\KomercePaymentLifecycle;
use App\Support\Http\ApiResponse;
use App\Support\Providers\KomerceFailure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class KomercePaymentWebhookController
{
    public function __invoke(Request $request, KomercePaymentLifecycle $lifecycle): JsonResponse
    {
        $body = $request->getContent();
        $key = config('services.komerce.callback_key');
        $signature = (string) $request->header('X-Callback-Api-Key', '');
        if (! is_string($key) || $key === '' || ! hash_equals(hash_hmac('sha256', $body, $key), $signature)) {
            return ApiResponse::error('INVALID_CALLBACK_SIGNATURE', 'Callback signature tidak valid.', 401);
        }
        $payload = json_decode($body, true);
        if (! is_array($payload) || json_last_error() !== JSON_ERROR_NONE) {
            return ApiResponse::error('INVALID_WEBHOOK', 'Payload callback tidak valid.', 422);
        }
        $data = is_array($payload['data'] ?? null) ? $payload['data'] : $payload;
        $providerReference = $data['payment_id'] ?? null;
        if (! is_string($providerReference) || trim($providerReference) === '') {
            return ApiResponse::error('INVALID_WEBHOOK', 'Referensi pembayaran tidak ditemukan.', 422);
        }
        $eventKey = hash('sha256', $body);
        DB::table('provider_webhook_events')->insertOrIgnore([
            'provider' => 'KOMERCE_PAYMENT', 'event_key' => $eventKey,
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR), 'received_at' => now(),
        ]);
        $event = DB::table('provider_webhook_events')->where(['provider' => 'KOMERCE_PAYMENT', 'event_key' => $eventKey])->first();
        if ($event?->processed_at) {
            return ApiResponse::success(['received' => true]);
        }
        try {
            $lifecycle->confirm($providerReference);
        } catch (KomerceFailure $exception) {
            DB::table('provider_webhook_events')->where('id', $event->id)->update(['error' => (string) ($exception->upstreamStatus ?? 502)]);

            return ApiResponse::error('PAYMENT_PROVIDER_UNAVAILABLE', 'Status pembayaran belum dapat dikonfirmasi.', 502);
        }
        DB::table('provider_webhook_events')->where('id', $event->id)->update(['processed_at' => now(), 'error' => null]);

        return ApiResponse::success(['received' => true]);
    }
}
