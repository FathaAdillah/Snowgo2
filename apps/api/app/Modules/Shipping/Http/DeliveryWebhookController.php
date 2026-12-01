<?php

namespace App\Modules\Shipping\Http;

use App\Modules\Shipping\KomerceTracking;
use App\Support\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use JsonException;

final class DeliveryWebhookController
{
    public function __invoke(Request $request, KomerceTracking $tracking): JsonResponse
    {
        $raw = $request->getContent();
        try {
            $payload = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return ApiResponse::error('INVALID_WEBHOOK', 'Payload webhook tidak valid.', 422);
        }
        if (! is_array($payload) || ! is_string($payload['order_no'] ?? null) || trim($payload['order_no']) === ''
            || ! is_string($payload['cnote'] ?? null) || trim($payload['cnote']) === ''
            || ! is_string($payload['status'] ?? null) || trim($payload['status']) === '') {
            return ApiResponse::error('INVALID_WEBHOOK', 'Payload webhook tidak lengkap.', 422);
        }
        $key = hash('sha256', $raw);
        DB::table('provider_webhook_events')->insertOrIgnore([
            'provider' => 'KOMERCE_DELIVERY',
            'event_key' => $key,
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            'received_at' => now(),
        ]);
        $event = DB::table('provider_webhook_events')->where(['provider' => 'KOMERCE_DELIVERY', 'event_key' => $key])->first();
        if ($event?->processed_at !== null) {
            return ApiResponse::success(['received' => true]);
        }
        try {
            $tracking->refreshFromHint($payload['order_no'], $payload['cnote']);
            DB::table('provider_webhook_events')->where('id', $event->id)->update(['processed_at' => now(), 'error' => null]);
        } catch (\Throwable) {
            DB::table('provider_webhook_events')->where('id', $event->id)
                ->update(['error' => 'Provider history refresh failed.']);
        }

        return ApiResponse::success(['received' => true]);
    }
}
