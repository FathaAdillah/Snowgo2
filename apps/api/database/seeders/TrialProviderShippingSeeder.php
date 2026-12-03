<?php

namespace Database\Seeders;

use App\Models\User;
use App\Modules\Cart\CustomerCart;
use App\Modules\Checkout\CheckoutPricing;
use App\Modules\Checkout\ConfirmCheckout;
use App\Modules\Customers\Addresses\AddressBook;
use App\Modules\Customers\Profiles\CustomerProfiles;
use App\Modules\Foundation\Audit\Journal;
use App\Modules\Foundation\Audit\Subject;
use App\Modules\Invoicing\InvoiceLifecycle;
use App\Modules\Orders\ChargeConsents;
use App\Modules\Preorders\CampaignEditor;
use App\Modules\Preorders\CampaignWindow;
use App\Modules\Procurement\BatchLifecycle;
use App\Modules\Procurement\BatchReceipts;
use App\Modules\Procurement\BatchSources;
use App\Modules\Shipping\KomerceFreight;
use App\Modules\Shipping\PackageRates;
use App\Modules\Shipping\Packages;
use App\Support\Providers\KomerceClient;
use Database\Seeders\Trial\TrialSales;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Local sandbox rehearsal with provider-calculated freight, not hand-written rates.
 * Leaves two fully paid packages at PENDING packing. Never creates AWBs or pickups.
 */
final class TrialProviderShippingSeeder extends Seeder
{
    private const MARKER = 'TrialProviderShippingSeeded';

    public function run(): void
    {
        abort_unless(app()->environment('local')
            && DB::selectOne('select current_database() as db')->db === 'snowego'
            && config('services.komerce.env') === 'sandbox'
            && config('services.komerce.delivery_base_url') === 'https://api-sandbox.collaborator.komerce.id'
            && config('mail.default') === 'smtp' && config('mail.mailers.smtp.host') === 'mailpit'
            && blank(config('mail.mailers.smtp.url')), 403);
        if (DB::table('audit_logs')->where('action', self::MARKER)->exists()) {
            $this->command?->info('Perjalanan tarif provider sudah ada; progres latihan dipertahankan.');

            return;
        }
        $this->call(TrialJourneySeeder::class);
        $staff = DB::table('users')->where('email', 'trial-operator@snowgo.invalid')->whereNotNull('disabled_at')->soleValue('id');
        $warehouse = DB::table('warehouses as w')->join('regions as r', 'r.id', '=', 'w.district_id')
            ->where(['w.code' => 'TRIAL-WH', 'w.is_default' => true, 'w.active' => true, 'r.code' => '35.78.20'])
            ->sole(['w.*', 'r.code as district_code']);
        if (blank($warehouse->sender_phone) || blank($warehouse->sender_email)) {
            throw new RuntimeException('Lengkapi kontak gudang melalui master gudang sebelum menjalankan latihan ini.');
        }
        $origin = app(KomerceClient::class)->request('delivery', 'GET', '/tariff/api/v1/destination/search', ['keyword' => 'Wiyung']);
        if (($origin['meta']['status'] ?? null) !== 'success') {
            throw new RuntimeException('Pencarian wilayah asal gagal.');
        }
        $originDestination = collect($origin['data'] ?? [])->filter(fn ($row) => is_array($row)
            && ($row['subdistrict_name'] ?? '') === 'BABATAN' && ($row['district_name'] ?? '') === 'WIYUNG'
            && ($row['city_name'] ?? '') === 'SURABAYA')->sole();
        $customerDistrict = DB::table('regions')->where(['code' => '31.71.01', 'kind' => 'DISTRICT'])->soleValue('id');
        // Obtain the actual Shipping Delivery destination; never reuse a Shipping Cost ID.
        $result = app(KomerceClient::class)->request('delivery', 'GET', '/tariff/api/v1/destination/search', ['keyword' => 'Gambir']);
        if (($result['meta']['status'] ?? null) !== 'success') {
            throw new RuntimeException('Pencarian tujuan Shipping Delivery gagal; belum membuat pesanan.');
        }
        $destination = collect($result['data'] ?? [])->filter(fn ($row) => is_array($row)
            && ($row['subdistrict_name'] ?? '') === 'GAMBIR' && ($row['district_name'] ?? '') === 'GAMBIR'
            && ($row['city_name'] ?? '') === 'JAKARTA PUSAT' && ($row['zip_code'] ?? '') === '10110')->sole();
        DB::transaction(function () use ($warehouse, $destination, $originDestination, $customerDistrict, $staff) {
            foreach ([$warehouse->district_id => $originDestination, $customerDistrict => $destination] as $region => $provider) {
                DB::table('regions')->where('id', $region)->lockForUpdate()->firstOrFail();
                $prior = DB::table('komerce_destinations')->where('region_id', $region)->first();
                if ($prior && (string) $prior->destination_id !== (string) $provider['id']) {
                    throw new RuntimeException('Pemetaan wilayah sudah berbeda. Jangan menimpa lokasi pilihan staf dengan fixture.');
                }
                if (! $prior) {
                    DB::table('komerce_destinations')->insert(['region_id' => $region, 'destination_id' => (string) $provider['id'],
                        'label' => $provider['label'], 'mapped_by' => $staff]);
                    app(Journal::class)->audit('KomerceDestinationMapped', Subject::Region, $region, $staff,
                        after: ['destination_id' => (string) $provider['id'], 'label' => $provider['label'], 'source' => 'sandbox-trial']);
                }
            }
        });
        // Fetch quotes outside the transaction, through the same calculator used by checkout.
        foreach (['TRIAL-LUMI-PC8' => 85000, 'TRIAL-AUR-V3-A' => 300000] as $sku => $value) {
            $grams = DB::table('product_variants')->where('sku', $sku)->soleValue('weight_g');
            $offers = KomerceFreight::withLookup(fn (bool $lookup) => KomerceFreight::offers(
                $warehouse->district_id, $customerDistrict, $grams, $lookup, itemValue: $value));
            if ($offers->isEmpty()) {
                throw new RuntimeException("Tidak ada tarif Shipping Delivery untuk $sku. Tidak membuat pesanan dengan tarif buatan.");
            }
        }
        DB::transaction(function () use ($staff, $warehouse) {
            DB::select("select pg_advisory_xact_lock(hashtextextended('trial-provider-shipping-v1',0))");
            if (DB::table('audit_logs')->where('action', self::MARKER)->exists()) {
                return;
            }
            // Collision fails and rolls back: never adopt/reset an existing person's account.
            $buyer = new User;
            $buyer->forceFill(['email' => 'pengiriman@snowego.test', 'account_type' => User::CUSTOMER,
                'password_hash' => DatabaseSeeder::DEMO_PASSWORD, 'email_verified_at' => now()])->save();
            app(CustomerProfiles::class)->open($buyer->id, 'Pembeli Simulasi Pengiriman');
            $address = app(AddressBook::class)->save($buyer->id, ['recipient' => 'Penerima Simulasi Sandbox',
                'phone' => '+628000000002', 'district_code' => '31.71.01',
                'line1' => 'Alamat latihan Gambir - bukan alamat pengiriman nyata', 'postal_code' => '10110']);
            $sales = new TrialSales($buyer->id, $staff, $address->id, $warehouse->id);

            $rts = $this->checkout($buyer->id, $address->id, 'TRIAL-LUMI-PC8');
            $sales->pay($rts['invoice_numbers'][0]);
            $rtsOrder = DB::table('orders')->where('number', $rts['order_numbers'][0])->sole();
            $selected = DB::table('shipping_quotes as q')->join('checkouts as c', 'c.cart_id', '=', 'q.cart_id')
                ->where('c.id', $rtsOrder->checkout_id)->whereNotNull('q.used_at')->sole(['q.service_id', 'q.service_code_snapshot']);
            $rtsPackage = $this->package($rtsOrder, $warehouse, $staff, $selected->service_id, $selected->service_code_snapshot);
            [$poOrder, $poPackage] = $this->preorder($buyer->id, $address->id, $warehouse, $staff, $sales);
            app(Journal::class)->audit(self::MARKER, Subject::User, $buyer->id, null,
                after: ['rts_order' => $rtsOrder->number, 'rts_package' => $rtsPackage, 'po_order' => $poOrder,
                    'po_package' => $poPackage, 'freight_source' => 'Shipping Delivery sandbox', 'import_amount' => 20000]);
            $this->command?->info("RTS: {$rtsOrder->number} / $rtsPackage; PO: $poOrder / $poPackage. Semua tagihan lunas; paket belum dipacking.");
        });
    }

    /** @return array{order_numbers:list<string>,invoice_numbers:list<string>} */
    private function checkout(int $buyer, string $address, string $sku, ?string $campaign = null): array
    {
        $cart = app(CustomerCart::class)->set($buyer, ['cart_version' => 0, 'sku' => $sku, 'qty' => 1,
            'term' => $campaign ? 'DEPOSIT' : 'FULL', 'campaign_slug' => $campaign]);
        $data = ['cart_version' => $cart['version'], 'address_id' => $address, 'notes' => 'Latihan sandbox: tarif provider, pembayaran manual simulasi. Bukan pesanan nyata.'];
        $pricing = app(CheckoutPricing::class);
        $preview = $pricing->preview($buyer, $data);
        if (! $campaign) {
            $options = collect($preview['shipping_quotes']);
            $quote = $options->first(fn ($row) => $row['carrier_label'] === 'JNE' && $row['service_code'] === 'REG') ?? $options->firstOrFail();
            $data['shipping_quote_id'] = $quote['id'];
            $preview = $pricing->preview($buyer, $data);
        }

        return app(ConfirmCheckout::class)->submit($buyer, $data + ['quote_hash' => $preview['quote_hash']]);
    }

    private function package(object $order, object $warehouse, int $staff, int $service, string $code, ?string $rateKey = null): string
    {
        $item = DB::table('order_items')->where('order_id', $order->id)->sole();

        return Packages::plan(['order_number' => $order->number, 'warehouse_id' => $warehouse->id, 'service_id' => $service,
            'service_code' => $code, 'items' => [['order_item_id' => $item->public_id, 'qty' => $item->qty]]]
            + ($rateKey === null ? [] : ['rate_key' => $rateKey]), $staff);
    }

    /** @return array{string,string} */
    private function preorder(int $buyer, string $address, object $warehouse, int $staff, TrialSales $sales): array
    {
        $slug = 'trial-po-siap-kirim-provider';
        $campaign = app(CampaignEditor::class)->save(null, ['slug' => $slug, 'name' => 'Latihan PO: album lunas sampai ongkir',
            'starts_at' => now()->subHour(), 'ends_at' => now()->addWeek(), 'ready_eta_from' => today(), 'ready_eta_to' => today()->addWeek(),
            'ship_eta_from' => today(), 'ship_eta_to' => today()->addWeek(), 'origin' => 'Korea Selatan', 'transport_mode' => 'AIR',
            'transport_estimate' => '3-4 minggu (simulasi)', 'import_estimate' => 'Rp20.000 per unit (simulasi)',
            'payment_scheme' => 'DEPOSIT_ONLY', 'terms' => 'DP, pelunasan, pajak impor dan ongkir lokal memiliki tagihan terpisah.',
            'variants' => [['sku' => 'TRIAL-AUR-V3-A', 'unit_amount' => 300000, 'deposit_unit_amount' => 100000,
                'min_qty' => 1, 'max_qty' => 1, 'quota' => 1]]], $staff);
        $act = fn ($action) => app(CampaignWindow::class)->act($campaign, $action, $staff, []);
        $act('SCHEDULE');
        $act('OPEN');
        $sale = $this->checkout($buyer, $address, 'TRIAL-AUR-V3-A', $slug);
        $number = $sale['order_numbers'][0];
        $sales->pay($sale['invoice_numbers'][0]);
        $act('CLOSE');
        $act('START_PROCUREMENT');
        $order = DB::table('orders')->where('number', $number)->sole();
        $item = DB::table('order_items')->where('order_id', $order->id)->sole();
        $batch = app(BatchLifecycle::class)->create(['campaign_number' => $campaign, 'supplier_ref' => 'TRIAL-PROVIDER-PO',
            'supplier_id' => DB::table('suppliers')->where('code', 'TRIAL-AURORA-KR')->soleValue('id'),
            'items' => [['order_item_id' => $item->public_id, 'qty' => 1]]], $staff);
        foreach (['PURCHASED', 'SELLER_SHIPPED', 'AT_ORIGIN_WAREHOUSE', 'INTERNATIONAL_TRANSIT', 'AT_DESTINATION_WAREHOUSE'] as $stage) {
            app(BatchLifecycle::class)->stage(BatchSources::lockBatch($batch), compact('stage'), $staff);
        }
        app(BatchReceipts::class)->apply(BatchSources::lockBatch($batch), ['warehouse_id' => $warehouse->id,
            'items' => [['order_item_id' => $item->public_id, 'received_qty' => 1, 'failed_qty' => 0]]], $staff);
        app(BatchLifecycle::class)->close(BatchSources::lockBatch($batch), null, $staff);
        $act('FULFILL');
        $sales->pay(InvoiceLifecycle::apply('issue', $number, $staff, ['purpose' => 'BALANCE', 'due_at' => now()->addWeek()->toISOString()]));
        $import = ChargeConsents::propose($order, $staff, ['type' => 'IMPORT_TAX', 'order_item_id' => $item->public_id,
            'qty' => 1, 'unit_amount' => 20000, 'description' => 'Pajak impor album - nominal simulasi',
            'expires_at' => now()->addWeek()->toISOString()]);
        $this->acceptAndPay($order, $import, $buyer, $sales);
        $rates = PackageRates::available($order, $warehouse, $item->weight_g, false);
        $rate = $rates->first(fn ($r) => $r->carrier_label === 'JNE' && $r->service_code === 'REG') ?? $rates->firstOrFail();
        $shipment = $this->package($order, $warehouse, $staff, $rate->service_id, $rate->service_code, $rate->rate_key);
        $quote = Packages::quote($number, $shipment);
        $shipping = ChargeConsents::propose($order, $staff, ['type' => 'DOMESTIC_SHIPPING',
            'quote_id' => $quote['id'], 'expires_at' => $quote['expires_at']]);
        $this->acceptAndPay($order, $shipping, $buyer, $sales);

        return [$number, $shipment];
    }

    private function acceptAndPay(object $order, string $consent, int $buyer, TrialSales $sales): void
    {
        ChargeConsents::decide($order, $consent, $buyer, 'ACCEPT');
        $sales->pay(DB::table('invoices')->where(['order_id' => $order->id, 'source_ref' => 'consent:'.$consent])->soleValue('number'));
    }
}
