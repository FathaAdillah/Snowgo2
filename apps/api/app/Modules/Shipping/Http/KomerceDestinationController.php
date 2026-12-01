<?php

namespace App\Modules\Shipping\Http;

use App\Modules\Foundation\Audit\Journal;
use App\Modules\Foundation\Audit\Subject;
use App\Modules\Foundation\Idempotency\IdempotentMutation;
use App\Support\Http\ApiInput;
use App\Support\Http\ApiProblem;
use App\Support\Http\ApiResponse;
use App\Support\Providers\KomerceClient;
use App\Support\Providers\KomerceFailure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class KomerceDestinationController
{
    public function search(Request $request, KomerceClient $komerce): JsonResponse
    {
        $data = $request->validate(['keyword' => 'required|string|min:2|max:120']);
        ApiInput::fields($request, $data);
        if (blank(config('services.komerce.delivery_key'))) {
            throw new ApiProblem(409, 'KOMERCE_DELIVERY_KEY_MISSING', 'KOMERCE_DELIVERY_KEY belum diisi');
        }

        try {
            $response = $komerce->request('delivery', 'GET', '/tariff/api/v1/destination/search', ['keyword' => $data['keyword']]);
        } catch (KomerceFailure $exception) {
            throw new ApiProblem(
                $exception->upstreamStatus === 429 ? 429 : ($exception->upstreamStatus ?? 503),
                $exception->upstreamStatus === 429 ? 'PROVIDER_RATE_LIMITED' : 'PROVIDER_UNAVAILABLE',
                $exception->getMessage(),
                $exception->retryAfter === null ? [] : ['retry_after' => $exception->retryAfter],
                $exception->retryAfter === null ? [] : ['Retry-After' => (string) $exception->retryAfter],
            );
        }
        $destinations = $response['data'] ?? [];
        if (! is_array($destinations)) {
            throw new ApiProblem(503, 'PROVIDER_UNAVAILABLE', 'Layanan Komerce mengembalikan data wilayah yang tidak valid.');
        }
        $rows = [];
        foreach (array_slice($destinations, 0, 50) as $destination) {
            if (! is_array($destination) || (! is_int($destination['id'] ?? null) && ! is_string($destination['id'] ?? null))
                || ! preg_match('/^[0-9]{1,32}$/D', (string) $destination['id']) || ! is_string($destination['label'] ?? null)) {
                continue;
            }
            $rows[] = ['id' => (string) $destination['id'], 'label' => mb_substr($destination['label'], 0, 255)];
        }

        return ApiResponse::success($rows)->header('Cache-Control', 'private, no-store');
    }

    public function map(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'destination_id' => ['required', 'string', 'regex:/\A[0-9]{1,32}\z/D'],
            'label' => 'required|string|max:255',
        ]);
        ApiInput::fields($request, $data);
        $actor = $request->user();

        return app(IdempotentMutation::class)->run($request, function () use ($actor) {
            abort_unless($actor?->can('shipping.region.map'), 403);

            return 'user:'.$actor->id;
        }, function () use ($actor, $id, $data) {
            abort_unless($actor?->fresh()?->can('shipping.region.map'), 403);

            return DB::transaction(function () use ($actor, $id, $data) {
                $region = DB::table('regions')->where('id', $id)->lockForUpdate()->first() ?? abort(404);
                $before = DB::table('komerce_destinations')->where('region_id', $id)->lockForUpdate()->first();
                $mapping = [
                    'region_id' => $id,
                    'destination_id' => $data['destination_id'],
                    'label' => $data['label'],
                    'mapped_by' => $actor->id,
                    'mapped_at' => now(),
                    'updated_at' => now(),
                ];
                DB::table('komerce_destinations')->updateOrInsert(['region_id' => $id], $mapping + ['created_at' => now()]);
                app(Journal::class)->audit('KomerceDestinationMapped', Subject::Region, $id, $actor->id,
                    $before ? ['destination_id' => $before->destination_id, 'label' => $before->label] : null,
                    ['destination_id' => $data['destination_id'], 'label' => $data['label']]);

                return ApiResponse::success([
                    'region_id' => $region->id,
                    'destination_id' => $data['destination_id'],
                    'label' => $data['label'],
                    'mapped_at' => now()->toISOString(),
                ]);
            });
        })->header('Cache-Control', 'private, no-store');
    }
}
