<?php

namespace App\Modules\Shipping;

use App\Support\Providers\KomerceClient;
use App\Support\Providers\KomerceFailure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class KomerceTracking implements TrackingProvider
{
    public function __construct(private readonly KomerceClient $komerce) {}

    /** @return array{events:list<array{id:string,status:string,at:string,note?:string}>} */
    public function poll(string $tracking): array
    {
        $shipment = DB::table('shipments')->where(['provider' => 'KOMERCE', 'tracking_number' => $tracking])->first();
        if (! $shipment) {
            return ['events' => []];
        }
        $response = $this->history($this->shippingName($shipment), $tracking);
        $events = [];
        foreach ($response['data']['history'] ?? [] as $event) {
            if (! is_array($event) || ! is_string($event['status'] ?? null) || ! is_string($event['date'] ?? null)) {
                continue;
            }
            $events[] = [
                'id' => hash('sha256', json_encode($event, JSON_THROW_ON_ERROR)),
                'status' => $event['status'],
                'at' => $event['date'],
                'note' => is_string($event['desc'] ?? null) ? $event['desc'] : '',
            ];
        }

        return ['events' => $events];
    }

    public function pollActive(): int
    {
        $count = 0;
        DB::table('shipments')->where('provider', 'KOMERCE')->whereNotNull('provider_order_no')->whereNotNull('tracking_number')
            ->whereIn('status', array_keys(Tracking::TRANSITIONS))->orderBy('id')->chunkById(100, function ($shipments) use (&$count) {
                foreach ($shipments as $shipment) {
                    try {
                        $this->refreshShipment($shipment, $shipment->tracking_number);
                        $count++;
                    } catch (KomerceFailure) {
                    }
                }
            });

        return $count;
    }

    public function refreshFromHint(string $orderNo, string $awb): void
    {
        $shipment = DB::table('shipments')->where(['provider' => 'KOMERCE', 'provider_order_no' => $orderNo])->first();
        if (! $shipment) {
            return;
        }
        $tracking = $shipment->provider_awb ?: $shipment->tracking_number;
        if (! is_string($tracking) || trim($tracking) === '') {
            return;
        }
        if (trim($awb) !== $tracking) {
            throw new \UnexpectedValueException('Delivery webhook AWB does not match the shipment.');
        }

        $this->refreshShipment($shipment, $tracking);
    }

    /** @return array<string,mixed> */
    private function history(string $shipping, string $awb): array
    {
        $response = $this->komerce->request('delivery', 'GET', '/order/api/v1/orders/history-airway-bill', [
            'shipping' => $shipping,
            'airway_bill' => $awb,
        ]);
        if (($response['meta']['status'] ?? null) !== 'success' || ! is_array($response['data']['history'] ?? null)) {
            throw new KomerceFailure((int) ($response['meta']['code'] ?? 502), null, 'Komerce tidak mengembalikan riwayat pengiriman yang valid.');
        }

        return $response;
    }

    private function refreshShipment(object $shipment, string $awb): void
    {
        $response = $this->history($this->shippingName($shipment), $awb);
        foreach ($response['data']['history'] as $event) {
            if (! is_array($event) || ! is_string($event['status'] ?? null) || ! is_string($event['date'] ?? null)) {
                continue;
            }
            $raw = trim($event['status']);
            $providerStatus = mb_strtolower($raw);
            $english = match ($providerStatus) {
                'pickup' => 'PICKED_UP',
                'process', 'sent' => 'IN_TRANSIT',
                'delivered', 'received' => 'DELIVERED',
                default => null,
            };
            $normalized = $english ?? match ($providerStatus) {
                'diajukan' => null,
                'dijemput' => 'PICKED_UP',
                'dikirim' => 'IN_TRANSIT',
                'selesai', 'diterima' => 'DELIVERED',
                'retur' => 'RETURNED',
                'dibatalkan' => null,
                default => 'UNKNOWN',
            };
            if ($normalized === null) {
                continue;
            }
            try {
                $at = Carbon::parse($event['date']);
            } catch (\Throwable) {
                continue;
            }
            app(Tracking::class)->append(
                $shipment->number,
                // These aliases were previously recorded as UNKNOWN. Give them a distinct key so a poll can apply them.
                'provider:'.hash('sha256', json_encode($english === null ? $event : [$event, $english], JSON_THROW_ON_ERROR)),
                $normalized,
                $at,
                null,
                is_string($event['desc'] ?? null) ? mb_substr($event['desc'], 0, 1000) : null,
                $raw,
            );
        }
    }

    private function shippingName(object $shipment): string
    {
        if ($shipment->provider_freight_id) {
            $details = DB::table('provider_freights')->where(['id' => $shipment->provider_freight_id, 'provider' => 'KOMERCE'])->value('provider_details');
            if (is_string($details)) {
                $decoded = json_decode($details, true);
                if (is_array($decoded) && is_string($decoded['shipping_name'] ?? null)) {
                    return $decoded['shipping_name'];
                }
            }
        }

        return $shipment->carrier_label;
    }
}
