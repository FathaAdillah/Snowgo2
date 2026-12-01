<?php

namespace App\Modules\Shipping;

use App\Modules\Foundation\Audit\Journal;
use App\Modules\Foundation\Audit\Subject;
use App\Modules\Foundation\Outbox\Outbox;
use App\Support\Http\ApiProblem;
use Illuminate\Support\Facades\DB;

final class KomerceDelivery
{
    /** @return array{shipment_id:int,existing_order_no:string|null,payload:array<string,mixed>|null} */
    public function beginOrder(string $number, int $actor, bool $acknowledgeUncertain = false): array
    {
        return DB::transaction(function () use ($number, $actor, $acknowledgeUncertain): array {
            [$order, $shipment] = Packages::lock($number);
            Packages::requireDispatchReady($order, $shipment);
            if ($shipment->provider !== 'KOMERCE') {
                throw Packages::invalid();
            }
            if ($shipment->provider_order_no !== null) {
                return ['shipment_id' => $shipment->id, 'existing_order_no' => $shipment->provider_order_no, 'payload' => null];
            }
            if ($shipment->provider_order_state === 'CREATING') {
                throw new ApiProblem(409, 'PROVIDER_REQUEST_IN_PROGRESS', 'Permintaan order Komerce sebelumnya masih perlu direkonsiliasi.');
            }
            if ($shipment->provider_order_state === 'UNCERTAIN' && ! $acknowledgeUncertain) {
                throw new ApiProblem(409, 'PROVIDER_ORDER_UNCERTAIN', 'Periksa dashboard Komerce untuk memastikan order belum dibuat sebelum mencoba ulang.');
            }
            $payload = $this->orderPayload($order, $shipment);
            DB::table('shipments')->where('id', $shipment->id)->update(['provider_order_state' => 'CREATING']);
            app(Journal::class)->audit('KomerceOrderCreating', Subject::Shipment, $shipment->id, $actor, null, ['status' => 'CREATING']);

            return ['shipment_id' => $shipment->id, 'existing_order_no' => null, 'payload' => $payload];
        });
    }

    public function saveOrder(int $shipment, string $orderNo, int $actor): bool
    {
        return DB::transaction(function () use ($shipment, $orderNo, $actor): bool {
            $row = DB::table('shipments')->where('id', $shipment)->lockForUpdate()->firstOrFail();
            if ($row->status === 'CANCELLED') {
                return false;
            }
            if ($row->provider_order_no !== null) {
                return true;
            }
            DB::table('shipments')->where('id', $shipment)->update(['provider_order_no' => $orderNo, 'provider_order_state' => 'CREATED']);
            app(Journal::class)->audit('KomerceOrderCreated', Subject::Shipment, $shipment, $actor, ['status' => 'CREATING'], ['status' => 'CREATED']);
            app(Outbox::class)->record('KomerceOrderCreated', 'shipment', $shipment, ['provider_order_no' => $orderNo]);

            return true;
        });
    }

    public function saveAwbIssued(int $shipment, string $awb): void
    {
        DB::transaction(function () use ($shipment, $awb) {
            $row = DB::table('shipments')->where('id', $shipment)->lockForUpdate()->firstOrFail();
            if ($row->provider !== 'KOMERCE' || $row->status !== 'PENDING'
                || ! in_array($row->provider_order_state, ['CREATED', 'AWB_ISSUED'], true)
                || ($row->provider_awb !== null && $row->provider_awb !== $awb)) {
                throw Packages::invalid();
            }
            DB::table('shipments')->where('id', $shipment)->update([
                'provider_awb' => $awb,
                'provider_order_state' => 'AWB_ISSUED',
            ]);
        });
    }

    public function markFailed(int $shipment, int $actor): void
    {
        DB::transaction(function () use ($shipment, $actor) {
            $row = DB::table('shipments')->where('id', $shipment)->lockForUpdate()->first();
            if (! $row || $row->provider_order_no !== null || $row->provider_order_state !== 'CREATING') {
                return;
            }
            DB::table('shipments')->where('id', $shipment)->update(['provider_order_state' => 'FAILED']);
            app(Journal::class)->audit('KomerceOrderFailed', Subject::Shipment, $shipment, $actor, ['status' => 'CREATING'], ['status' => 'FAILED']);
        });
    }

    public function markUncertain(int $shipment, int $actor): void
    {
        DB::transaction(function () use ($shipment, $actor) {
            $row = DB::table('shipments')->where('id', $shipment)->lockForUpdate()->first();
            if (! $row || $row->provider_order_no !== null || $row->provider_order_state !== 'CREATING') {
                return;
            }
            DB::table('shipments')->where('id', $shipment)->update(['provider_order_state' => 'UNCERTAIN']);
            app(Journal::class)->audit('KomerceOrderUncertain', Subject::Shipment, $shipment, $actor, ['status' => 'CREATING'], ['status' => 'UNCERTAIN']);
        });
    }

    /** @return array<string,mixed> */
    private function orderPayload(\stdClass $order, \stdClass $shipment): array
    {
        $warehouse = DB::table('warehouses')->where('id', $shipment->warehouse_id)->firstOrFail();
        $address = DB::table('order_addresses')->where('order_id', $order->id)->firstOrFail();
        $shipperDestination = DB::table('komerce_destinations')->where('region_id', $warehouse->district_id)->value('destination_id');
        $receiverDestination = DB::table('komerce_destinations')->where('region_id', $address->district_id)->value('destination_id');
        $phone = config('services.komerce.shipper_phone');
        $email = config('services.komerce.shipper_email') ?: config('mail.from.address');
        if (! $shipperDestination || ! $receiverDestination || blank($phone) || blank($email)) {
            throw new ApiProblem(409, 'KOMERCE_SENDER_INCOMPLETE', 'Lengkapi pemetaan wilayah, telepon, dan email gudang pengirim.');
        }
        $freight = DB::table('provider_freights')->where(['id' => $shipment->provider_freight_id, 'provider' => 'KOMERCE'])->first()
            ?? throw new ApiProblem(409, 'NO_SHIPPING_RATE', 'Tarif Komerce yang dipilih sudah tidak tersedia.');
        $provider = json_decode($freight->provider_details, true, flags: JSON_THROW_ON_ERROR);
        $items = DB::table('shipment_items as l')->join('order_items as i', 'i.id', '=', 'l.order_item_id')
            ->leftJoin('product_variants as v', 'v.id', '=', 'i.variant_id')->where('l.shipment_id', $shipment->id)
            ->orderBy('i.id')->get(['l.qty', 'i.product_snapshot', 'i.variant_snapshot', 'i.unit_amount', 'i.weight_g',
                'v.length_mm', 'v.width_mm', 'v.height_mm']);
        $details = $items->map(fn ($item) => [
            'product_name' => $item->product_snapshot,
            'product_variant_name' => $item->variant_snapshot ?: $item->product_snapshot,
            'product_price' => (int) $item->unit_amount,
            'product_weight' => (int) ($item->weight_g ?: $shipment->weight_g),
            'product_width' => max(1, (int) ceil(($item->width_mm ?? 10) / 10)),
            'product_height' => max(1, (int) ceil(($item->height_mm ?? 10) / 10)),
            'product_length' => max(1, (int) ceil(($item->length_mm ?? 10) / 10)),
            'qty' => (int) $item->qty,
            'subtotal' => (int) $item->unit_amount * (int) $item->qty,
        ])->all();
        $subtotal = array_sum(array_column($details, 'subtotal'));
        $userEmail = DB::table('users')->where('id', $order->user_id)->value('email');

        return [
            'order_date' => now()->toDateString(),
            'brand_name' => config('app.name'),
            'shipper_name' => $warehouse->name,
            'shipper_phone' => $phone,
            'shipper_destination_id' => (int) $shipperDestination,
            'shipper_address' => $warehouse->address,
            'shipper_email' => $email,
            'receiver_name' => $address->recipient,
            'receiver_phone' => $address->phone,
            'receiver_destination_id' => (int) $receiverDestination,
            'receiver_address' => trim($address->line1.' '.($address->line2 ?? '').' '.$address->postal_code),
            'receiver_email' => $userEmail,
            'shipping' => $provider['shipping_name'] ?? $shipment->carrier_label,
            'shipping_type' => $provider['shipping_type'] ?? $provider['service_name'] ?? $shipment->service_code,
            'payment_method' => 'BANK TRANSFER',
            'shipping_cost' => (int) ($provider['shipping_cost'] ?? $shipment->shipping_amount),
            'shipping_cashback' => 0,
            'service_fee' => (int) ($provider['service_fee'] ?? 0),
            'additional_cost' => 0,
            'grand_total' => $subtotal + (int) $shipment->shipping_amount,
            'cod_value' => 0,
            'insurance_value' => 0,
            'order_details' => $details,
        ];
    }
}
