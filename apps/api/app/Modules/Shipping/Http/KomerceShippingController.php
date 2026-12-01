<?php

namespace App\Modules\Shipping\Http;

use App\Modules\Foundation\Idempotency\IdempotentMutation;
use App\Modules\Shipping\KomerceDelivery;
use App\Modules\Shipping\Packages;
use App\Support\Http\ApiInput;
use App\Support\Http\ApiProblem;
use App\Support\Http\ApiResponse;
use App\Support\Providers\KomerceClient;
use App\Support\Providers\KomerceFailure;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

final class KomerceShippingController
{
    public function createOrder(Request $request, string $number, KomerceDelivery $delivery, KomerceClient $komerce): JsonResponse
    {
        $input = $request->validate(['acknowledge_uncertain' => 'sometimes|boolean']);
        ApiInput::fields($request, $input);
        $this->requireDeliveryKey();
        $actor = $request->user();

        return app(IdempotentMutation::class)->runPrepared($request, fn () => $this->authorize($request, ['shipping.shipment.view', 'shipping.awb.create']), function () use ($actor, $number, $delivery, $komerce, $input): Closure {
            $prepared = $delivery->beginOrder($number, $actor->id, (bool) ($input['acknowledge_uncertain'] ?? false));
            if ($prepared['existing_order_no'] !== null) {
                try {
                    $komerce->request('delivery', 'GET', '/order/api/v1/orders/detail', ['order_no' => $prepared['existing_order_no']]);
                } catch (KomerceFailure) {
                }

                return fn () => ApiResponse::success(Packages::detail($number));
            }
            try {
                $response = $komerce->request('delivery', 'POST', '/order/api/v1/orders/store', body: $prepared['payload']);
            } catch (KomerceFailure $failure) {
                if ($failure->upstreamStatus !== null && $failure->upstreamStatus >= 400 && $failure->upstreamStatus < 500) {
                    $delivery->markFailed($prepared['shipment_id'], $actor->id);
                    throw $this->providerProblem($failure, 'PROVIDER_ORDER_UNAVAILABLE');
                }
                $delivery->markUncertain($prepared['shipment_id'], $actor->id);

                return fn () => ApiResponse::error('PROVIDER_ORDER_UNCERTAIN', 'Periksa dashboard Komerce untuk memastikan order belum dibuat sebelum mencoba ulang.', 409);
            }
            $orderNo = $response['data']['order_no'] ?? null;
            if (($response['meta']['status'] ?? null) !== 'success') {
                $delivery->markFailed($prepared['shipment_id'], $actor->id);
                throw new ApiProblem(502, 'PROVIDER_ORDER_FAILED', 'Komerce tidak membuat order pengiriman.');
            }
            if (! is_string($orderNo) || $orderNo === '') {
                $delivery->markUncertain($prepared['shipment_id'], $actor->id);

                return fn () => ApiResponse::error('PROVIDER_ORDER_UNCERTAIN', 'Periksa dashboard Komerce untuk memastikan order belum dibuat sebelum mencoba ulang.', 409);
            }

            if (! $delivery->saveOrder($prepared['shipment_id'], $orderNo, $actor->id)) {
                try {
                    $cancelled = $komerce->request('delivery', 'PUT', '/order/api/v1/orders/cancel', body: ['order_no' => $orderNo]);
                    if (($cancelled['meta']['status'] ?? null) !== 'success') {
                        Log::warning('Komerce order cancellation refused after local shipment cancellation.', ['shipment_id' => $prepared['shipment_id']]);
                    }
                } catch (\Throwable $failure) {
                    Log::warning('Komerce order cancellation failed after local shipment cancellation.', [
                        'shipment_id' => $prepared['shipment_id'],
                        'exception' => $failure::class,
                    ]);
                }
                throw new ApiProblem(409, 'SHIPMENT_CANCELLED', 'Paket sudah dibatalkan sebelum order Komerce tersimpan.');
            }

            return fn () => ApiResponse::success(Packages::detail($number));
        })->header('Cache-Control', 'private, no-store');
    }

    public function pickup(Request $request, KomerceClient $komerce, KomerceDelivery $delivery): JsonResponse
    {
        $this->requireDeliveryKey();
        $data = $request->validate([
            'shipment_numbers' => 'required|array|list|min:1|max:50',
            'shipment_numbers.*' => 'required|string|max:40|distinct',
            'pickup_date' => 'required|date_format:Y-m-d|after_or_equal:today',
            'pickup_time' => 'required|date_format:H:i',
            'pickup_vehicle' => 'required|string|in:Motor,Mobil,Truk',
        ]);
        /** @var array{shipment_numbers:list<string>,pickup_date:string,pickup_time:string,pickup_vehicle:string} $data */
        ApiInput::fields($request, $data);
        if (Carbon::parse($data['pickup_date'].' '.$data['pickup_time'], config('app.timezone'))->lt(now()->addMinutes(90))) {
            throw ValidationException::withMessages(['pickup_time' => 'Jadwalkan pickup paling tidak 90 menit dari sekarang.']);
        }
        $actor = $request->user();

        return app(IdempotentMutation::class)->runPrepared($request, fn () => $this->authorize($request, ['shipping.pickup.create']), function () use ($data, $actor, $komerce, $delivery): Closure {
            /** @var array<string, array{id:int,number:string,service_code:string,order_no:string,provider_awb:string|null,provider_order_state:string}> $shipments */
            $shipments = DB::transaction(function () use ($data): array {
                $rows = [];
                $warehouse = null;
                foreach (DB::table('shipments')->whereIn('number', $data['shipment_numbers'])->orderBy('id')->pluck('number') as $number) {
                    [$order, $shipment] = Packages::lock($number);
                    if ($shipment->provider !== 'KOMERCE' || $shipment->provider_order_no === null
                        || ! in_array($shipment->provider_order_state, ['CREATED', 'AWB_ISSUED'], true)
                        || ($shipment->provider_order_state === 'AWB_ISSUED' && ! $shipment->provider_awb)) {
                        throw new ApiProblem(409, 'INVALID_STATE_TRANSITION', 'Semua paket harus memiliki order Komerce yang siap pickup.');
                    }
                    if ($warehouse !== null && $warehouse !== $shipment->warehouse_id) {
                        throw new ApiProblem(409, 'INVALID_STATE_TRANSITION', 'Pickup harus berasal dari satu gudang.');
                    }
                    $warehouse = $shipment->warehouse_id;
                    Packages::requireDispatchReady($order, $shipment);
                    $rows[$shipment->provider_order_no] = [
                        'id' => $shipment->id,
                        'number' => $number,
                        'service_code' => $shipment->service_code,
                        'order_no' => $shipment->provider_order_no,
                        'provider_awb' => $shipment->provider_awb,
                        'provider_order_state' => $shipment->provider_order_state,
                    ];
                }
                if (count($rows) !== count($data['shipment_numbers'])) {
                    abort(404);
                }

                return $rows;
            });
            $toRequest = array_filter($shipments, fn ($shipment) => $shipment['provider_order_state'] === 'CREATED');
            $pickupResults = [];
            if ($toRequest !== []) {
                try {
                    $response = $komerce->request('delivery', 'POST', '/order/api/v1/pickup/request', [
                        'pickup_date' => $data['pickup_date'],
                        'pickup_time' => $data['pickup_time'],
                    ], [
                        'pickup_date' => $data['pickup_date'],
                        'pickup_time' => $data['pickup_time'],
                        'pickup_vehicle' => $data['pickup_vehicle'],
                        'orders' => array_map(fn ($row) => ['order_no' => $row['order_no']], array_values($toRequest)),
                    ]);
                } catch (KomerceFailure $failure) {
                    throw $this->providerProblem($failure, 'PROVIDER_PICKUP_UNAVAILABLE');
                }
                foreach (is_array($response['data'] ?? null) ? $response['data'] : [] as $result) {
                    if (is_array($result) && is_string($result['order_no'] ?? null)) {
                        $pickupResults[$result['order_no']] = $result;
                    }
                }
            }
            $results = [];
            foreach ($shipments as $orderNo => $shipment) {
                $result = $pickupResults[$orderNo] ?? null;
                $awb = $shipment['provider_awb'];
                if ($shipment['provider_order_state'] === 'CREATED'
                    && is_array($result) && ($result['status'] ?? null) === 'success'
                    && is_string($result['awb'] ?? null) && $result['awb'] !== '') {
                    $awb = $result['awb'];
                    $delivery->saveAwbIssued($shipment['id'], $awb);
                } elseif ($shipment['provider_order_state'] === 'CREATED') {
                    $results[] = ['shipment_number' => $shipment['number'], 'status' => 'FAILED'];

                    continue;
                }
                try {
                    DB::transaction(function () use ($shipment, $awb, $actor) {
                        Packages::act($shipment['number'], 'dispatch', ['service_code' => $shipment['service_code'], 'tracking_number' => $awb], $actor->id);
                        DB::table('shipments')->where('number', $shipment['number'])->update(['provider_order_state' => 'PICKED_UP']);
                    });
                    $results[] = ['shipment_number' => $shipment['number'], 'status' => 'DISPATCHED', 'tracking_number' => $awb];
                } catch (\Throwable) {
                    $results[] = ['shipment_number' => $shipment['number'], 'status' => 'FAILED'];
                }
            }

            return fn () => ApiResponse::success($results);
        })->header('Cache-Control', 'private, no-store');
    }

    public function labels(Request $request, KomerceClient $komerce): Response
    {
        $this->requireDeliveryKey();
        $data = $request->validate([
            'numbers' => 'required|array|list|min:1|max:50',
            'numbers.*' => 'required|string|max:40|distinct',
            'page' => 'required|string|in:page_1,page_2,page_4,page_5,page_6',
        ]);
        ApiInput::fields($request, $data);
        $rows = DB::table('shipments')->whereIn('number', $data['numbers'])->where('provider', 'KOMERCE')->whereNotNull('provider_order_no')->get(['number', 'provider_order_no']);
        if ($rows->count() !== count($data['numbers'])) {
            abort(404);
        }
        try {
            $response = $komerce->request('delivery', 'POST', '/order/api/v1/orders/print-label', [
                'page' => $data['page'],
                'order_no' => $rows->pluck('provider_order_no')->implode(','),
            ]);
        } catch (KomerceFailure $failure) {
            throw $this->providerProblem($failure, 'PROVIDER_LABEL_UNAVAILABLE');
        }
        $encoded = $response['data']['base_64'] ?? null;
        $pdf = is_string($encoded) ? base64_decode($encoded, true) : false;
        if (($response['meta']['status'] ?? null) !== 'success' || ! is_string($pdf)) {
            throw new ApiProblem(502, 'PROVIDER_LABEL_UNAVAILABLE', 'Komerce tidak mengembalikan PDF label yang valid.');
        }

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="shipment-labels.pdf"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function requireDeliveryKey(): void
    {
        if (blank(config('services.komerce.delivery_key'))) {
            throw new ApiProblem(409, 'KOMERCE_DELIVERY_KEY_MISSING', 'KOMERCE_DELIVERY_KEY belum diisi');
        }
    }

    private function providerProblem(KomerceFailure $failure, string $code): ApiProblem
    {
        return new ApiProblem(
            502,
            $code,
            $failure->getMessage(),
            $failure->retryAfter === null ? [] : ['retry_after' => $failure->retryAfter],
            $failure->retryAfter === null ? [] : ['Retry-After' => (string) $failure->retryAfter],
        );
    }

    /** @param list<string> $permissions */
    private function authorize(Request $request, array $permissions): string
    {
        $actor = $request->user();
        foreach ($permissions as $permission) {
            abort_unless($actor?->can($permission), 403);
        }

        return 'user:'.$actor->id;
    }
}
