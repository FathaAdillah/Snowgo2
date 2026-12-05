<?php

namespace App\Modules\Shipping;

use App\Modules\Foundation\Audit\Journal;
use App\Modules\Foundation\Audit\Subject;
use App\Modules\Foundation\Outbox\Outbox;
use App\Modules\Inventory\StockReservations;
use App\Modules\Invoicing\BalanceInvoices;
use App\Modules\Invoicing\OrderInvoices;
use App\Modules\Returns\ReturnInspection;
use App\Support\Http\ApiProblem;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class Packages
{
    public static function invalid(): ApiProblem
    {
        return new ApiProblem(409, 'INVALID_STATE_TRANSITION', 'Package, packing stage or payment is not eligible.');
    }

    private static function quantity(): ApiProblem
    {
        return new ApiProblem(409, 'QUANTITY_CONFLICT', 'Unavailable package quantity or weight.');
    }

    /** @return array<string,mixed> */
    public static function detail(string $number, ?int $owner = null): array
    {
        $s = DB::table('shipments as s')->join('orders as o', 'o.id', '=', 's.order_id')->leftJoin('customer_profiles as cp', 'cp.user_id', '=', 'o.user_id')
            ->join('warehouses as w', 'w.id', '=', 's.warehouse_id')->where('s.number', $number)->when($owner !== null, fn ($q) => $q->where('o.user_id', $owner))
            ->first(['s.id', 's.number', 'o.number as order_number', 'cp.display_name as customer_name', 'o.selling_method as method', 'o.shipping_at_checkout', 's.status', 's.packing_status', 's.carrier_label', 's.service_code', 's.shipping_amount', 's.tracking_number', 's.shipped_at', 's.created_at', 's.provider', 's.provider_order_no', 's.provider_awb', 's.provider_order_state', 's.warehouse_id', 'w.name as warehouse_name', 's.weight_g']) ?? abort(404);
        if ($owner !== null) {
            unset($s->warehouse_id, $s->warehouse_name, $s->weight_g);
        } else {
            // Staff need to know a manual AWB is a sandbox stand-in, never a provider-issued one.
            $s->provider_sandbox = config('services.komerce.env') !== 'production';
        }
        $id = $s->id;
        unset($s->id);
        $s->shipped_at = $s->shipped_at ? Carbon::parse($s->shipped_at)->toISOString() : null;
        $s->created_at = Carbon::parse($s->created_at)->toISOString();
        $s->items = DB::table('shipment_items as l')->join('order_items as i', 'i.id', '=', 'l.order_item_id')
            ->leftJoin('product_variants as v', 'v.id', '=', 'i.variant_id')->where('l.shipment_id', $id)
            ->get(['l.public_id as id', 'i.public_id as order_item_id', 'l.qty', 'i.product_snapshot as name', 'i.sku_snapshot as sku', DB::raw('coalesce(i.weight_g,v.weight_g) as unit_weight_g')]);
        $s->tracking = DB::table('tracking_events')->where('shipment_id', $id)->where('applied', true)->orderBy('occurred_at')->orderBy('id')->get(['normalized_status as status', 'occurred_at'])->map(fn ($e) => ['status' => $e->status, 'occurred_at' => Carbon::parse($e->occurred_at)->toISOString()]);

        return (array) $s;
    }

    /** @param array<string,mixed> $d */
    public static function plan(array $d, int $actor, bool $lookup = false): string
    {
        $o = DB::table('orders')->where('number', $d['order_number'])->lockForUpdate()->first() ?? abort(404);
        if ($o->status !== 'CONFIRMED') {
            throw self::invalid();
        }
        $warehouse = DB::table('warehouses')->where(['id' => $d['warehouse_id'], 'active' => true])->sharedLock()->first() ?? abort(404);
        $rts = $o->selling_method === 'READY_TO_SHIP';
        $lines = $d['items'];
        $items = DB::table('order_items')->where('order_id', $o->id)->whereIn('public_id', array_column($lines, 'order_item_id'))->orderBy('id')->lockForUpdate()->get()->keyBy('public_id');
        abort_unless($items->count() === count($lines), 404);
        $rows = [];
        $weight = 0;
        foreach ($lines as $line) {
            $i = $items[$line['order_item_id']];
            $qty = (int) $line['qty'];
            if (
                ! $rts && DB::table('procurement_receipt_lines as r')->join('procurement_batch_items as bi', 'bi.id', '=', 'r.batch_item_id')
                    ->where('bi.order_item_id', $i->id)->where('r.warehouse_id', '<>', $warehouse->id)->exists()
            ) {
                throw new ApiProblem(409, 'QUANTITY_CONFLICT', 'Pilih gudang yang menerima barang pesanan ini.');
            }
            $end = min($i->qty - $i->cancelled_qty, $rts ? $i->qty : $i->received_qty);
            if ($rts && ! DB::table('stock_reservations as h')->join('inventory_levels as l', 'l.id', '=', 'h.level_id')->where(['h.order_item_id' => $i->id, 'l.warehouse_id' => $warehouse->id, 'h.status' => 'COMMITTED'])->whereRaw('h.qty-h.shipped_qty-h.released_qty>=?', [$qty])->exists()) {
                throw self::quantity();
            }
            $remaining = $qty;
            $freeRanges = DB::select("WITH available AS (
                    SELECT int8multirange(int8range(0, ?)) - coalesce(range_agg(int8range(l.coverage_start::bigint, l.coverage_start::bigint + l.qty)), '{}'::int8multirange) AS units,
                        ?::int8multirange AS blocked
                    FROM shipment_items l JOIN shipments s ON s.id = l.shipment_id
                    WHERE l.order_item_id = ? AND s.replacement_return_id IS NULL AND s.status <> 'CANCELLED'
                ), choices AS (
                    SELECT unnest(units - blocked) AS span, false AS held FROM available
                    UNION ALL SELECT unnest(units * blocked), true FROM available
                )
                SELECT lower(span) AS start, upper(span) - lower(span) AS length FROM choices
                ORDER BY held, (upper(span) - lower(span) >= ?) DESC, lower(span)",
                [$end, $rts ? '{}' : self::unpaidUnits($i), $i->id, $qty]
            );
            foreach ($freeRanges as $range) {
                $take = min($range->length, $remaining);
                $rows[] = ['order_item_id' => $i->id, 'public_id' => (string) Str::ulid(), 'coverage_start' => $range->start, 'qty' => $take];
                $remaining -= $take;
                if ($remaining === 0) {
                    break;
                }
            }
            if ($remaining > 0) {
                throw self::quantity();
            }
            $unitWeight = $i->weight_g ?? DB::table('product_variants')->where('id', $i->variant_id)->value('weight_g');
            if (! isset($d['measured_weight_g']) && (! $unitWeight || $unitWeight < 1)) {
                throw new ApiProblem(409, 'PACKAGE_WEIGHT_REQUIRED', 'Berat SKU belum tersedia. Lengkapi berat varian atau isi berat paket hasil timbangan.');
            }
            $weight += $qty * (int) $unitWeight;
        }
        $prepaidFreight = $rts || $o->shipping_at_checkout;
        $selected = $prepaidFreight ? DB::table('shipping_quotes as q')->join('checkouts as c', 'c.cart_id', '=', 'q.cart_id')->where('c.id', $o->checkout_id)->whereNotNull('q.used_at')->first(['q.*']) : null;
        $grams = $d['measured_weight_g'] ?? $weight;
        if ($grams < 1 || $grams > 2147483647) {
            throw self::quantity();
        }
        if ($prepaidFreight) {
            if (isset($d['rate_key']) || ! $selected || $selected->service_code_snapshot !== $d['service_code']) {
                throw new ApiProblem(409, 'NO_SHIPPING_RATE', 'Select the service from checkout.');
            }
            $r = DB::table('courier_services')->where('id', $selected->service_id)->firstOrFail(['id as service_id', 'courier_id as carrier_id']);
            $provider = $selected->provider_freight_id
                ? DB::table('provider_freights')->where('id', $selected->provider_freight_id)->value('provider')
                : 'MANUAL';
            $source = ['rate_id' => $selected->rate_id, 'provider_freight_id' => $selected->provider_freight_id, 'provider' => $provider];
            $amount = self::checkoutFreightShare($o->id, $o->shipping_amount, $rows);
        } else {
            $key = $d['rate_key'] ?? null;
            $matches = PackageRates::available($o, $warehouse, $grams, $lookup && $key === null)
                ->where('service_code', strtoupper($d['service_code']))
                ->when(isset($d['service_id']), fn ($c) => $c->where('service_id', $d['service_id']))
                ->when($key !== null, fn ($c) => $c->whereStrict('rate_key', $key));
            if ($matches->count() !== 1) {
                throw $key !== null ? new ApiProblem(409, 'QUOTE_CHANGED', 'Tarif berubah atau kedaluwarsa. Cek layanan kembali.')
                    : new ApiProblem(409, 'NO_SHIPPING_RATE', 'Select an unambiguous eligible service.');
            }
            $r = $matches->first();
            $source = $r->source === 'KOMERCE'
                ? ['provider_freight_id' => $r->id, 'provider' => $r->source]
                : ['rate_id' => $r->id, 'provider' => 'MANUAL'];
            $amount = $r->amount;
        }
        $n = sprintf('SHP-%s-%06d', now()->format('Ymd'), DB::scalar("SELECT nextval('shipment_number_seq')"));
        $s = DB::table('shipments')->insertGetId($source + ['number' => $n, 'order_id' => $o->id, 'warehouse_id' => $warehouse->id, 'weight_g' => $grams, 'service_id' => $r->service_id, 'carrier_id' => $r->carrier_id, 'carrier_label' => $selected->carrier_label_snapshot ?? $r->carrier_label, 'service_code' => $selected->service_code_snapshot ?? $r->service_code, 'shipping_amount' => $amount, 'eta_min_days' => $selected->estimated_days_from ?? $r->eta_min_days, 'eta_max_days' => $selected->estimated_days_to ?? $r->eta_max_days]);
        foreach ($rows as $row) {
            DB::table('shipment_items')->insert(['shipment_id' => $s] + $row);
        }
        self::record($s, 'status', null, 'PENDING', 'ShipmentCreated', $actor);

        return $n;
    }

    /** @param list<array{order_item_id:int,public_id:string,coverage_start:int,qty:int}> $rows */
    private static function checkoutFreightShare(int $order, int $amount, array $rows): int
    {
        $units = DB::table('order_items')->where('order_id', $order)->orderBy('id')->pluck('qty', 'id');
        $count = (int) $units->sum();
        $offset = $share = 0;
        $byItem = collect($rows)->groupBy('order_item_id');
        foreach ($units as $id => $qty) {
            foreach ($byItem->get($id, []) as $line) {
                $start = $offset + $line['coverage_start'];
                $share += intdiv($amount, $count) * $line['qty'] + min($line['qty'], max(0, $amount % $count - $start));
            }
            $offset += $qty;
        }

        return $share;
    }

    /** @return array{0:\stdClass,1:\stdClass} */
    public static function lock(string $number): array
    {
        $o = DB::table('orders')->where('id', DB::table('shipments')->select('order_id')->where('number', $number))->lockForUpdate()->first() ?? abort(404);
        $s = DB::table('shipments')->where('number', $number)->lockForUpdate()->firstOrFail();
        if ($s->status !== 'PENDING' || ($o->status !== 'CONFIRMED' && ! ($s->replacement_return_id && $o->status === 'COMPLETED'))) {
            throw self::invalid();
        }

        return [$o, $s];
    }

    /** @return array<string,mixed> */
    public static function quote(string $order, string $number): array
    {
        [$o, $s] = self::lock($number);
        abort_unless($o->number === $order, 404);
        if ($o->shipping_at_checkout || $o->selling_method === 'READY_TO_SHIP' || $s->shipping_amount === 0 || DB::table('shipping_quotes')->where('shipment_id', $s->id)->whereNotNull('used_at')->exists()) {
            throw self::invalid();
        }
        $q = DB::table('shipping_quotes')->where('shipment_id', $s->id)->whereRaw('expires_at>clock_timestamp()')->first();
        if (! $q) {
            $until = $s->provider_freight_id
                ? Carbon::parse(DB::table('provider_freights')->where(['id' => $s->provider_freight_id, 'provider' => $s->provider])->value('expires_at'))
                : now()->addDay();
            if ($until->isPast()) {
                throw new ApiProblem(409, 'QUOTE_EXPIRED', 'Batalkan dan rencanakan ulang paket untuk tarif terbaru.');
            }
            $ref = (string) Str::ulid();
            $id = DB::table('shipping_quotes')->insertGetId(['public_id' => $ref, 'order_id' => $o->id, 'user_id' => $o->user_id, 'shipment_id' => $s->id, 'service_id' => $s->service_id, 'rate_id' => $s->rate_id, 'provider_freight_id' => $s->provider_freight_id, 'context_hash' => hash('sha256', $number), 'amount' => $s->shipping_amount, 'estimated_days_from' => $s->eta_min_days, 'estimated_days_to' => $s->eta_max_days, 'carrier_label_snapshot' => $s->carrier_label, 'service_code_snapshot' => $s->service_code, 'expires_at' => $until]);
            $q = DB::table('shipping_quotes')->where('id', $id)->firstOrFail();
        }

        return ['id' => $q->public_id, 'carrier_label' => $s->carrier_label, 'service_code' => $s->service_code, 'amount' => $s->shipping_amount, 'expires_at' => Carbon::parse($q->expires_at)->toISOString()];
    }

    /** @param array<string,mixed> $d */
    public static function act(string $number, string $action, array $d, int $actor): string
    {
        [$o, $s] = self::lock($number);
        if (isset($d['order_number']) && $d['order_number'] !== $o->number) {
            abort(404);
        }
        if ($action === 'pack') {
            $next = ['PACK_START' => ['PENDING', 'PACKING'], 'PACK_FINISH' => ['PACKING', 'PACKED'], 'READY_FOR_DISPATCH' => ['PACKED', 'READY_FOR_DISPATCH']][$d['action']];
            if ($s->packing_status !== $next[0]) {
                throw self::invalid();
            }
            DB::table('shipments')->where('id', $s->id)->update(['packing_status' => $next[1]]);
            self::record($s->id, 'packing_status', $next[0], $next[1], 'ShipmentPackingChanged', $actor);

            return $number;
        }
        if ($action === 'cancel') {
            $reason = self::assertCancelable($s, $d['reason_code']);
            DB::table('shipments')->where('id', $s->id)->update(['status' => 'CANCELLED']);
            self::record($s->id, 'status', 'PENDING', 'CANCELLED', 'ShipmentCancelled', $actor, $reason);

            return $number;
        }
        $rts = self::requireDispatchReady($o, $s);
        $tracking = mb_strtoupper(trim($d['tracking_number']));
        if (! $tracking || $s->service_code !== $d['service_code']) {
            throw self::invalid();
        }
        if (
            $s->provider === 'KOMERCE' && $s->provider_order_no !== null
            && (! $s->provider_awb || $tracking !== mb_strtoupper(trim($s->provider_awb)))
        ) {
            throw new ApiProblem(409, 'PROVIDER_AWB_REQUIRED', 'Gunakan AWB yang diterbitkan Komerce setelah penjadwalan pickup untuk mencatat serah terima.');
        }
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?,0))', ["tracking:$s->carrier_id:$tracking"]);
        if (DB::table('shipments')->where(['carrier_id' => $s->carrier_id, 'tracking_number' => $tracking])->exists()) {
            throw self::invalid();
        }
        foreach (DB::table('shipment_items')->where('shipment_id', $s->id)->orderBy('order_item_id')->get() as $l) {
            $i = DB::table('order_items')->where('id', $l->order_item_id)->lockForUpdate()->firstOrFail();
            if ($s->replacement_return_id !== null) {
                if ($rts) {
                    $reason = DB::table('returns')->where('id', $s->replacement_return_id)->value('reason_id');
                    ReturnInspection::stock($s->warehouse_id, $i->variant_id, -$l->qty, $actor, $reason, 'replacement:'.$l->id);
                }

                continue;
            }
            $end = $l->coverage_start + $l->qty;
            if ($end > $i->qty - $i->cancelled_qty || (! $rts && $end > $i->received_qty)) {
                throw self::quantity();
            }
            if ($rts) {
                $hold = DB::table('stock_reservations')->where(['order_item_id' => $i->id, 'status' => 'COMMITTED'])->value('id') ?? throw self::quantity();
                app(StockReservations::class)->ship($o->id, $hold, $l->qty, $l->id);
            }
            DB::table('order_items')->where('id', $i->id)->increment('shipped_qty', $l->qty);
        }
        DB::table('shipments')->where('id', $s->id)->update(['status' => 'PICKED_UP', 'tracking_number' => $tracking, 'shipped_at' => now()]);
        if ($s->provider === 'KOMERCE' && $s->provider_order_no !== null) {
            DB::table('shipments')->where('id', $s->id)->update(['provider_order_state' => 'PICKED_UP']);
        }
        DB::table('tracking_events')->insert(['shipment_id' => $s->id, 'event_key' => 'dispatch', 'normalized_status' => 'PICKED_UP']);
        self::record($s->id, 'status', 'PENDING', 'PICKED_UP', 'ShipmentStatusUpdated', $actor);
        if ($s->replacement_return_id !== null) {
            return $number;
        }
        $state = DB::table('order_items')->where('order_id', $o->id)->whereRaw('shipped_qty<qty-cancelled_qty')->exists() ? 'PARTIALLY_SHIPPED' : 'SHIPPED';
        if ($o->fulfillment_status !== $state) {
            DB::table('orders')->where('id', $o->id)->update(['fulfillment_status' => $state]);
            app(Journal::class)->transition(Subject::Order, $o->id, 'fulfillment_status', $o->fulfillment_status, $state, 'dispatch:'.$number, $actor);
        }

        return $number;
    }

    public static function assertCancelable(object $shipment, string $reasonCode): int
    {
        if ($shipment->provider_order_state === 'CREATING') {
            throw new ApiProblem(409, 'PROVIDER_REQUEST_IN_PROGRESS', 'Permintaan order Komerce sebelumnya masih perlu direkonsiliasi.');
        }
        if (
            DB::scalar("WITH RECURSIVE billed AS (
            SELECT i.id,i.status FROM invoices i JOIN order_charge_consents c ON c.invoice_id=i.id JOIN shipping_quotes q ON q.id=c.quote_id WHERE q.shipment_id=?
            UNION ALL SELECT i.id,i.status FROM invoices i JOIN billed b ON i.replaces_invoice_id=b.id
        ) SELECT EXISTS(SELECT FROM billed WHERE status!='VOID')", [$shipment->id])
        ) {
            throw self::invalid();
        }

        return DB::table('reason_codes')->where(['domain' => 'shipping', 'code' => $reasonCode, 'active' => true])->sharedLock()->value('id') ?? throw self::invalid();
    }

    public static function preflightCancel(string $number, string $reasonCode): ?string
    {
        [$order, $shipment] = self::lock($number);
        self::assertCancelable($shipment, $reasonCode);

        return $shipment->provider === 'KOMERCE' ? $shipment->provider_order_no : null;
    }

    /** Unit ranges blocked by an outstanding fee or a positive, unpaid deposit balance. */
    private static function unpaidUnits(object $item): string
    {
        $fees = [];
        $consents = DB::table('order_charge_consents')->where('order_id', $item->order_id)->whereNull('quote_id')
            ->whereIn('status', ['PROPOSED', 'ACCEPTED'])->whereRaw("lines->0->>'order_item_id' = ?", [$item->public_id])
            ->select('invoice_id')->selectRaw("(lines->0->>'start')::bigint AS start, (lines->0->>'qty')::bigint AS qty")->get();
        foreach ($consents as $consent) {
            if (! $consent->invoice_id || ! in_array(self::currentInvoiceStatus($consent->invoice_id), ['PAID', 'VOID'], true)) {
                $fees[] = sprintf('[%d,%d)', $consent->start, $consent->start + $consent->qty);
            }
        }
        $feeRanges = '{'.implode(',', $fees).'}';
        if ($item->term !== 'DEPOSIT') {
            return $feeRanges;
        }

        // Remainders change the amount due per unit at these boundaries.
        $quantity = (int) $item->qty;
        $deposit = $item->initial_line_amount ?? $item->initial_unit_amount * $quantity;
        $cuts = [0, $quantity, $deposit % $quantity, $item->discount_amount % $quantity, ($item->tax_amount - $item->initial_tax) % $quantity];
        sort($cuts);
        $chargeable = [];
        foreach (array_slice($cuts, 1) as $index => $end) {
            $start = $cuts[$index];
            if (BalanceInvoices::balanceForRange($item, $start, $end) > 0) {
                $chargeable[] = sprintf('[%d,%d)', $start, $end);
            }
        }

        return DB::scalar("SELECT ?::int8multirange + (?::int8multirange - coalesce(
            range_agg(int8range(l.coverage_start::bigint, l.coverage_start::bigint + l.covered_qty)), '{}'::int8multirange))
            FROM invoice_items l JOIN invoices i ON i.id = l.invoice_id
            WHERE l.order_item_id = ? AND i.purpose = 'BALANCE' AND i.status = 'PAID' AND l.coverage_start IS NOT NULL",
            [$feeRanges, '{'.implode(',', $chargeable).'}', $item->id]
        );
    }

    private static function currentInvoiceStatus(int $id): ?string
    {
        return DB::scalar('WITH RECURSIVE chain AS (SELECT id,status FROM invoices WHERE id=? UNION ALL SELECT i.id,i.status FROM invoices i JOIN chain c ON i.replaces_invoice_id=c.id)
            SELECT status FROM chain c WHERE NOT EXISTS (SELECT FROM invoices i WHERE i.replaces_invoice_id=c.id)', [$id]);
    }

    public static function requireDispatchReady(object $order, object $shipment): bool
    {
        if (! app(OrderInvoices::class)->fullyPaid($order)) {
            throw new ApiProblem(409, 'ORDER_NOT_FULLY_PAID', 'Pengiriman baru dapat diproses setelah seluruh tagihan pesanan lunas.');
        }
        $rts = $order->selling_method === 'READY_TO_SHIP';
        if (
            $shipment->packing_status !== 'READY_FOR_DISPATCH' || DB::table('order_transition_holds')->where('order_id', $order->id)
                ->when($shipment->replacement_return_id, fn ($q) => $q->where(fn ($hold) => $hold->where('kind', '!=', 'DISPUTE')
                    ->orWhereNotIn('source_ref', DB::table('returns')->where(['order_id' => $order->id, 'status' => 'ACCEPTED'])->whereIn('resolution', ['REPLACEMENT', 'SHIP_MISSING_ITEM'])->select('number'))))->exists()
            || ! DB::table('invoices')->where(['order_id' => $order->id, 'status' => 'PAID'])->whereIn('purpose', ['FULL_PAYMENT', 'DEPOSIT'])->exists()
        ) {
            throw self::invalid();
        }
        if (! $rts && $shipment->replacement_return_id === null) {
            foreach (DB::table('shipment_items')->where('shipment_id', $shipment->id)->get(['order_item_id', 'coverage_start', 'qty']) as $line) {
                $item = DB::table('order_items')->where('id', $line->order_item_id)->firstOrFail();
                if (
                    DB::scalar('SELECT int8range(?, ?) && ?::int8multirange', [
                        $line->coverage_start,
                        $line->coverage_start + $line->qty,
                        self::unpaidUnits($item),
                    ])
                ) {
                    throw self::invalid();
                }
            }
        }
        if (! $rts && ! $order->shipping_at_checkout && $shipment->shipping_amount > 0) {
            $invoice = DB::table('order_charge_consents as c')->join('shipping_quotes as q', 'q.id', '=', 'c.quote_id')
                ->where(['q.shipment_id' => $shipment->id, 'c.status' => 'ACCEPTED'])->value('c.invoice_id');
            if (! $invoice || self::currentInvoiceStatus($invoice) !== 'PAID') {
                throw self::invalid();
            }
        }

        return $rts;
    }

    private static function record(int $id, string $dim, ?string $from, string $to, string $event, int $actor, ?int $reason = null): void
    {
        app(Journal::class)->transition(Subject::Shipment, $id, $dim, $from, $to, $event.':'.$to, $actor, $reason);
        app(Journal::class)->audit($event, Subject::Shipment, $id, $actor, $from ? ['status' => $from] : null, ['status' => $to]);
        app(Outbox::class)->record($event, 'shipment', $id, ['status' => $to]);
    }
}
