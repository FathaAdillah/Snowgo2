<?php

namespace Database\Seeders\Trial;

use App\Modules\Cart\CustomerCart;
use App\Modules\Checkout\CheckoutPricing;
use App\Modules\Checkout\ConfirmCheckout;
use App\Modules\Invoicing\InvoiceLifecycle;
use App\Modules\Orders\ChargeConsents;
use App\Modules\Orders\OrderLifecycle;
use App\Modules\Payments\PaymentFlow;
use App\Modules\Payments\Reconciliations;
use App\Modules\Payments\Settlement;
use App\Modules\Preorders\CampaignEditor;
use App\Modules\Preorders\CampaignWindow;
use App\Modules\Procurement\BatchLifecycle;
use App\Modules\Procurement\BatchReceipts;
use App\Modules\Procurement\BatchSources;
use App\Modules\Refunds\RefundExecution;
use App\Modules\Refunds\Refunds;
use App\Modules\RequestOrders\QuotationData;
use App\Modules\RequestOrders\QuotationDrafts;
use App\Modules\RequestOrders\QuotationLifecycle;
use App\Modules\RequestOrders\RequestCases;
use App\Modules\RequestOrders\RequestSource;
use App\Modules\Returns\ReturnClaims;
use App\Modules\Returns\ReturnInspection;
use App\Modules\Returns\ReturnResolution;
use App\Modules\Shipping\Packages;
use App\Modules\Shipping\Tracking;
use Database\Seeders\TrialMasterDataSeeder;
use Illuminate\Support\Facades\DB;

final readonly class TrialSales
{
    public function __construct(private int $buyer, private int $staff, private string $address, private int $warehouse) {}

    /** @return array{string,string} */
    public function checkout(string $sku, ?string $campaign = null): array
    {
        $cart = app(CustomerCart::class)->set($this->buyer, ['cart_version' => 0, 'sku' => $sku, 'qty' => 1,
            'term' => $campaign ? 'DEPOSIT' : 'FULL', 'campaign_slug' => $campaign]);
        $data = ['cart_version' => $cart['version'], 'address_id' => $this->address, 'notes' => 'Simulasi operasional — bukan pesanan nyata.'];
        $pricing = app(CheckoutPricing::class);
        $preview = $pricing->preview($this->buyer, $data);
        if (! $campaign) {
            $carrier = DB::table('couriers')->where('code', TrialMasterDataSeeder::COURIER)->value('name');
            /** @var list<array{id:string,carrier_label:string,service_code:string}> $options */
            $options = $preview['shipping_quotes'];
            $quote = collect($options)->where('carrier_label', $carrier)->where('service_code', 'REG')->firstOrFail();
            $data['shipping_quote_id'] = $quote['id'];
            $preview = $pricing->preview($this->buyer, $data);
        }
        $result = app(ConfirmCheckout::class)->submit($this->buyer, $data + ['quote_hash' => $preview['quote_hash']]);

        return [$result['order_numbers'][0], $result['invoice_numbers'][0]];
    }

    public function pay(string $invoice, bool $pending = false): string
    {
        $number = PaymentFlow::create($this->buyer, [$invoice], TrialMasterDataSeeder::BANK);
        $p = DB::table('payments')->where('number', $number)->sole();
        $proof = TrialImage::create('payment', $p->id, 'payment_proof', 'SIMULASI - BUKAN BUKTI TRANSFER', $this->buyer);
        PaymentFlow::submit($number, $this->buyer, $proof);
        if ($pending) {
            Reconciliations::open($number, $this->staff, ['reason_code' => 'AMOUNT_MISMATCH', 'bank_tx_ref' => 'TRIAL-SELISIH-'.$number, 'received_amount' => $p->amount - 1]);
        } else {
            PaymentFlow::claim($number, $this->staff, 'CLAIM');
            Settlement::capture($number, $this->staff, 'TRIAL-'.$number, $p->amount);
        }

        return $number;
    }

    public function ship(string $order, string $status): string
    {
        $item = $this->item($order);
        $service = DB::table('courier_services as s')->join('couriers as c', 'c.id', '=', 's.courier_id')
            ->where(['c.code' => TrialMasterDataSeeder::COURIER, 's.code' => 'REG'])->soleValue('s.id');
        $shipment = Packages::plan(['order_number' => $order, 'service_code' => 'REG', 'service_id' => $service, 'warehouse_id' => $this->warehouse,
            'items' => [['order_item_id' => $item->public_id, 'qty' => $item->qty]]], $this->staff);
        $sale = DB::table('orders')->where('number', $order)->sole();
        if ($sale->selling_method !== 'READY_TO_SHIP') {
            $quote = Packages::quote($order, $shipment);
            $consent = ChargeConsents::propose($sale, $this->staff, ['type' => 'DOMESTIC_SHIPPING', 'expires_at' => $quote['expires_at'], 'quote_id' => $quote['id']]);
            ChargeConsents::decide($sale, $consent, $this->buyer, 'ACCEPT');
            $this->pay(DB::table('invoices')->where(['order_id' => $sale->id, 'source_ref' => 'consent:'.$consent])->soleValue('number'));
        }
        foreach (['PACK_START', 'PACK_FINISH', 'READY_FOR_DISPATCH'] as $action) {
            Packages::act($shipment, 'pack', compact('action'), $this->staff);
        }
        Packages::act($shipment, 'dispatch', ['service_code' => 'REG', 'tracking_number' => 'TRIAL-'.$shipment], $this->staff);
        app(Tracking::class)->append($shipment, 'trial-'.$status, $status, now(), $this->staff, providerStatus: 'TRIAL-'.$status);
        if ($status === 'DELIVERED') {
            app(OrderLifecycle::class)->apply($order, $this->buyer, $this->buyer, 'COMPLETE', []);
        }

        return $shipment;
    }

    public function claim(string $order, string $shipment, bool $resolve = false): void
    {
        $item = Packages::detail($shipment)['items'][0]->id;
        $number = ReturnClaims::open($this->buyer, ['order_number' => $order, 'shipment_number' => $shipment, 'reason_code' => 'WRONG_ITEM',
            'items' => [['shipment_item_id' => $item, 'qty' => 1]]], $this->buyer);
        $case = fn () => ReturnClaims::lock($number);
        foreach (['ITEM SIMULASI', 'LABEL SIMULASI'] as $label) {
            TrialImage::create('return', $case()->id, 'return_evidence', $label, $this->buyer);
        }
        if (! $resolve) {
            return;
        }
        foreach (['START', 'APPROVE', 'GIVE_INSTRUCTIONS'] as $decision) {
            ReturnClaims::review($case(), $this->staff, ['decision' => $decision, 'instructions' => 'Simulasi saja; jangan kirim paket nyata.']);
        }
        ReturnClaims::change($case(), 'IN_TRANSIT', $this->buyer, 'ReturnDispatched', ['customer_tracking_number' => 'TRIAL-'.$number]);
        ReturnClaims::change($case(), 'RECEIVED', $this->staff, 'ReturnReceived', ['received_at' => now()]);
        ReturnInspection::apply($case(), $this->staff, ['result' => 'ACCEPT', 'note' => 'Simulasi inspeksi', 'items' => [
            ['shipment_item_id' => $item, 'accepted_qty' => 1, 'disposition' => 'DAMAGE'],
        ]]);
        foreach ([false, true] as $done) {
            ReturnResolution::apply($case(), $this->staff, ['resolution' => 'REPAIR', 'work_completed' => $done, 'note' => 'Simulasi perbaikan']);
        }
    }

    public function refund(string $order, string $invoice, string $payment, ?int $executor = null): void
    {
        $amount = 5000;
        $number = Refunds::request($this->buyer, ['order_number' => $order, 'kind' => 'PARTIAL', 'requested_amount' => $amount,
            'reason_code' => 'OVERPAYMENT', 'note' => 'Simulasi koreksi pembayaran'], $this->buyer);
        if ($executor !== null) {
            foreach (['START', 'APPROVE'] as $decision) {
                Refunds::review(Refunds::locked($number), $this->staff, ['decision' => $decision, 'approved_amount' => $amount, 'note' => 'Simulasi']);
            }
            RefundExecution::attempt(Refunds::locked($number), $executor, ['action' => 'START', 'bank_checked' => true]);
            $r = Refunds::locked($number);
            $proof = TrialImage::create('refund', $r->id, 'refund_transfer_proof', 'SIMULASI - REFUND', $executor);
            RefundExecution::transfer($r, $executor, ['transfer_ref' => 'TRIAL-'.$number, 'transferred_at' => now()->toISOString(), 'proof_file_id' => $proof,
                'allocations' => [['invoice_number' => $invoice, 'payment_number' => $payment, 'amount' => $amount]]]);
        }
    }

    public function procureRequest(bool $awaitChecker = false, bool $atWarehouse = false): void
    {
        $qty = $atWarehouse ? 5 : ($awaitChecker ? 2 : 1);
        $case = RequestCases::submit($this->buyer, ['title' => $awaitChecker ? "Latihan checker: $qty photobook" : 'Trial: photobook impor', 'description' => 'Contoh permintaan dan pengadaan.',
            'items' => [['name' => 'Photobook edisi kolektor', 'qty' => $qty]]]);
        RequestCases::review($case, $this->staff, ['decision' => 'START']);
        $review = RequestSource::lock($case->id);
        $item = DB::table('request_order_items')->where('request_order_id', $case->id)->sole();
        $draft = QuotationDrafts::save($review, null, $this->staff, ['valid_until' => now()->addDays(7)->toISOString(), 'term' => 'FULL',
            'terms' => 'Trial, harga barang saja.', 'items' => [['request_item_id' => $item->public_id, 'label' => $item->name, 'qty' => $qty, 'weight_g' => 600, 'unit_amount' => 260000]]]);
        QuotationLifecycle::dispatch($review, QuotationData::locked($case->id, $draft->number), $this->staff);
        $sale = QuotationLifecycle::decide(RequestSource::lock($case->id), QuotationData::locked($case->id, $draft->number), $this->buyer, ['decision' => 'ACCEPT', 'address_id' => $this->address]);
        $this->pay($sale['invoice_number']);
        if ($awaitChecker) {
            $number = app(BatchLifecycle::class)->create(['request_number' => $case->number,
                'supplier_id' => DB::table('suppliers')->where('code', 'TRIAL-AURORA-KR')->soleValue('id'),
                'notes' => $atWarehouse ? 'Latihan checker: 4 diterima dan 1 gagal final.' : 'Latihan: catat resi, perbarui tahap, lalu periksa dua barang di gudang.',
                'items' => [['order_item_id' => $this->item($sale['order_number'])->public_id, 'qty' => $qty]]], $this->staff);
            if ($atWarehouse) {
                foreach (['PURCHASED', 'SELLER_SHIPPED', 'AT_ORIGIN_WAREHOUSE', 'AT_DESTINATION_WAREHOUSE'] as $stage) {
                    app(BatchLifecycle::class)->stage(BatchSources::lockBatch($number), compact('stage'), $this->staff);
                }
            }

            return;
        }
        $this->receive($sale['order_number'], ['request_number' => $case->number]);
        $this->ship($sale['order_number'], 'DELIVERED');
    }

    public function procurePreorder(): void
    {
        $slug = 'trial-preorder-selesai';
        $sku = 'TRIAL-AUR-V3-A';
        $number = app(CampaignEditor::class)->save(null, ['name' => 'Trial: preorder selesai', 'slug' => $slug,
            'starts_at' => now()->subDay(), 'ends_at' => now()->addDay(), 'ready_eta_from' => today(), 'ready_eta_to' => today(),
            'ship_eta_from' => today(), 'ship_eta_to' => today()->addDay(), 'origin' => 'Trial', 'transport_mode' => 'AIR',
            'payment_scheme' => 'DEPOSIT_ONLY', 'terms' => 'Simulasi DP dan pelunasan, tanpa transfer nyata.',
            'variants' => [['sku' => $sku, 'unit_amount' => 325000, 'deposit_unit_amount' => 75000, 'min_qty' => 1, 'max_qty' => 1, 'quota' => 1]]], $this->staff);
        $act = fn ($action) => app(CampaignWindow::class)->act($number, $action, $this->staff, []);
        $act('SCHEDULE');
        $act('OPEN');
        [$order, $deposit] = $this->checkout($sku, $slug);
        $this->pay($deposit);
        $act('CLOSE');
        $act('START_PROCUREMENT');
        $this->receive($order, ['campaign_number' => $number]);
        $act('FULFILL');
        $this->pay(InvoiceLifecycle::apply('issue', $order, $this->staff, ['purpose' => 'BALANCE', 'due_at' => now()->addDay()->toISOString()]));
        $this->ship($order, 'DELIVERED');
        $act('COMPLETE');
    }

    /** @param array{campaign_number:string}|array{request_number:string} $source */
    private function receive(string $order, array $source): void
    {
        $batches = app(BatchLifecycle::class);
        $item = $this->item($order)->public_id;
        $batch = $batches->create($source + ['supplier_ref' => 'TRIAL-SUPPLIER', 'items' => [['order_item_id' => $item, 'qty' => 1]]], $this->staff);
        foreach (['PURCHASED', 'SELLER_SHIPPED', 'AT_ORIGIN_WAREHOUSE', 'INTERNATIONAL_TRANSIT', 'AT_DESTINATION_WAREHOUSE'] as $stage) {
            $batches->stage(BatchSources::lockBatch($batch), compact('stage'), $this->staff);
        }
        app(BatchReceipts::class)->apply(BatchSources::lockBatch($batch), ['items' => [['order_item_id' => $item,
            'received_qty' => 1, 'failed_qty' => 0]]], $this->staff);
        $batches->close(BatchSources::lockBatch($batch), null, $this->staff);
    }

    private function item(string $order): object
    {
        return DB::table('order_items as i')->join('orders as o', 'o.id', '=', 'i.order_id')->where('o.number', $order)->sole(['i.public_id', 'i.qty']);
    }
}
