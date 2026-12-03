<?php

namespace Database\Seeders;

use App\Models\User;
use App\Modules\Customers\Addresses\AddressBook;
use App\Modules\Customers\Profiles\CustomerProfiles;
use App\Modules\Foundation\Audit\Journal;
use App\Modules\Foundation\Audit\Subject;
use App\Modules\Invoicing\InvoiceLifecycle;
use App\Modules\Notifications\RecordNotification;
use App\Modules\Orders\ChargeConsents;
use App\Modules\Preorders\CampaignEditor;
use App\Modules\Preorders\CampaignWindow;
use App\Modules\Procurement\BatchLifecycle;
use App\Modules\Procurement\BatchReceipts;
use App\Modules\Procurement\BatchSources;
use App\Modules\RequestOrders\QuotationData;
use App\Modules\RequestOrders\QuotationDrafts;
use App\Modules\RequestOrders\QuotationLifecycle;
use App\Modules\RequestOrders\RequestCases;
use App\Modules\RequestOrders\RequestSource;
use Database\Seeders\Trial\TrialSales;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/** Local rehearsal: staff and buyer act on the same orders; never contact a carrier or payment gateway. */
final class TrialJourneySeeder extends Seeder
{
    public function run(): void
    {
        abort_unless(app()->environment('local') && DB::selectOne('select current_database() as db')->db === 'snowego', 403);
        $this->call(TrialCheckerSeeder::class);
        $original = config()->getMany(['services.komerce.delivery_key', 'outbox.handlers']);
        try {
            config(['services.komerce.delivery_key' => 'offline-trial-only', 'outbox.handlers' => array_map(
                fn ($handlers) => array_diff($handlers, [RecordNotification::class]), $original['outbox.handlers'])]);
            DB::transaction(function () {
                DB::select("select pg_advisory_xact_lock(hashtextextended('trial-journey-v1',0))");
                if (DB::table('audit_logs')->where('action', 'TrialJourneySeeded')->exists()) {
                    return;
                }
                $buyer = new User;
                $buyer->forceFill(['email' => 'siklus@snowego.test', 'account_type' => User::CUSTOMER,
                    'password_hash' => DatabaseSeeder::DEMO_PASSWORD, 'email_verified_at' => now()])->save();
                app(CustomerProfiles::class)->open($buyer->id, 'Pembeli Latihan Siklus');
                $staff = DB::table('users')->where('email', 'trial-operator@snowgo.invalid')->whereNotNull('disabled_at')->soleValue('id');
                $warehouse = DB::table('warehouses')->where(['is_default' => true, 'code' => 'TRIAL-WH'])->sole();
                $address = app(AddressBook::class)->save($buyer->id, ['recipient' => 'Pembeli Latihan', 'phone' => '+620000000001',
                    'district_code' => DB::table('regions')->where('id', $warehouse->district_id)->soleValue('code'),
                    'line1' => 'Alamat latihan - jangan kirim barang', 'postal_code' => '00000']);
                $sales = new TrialSales($buyer->id, $staff, $address->id, $warehouse->id);
                app(TrialOperationsSeeder::class)->offlineFreight($warehouse->district_id, $staff);
                [$ready, $invoice] = $sales->checkout('TRIAL-LUMI-PC8');
                $sales->pay($invoice); // Packing staff can continue with the checkout service.
                [$completed, $invoice] = $sales->checkout('TRIAL-TOTE');
                $payment = $sales->pay($invoice);
                $shipment = $sales->ship($completed, 'DELIVERED');
                $sales->claim($completed, $shipment);
                $sales->refund($completed, $invoice, $payment);
                $this->preorder($sales, $staff, $buyer->id);
                $this->privateOffer($buyer->id, $staff);
                DB::table('komerce_destinations')->where(['region_id' => $warehouse->district_id, 'destination_id' => '99999999999999999999'])->delete();
                app(Journal::class)->audit('TrialJourneySeeded', Subject::User, $buyer->id, null, after: ['packing_order' => $ready, 'aftersales_order' => $completed]);
            });
        } finally {
            config($original);
        }
    }

    private function preorder(TrialSales $sales, int $staff, int $buyer): void
    {
        $sku = 'TRIAL-AUR-V3-B';
        $slug = 'trial-siklus-preorder';
        $campaign = app(CampaignEditor::class)->save(null, ['slug' => $slug, 'name' => 'Latihan siklus: album Aurora',
            'starts_at' => now()->subHour(), 'ends_at' => now()->addWeek(), 'ready_eta_from' => today(), 'ready_eta_to' => today()->addMonth(),
            'ship_eta_from' => today(), 'ship_eta_to' => today()->addMonth(), 'origin' => 'Korea Selatan', 'transport_mode' => 'AIR',
            'transport_estimate' => '3-4 minggu (simulasi)', 'import_estimate' => 'Rp20.000 per unit (simulasi)', 'payment_scheme' => 'DEPOSIT_ONLY',
            'terms' => 'Latihan lokal. Ongkir dan pajak impor ditagih terpisah.', 'variants' => [['sku' => $sku, 'unit_amount' => 300000,
                'deposit_unit_amount' => 100000, 'min_qty' => 1, 'max_qty' => 2, 'quota' => 5]]], $staff);
        $act = fn ($action) => app(CampaignWindow::class)->act($campaign, $action, $staff, []);
        $act('SCHEDULE');
        $act('OPEN');
        [$number, $invoice] = $sales->checkout($sku, $slug);
        $sales->pay($invoice);
        $act('CLOSE');
        $act('START_PROCUREMENT');
        $order = DB::table('orders')->where(['number' => $number, 'user_id' => $buyer])->sole();
        $item = DB::table('order_items')->where('order_id', $order->id)->soleValue('public_id');
        $batch = app(BatchLifecycle::class)->create(['campaign_number' => $campaign, 'notes' => 'Latihan siklus: penerimaan album untuk pelunasan',
            'supplier_id' => DB::table('suppliers')->where('code', 'TRIAL-AURORA-KR')->soleValue('id'), 'items' => [['order_item_id' => $item, 'qty' => 1]]], $staff);
        foreach (['PURCHASED', 'SELLER_SHIPPED', 'AT_ORIGIN_WAREHOUSE', 'INTERNATIONAL_TRANSIT', 'AT_DESTINATION_WAREHOUSE'] as $stage) {
            app(BatchLifecycle::class)->stage(BatchSources::lockBatch($batch), compact('stage'), $staff);
        }
        app(BatchReceipts::class)->apply(BatchSources::lockBatch($batch), ['items' => [['order_item_id' => $item, 'received_qty' => 1, 'failed_qty' => 0]]], $staff);
        app(BatchLifecycle::class)->close(BatchSources::lockBatch($batch), null, $staff);
        $act('FULFILL');
        InvoiceLifecycle::apply('issue', $number, $staff, ['purpose' => 'BALANCE', 'due_at' => now()->addWeek()->toISOString()]);
        ChargeConsents::propose($order, $staff, ['type' => 'IMPORT_TAX', 'order_item_id' => $item, 'qty' => 1, 'unit_amount' => 20000,
            'description' => 'Pajak impor album (simulasi)', 'expires_at' => now()->addWeek()->toISOString()]);
    }

    private function privateOffer(int $buyer, int $staff): void
    {
        $case = RequestCases::submit($buyer, ['title' => 'Latihan siklus: photobook pribadi', 'description' => 'Penawaran privat untuk dilanjutkan dari akun pembeli.',
            'items' => [['name' => 'Photobook edisi konser', 'qty' => 2]]]);
        RequestCases::review($case, $staff, ['decision' => 'START']);
        $case = RequestSource::lock($case->id);
        $item = DB::table('request_order_items')->where('request_order_id', $case->id)->sole();
        $quote = QuotationDrafts::save($case, null, $staff, ['term' => 'DEPOSIT', 'deposit_amount' => 100000, 'valid_until' => now()->addWeek()->toISOString(),
            'terms' => 'DP untuk dua photobook; biaya kirim akan diajukan terpisah.', 'items' => [['request_item_id' => $item->public_id,
                'label' => $item->name, 'qty' => 2, 'weight_g' => 600, 'unit_amount' => 220000]]]);
        QuotationLifecycle::dispatch($case, QuotationData::locked($case->id, $quote->number), $staff);
    }
}
