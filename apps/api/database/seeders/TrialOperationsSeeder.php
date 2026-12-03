<?php

namespace Database\Seeders;

use App\Models\User;
use App\Modules\Catalog\CatalogEditor;
use App\Modules\Catalog\Resource;
use App\Modules\Content\ContentEntries;
use App\Modules\Customers\Addresses\AddressBook;
use App\Modules\Foundation\Audit\Journal;
use App\Modules\Foundation\Audit\Subject;
use App\Modules\Foundation\Outbox\Outbox;
use App\Modules\Identity\Contracts\CustomerDirectory;
use App\Modules\Inventory\StockLedger;
use App\Modules\Notifications\RecordNotification;
use Database\Seeders\Trial\TrialImage;
use Database\Seeders\Trial\TrialSales;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class TrialOperationsSeeder extends Seeder
{
    public function run(): void
    {
        TrialDataSeeder::guard();
        $original = config()->getMany(['services.komerce.delivery_key', 'outbox.handlers']);
        try {
            // Trial events still render invoice PDFs and publish catalog media, but must never notify real staff.
            config(['services.komerce.delivery_key' => 'offline-trial-only', 'outbox.handlers' => array_map(
                fn ($handlers) => array_diff($handlers, [RecordNotification::class]), $original['outbox.handlers'])]);
            DB::transaction(function () {
                DB::select("select pg_advisory_xact_lock(hashtextextended('trial-operations-v1', 0))");
                if (DB::table('audit_logs')->where('action', 'TrialOperationsSeeded')->exists()) {
                    $this->vendorParcels();

                    return;
                }
                DB::statement('LOCK TABLE orders IN SHARE ROW EXCLUSIVE MODE');
                if (DB::table('orders')->exists()) {
                    throw new RuntimeException('Use an isolated trial database with no existing orders. Operational fixtures affect financial reports.');
                }
                $this->call(TrialDataSeeder::class);
                if (! DB::table('bank_accounts')->where(['code' => TrialMasterDataSeeder::BANK, 'bank_code' => 'BCA', 'active' => true,
                    'account_ref_hash' => hash_hmac('sha256', TrialMasterDataSeeder::TRIAL_ACCOUNT, config('app.key'))])->whereNull('deleted_at')->sharedLock()->first()) {
                    throw new RuntimeException('Missing or conflicting trial bank account. Restore a clean trial snapshot.');
                }
                $buyer = $this->actor('buyer', User::CUSTOMER);
                $staff = $this->actor('operator', User::STAFF);
                $executor = $this->actor('executor', User::STAFF);
                app(CustomerDirectory::class)->open($buyer->id, 'Pelanggan Uji Coba');
                $wh = DB::table('warehouses as w')->join('regions as d', 'd.id', '=', 'w.district_id')
                    ->where(['w.is_default' => true, 'w.active' => true])->sole(['w.id', 'd.id as district_id', 'd.code']);
                $address = app(AddressBook::class)->save($buyer->id, ['district_code' => $wh->code, 'recipient' => 'Pelanggan Trial',
                    'phone' => '080000000000', 'line1' => 'Alamat simulasi, jangan kirim barang', 'postal_code' => '00000']);
                $products = $this->trialProducts($wh->id);
                $this->offlineFreight($wh->district_id, $staff->id);
                $this->merchandise($staff, $products);
                $sales = new TrialSales($buyer->id, $staff->id, $address->id, $wh->id);
                [$order, $invoice] = $sales->checkout('TRIAL-AUR-V1-A');
                $paid = $sales->pay($invoice);
                $sales->claim($order, $sales->ship($order, 'DELIVERED'), resolve: true);
                $sales->refund($order, $invoice, $paid, $executor->id);
                [$order, $invoice] = $sales->checkout('TRIAL-TOTE');
                $sales->pay($invoice);
                $sales->claim($order, $sales->ship($order, 'DELIVERED'));
                [$order, $invoice] = $sales->checkout('TRIAL-TEE-LOGO-XL');
                $paid = $sales->pay($invoice);
                $sales->ship($order, 'FAILED');
                $sales->refund($order, $invoice, $paid);
                [, $invoice] = $sales->checkout('TRIAL-AUR-V2-DG');
                $sales->pay($invoice, pending: true);
                $sales->procurePreorder();
                $sales->procureRequest();
                // Only visible in this seeding transaction; never route live quotes to a synthetic destination.
                DB::table('komerce_destinations')->where(['region_id' => $wh->district_id, 'destination_id' => '99999999999999999999'])->delete();
                $level = DB::table('inventory_levels as l')->join('product_variants as v', 'v.id', '=', 'l.variant_id')
                    ->where(['l.warehouse_id' => $wh->id, 'v.sku' => 'TRIAL-TEE-LOGO-XL'])->sole(['l.id', 'l.available', 'l.reorder_point']);
                if ($level->available > $level->reorder_point) {
                    $count = $level->available - $level->reorder_point;
                    if ($count > 5) {
                        throw new RuntimeException('Trial stock was increased outside the rehearsal. Restore a clean trial snapshot.');
                    }
                    app(StockLedger::class)->adjust(['level_id' => $level->id, 'delta' => -$count,
                        'reason_code' => 'STOCK_COUNT', 'note' => 'Trial: contoh stok menipis'], $staff->id, 'trial-count');
                }
                app(Journal::class)->audit('TrialOperationsSeeded', Subject::User, $buyer->id, null);
                $this->vendorParcels();
            });
        } finally {
            config($original);
        }
    }

    public function offlineFreight(int $district, int $staff): void
    {
        $destination = '99999999999999999999';
        DB::table('komerce_destinations')->insert(['region_id' => $district, 'destination_id' => $destination, 'label' => 'Simulasi offline', 'mapped_by' => $staff]);
        $service = DB::table('courier_services as s')->join('couriers as c', 'c.id', '=', 's.courier_id')
            ->where(['c.code' => TrialMasterDataSeeder::COURIER, 's.code' => 'REG'])->soleValue('s.id');
        $weights = DB::table('product_variants')->where('sku', 'like', 'TRIAL-%')->distinct()->pluck('weight_g')->push(600)->unique();
        foreach ($weights as $grams) {
            $price = 9000 + (int) ceil($grams / 1000) * 2000;
            DB::table('provider_freights')->insert(['provider' => 'KOMERCE', 'quote_id' => 'TRIAL-REG-'.$grams, 'origin_code' => $destination,
                'destination_code' => $destination, 'weight_g' => $grams, 'service_id' => $service, 'price' => $price, 'amount' => $price,
                'handling_fee' => 0, 'eta_min_days' => 1, 'eta_max_days' => 3, 'expires_at' => now()->addHour(),
                'provider_details' => json_encode(['shipping_name' => 'TRIAL', 'shipping_type' => 'REG', 'simulation' => true], JSON_THROW_ON_ERROR)]);
        }
    }

    /** Extend only this rehearsal's PO/RO fixtures, including installations seeded before vendor tracking existed. */
    private function vendorParcels(): void
    {
        if (DB::table('audit_logs')->where('action', 'TrialVendorParcelsSeeded')->exists()) {
            return;
        }
        $buyer = DB::table('users')->where('email', 'trial-buyer@snowgo.invalid')->soleValue('id');
        $actor = DB::table('users')->where('email', 'trial-operator@snowgo.invalid')->soleValue('id');
        $batches = DB::table('procurement_batches as b')->join('procurement_batch_items as bi', 'bi.batch_id', '=', 'b.id')
            ->join('order_items as i', 'i.id', '=', 'bi.order_item_id')->join('orders as o', 'o.id', '=', 'i.order_id')
            ->where('o.user_id', $buyer)->where('b.supplier_ref', 'TRIAL-SUPPLIER')->whereNull('b.supplier_id')
            ->select('b.id', 'b.number', 'b.created_at')->distinct()->get();
        if ($batches->isNotEmpty()) {
            $vendor = DB::table('suppliers')->insertGetId(['code' => 'TRIAL-AURORA-KR', 'name' => 'Aurora Music Korea (Simulasi)', 'country_code' => 'KR']);
            foreach ($batches as $batch) {
                DB::table('procurement_batches')->where('id', $batch->id)->update(['supplier_id' => $vendor]);
                DB::table('procurement_vendor_shipments')->insert([
                    'batch_id' => $batch->id, 'courier_name' => 'Ekspedisi Uji Korea', 'tracking_number' => 'TRIAL-KR-'.$batch->number,
                    'status' => 'AT_WAREHOUSE', 'shipped_on' => substr($batch->created_at, 0, 10), 'created_by' => $actor,
                ]);
            }
        }
        app(Journal::class)->audit('TrialVendorParcelsSeeded', Subject::User, $buyer, null);
    }

    private function actor(string $label, string $type): User
    {
        // An email collision must roll back the simulation, not reuse an operator's existing identity.
        $user = new User;
        $user->forceFill(['email' => "trial-$label@snowgo.invalid", 'account_type' => $type, 'disabled_at' => now()])->save();

        return $user;
    }

    /** @return array<int,string> */
    private function trialProducts(int $warehouse): array
    {
        $products = [];
        foreach (TrialCatalogSeeder::PRODUCTS as $definition) {
            foreach ($definition[7] as $variant) {
                $row = DB::table('product_variants as v')->join('products as p', 'p.id', '=', 'v.product_id')
                    ->where(['v.sku' => $variant[0], 'v.active' => true, 'p.status' => 'PUBLISHED', 'p.slug' => $definition[0]])
                    ->whereNull('p.deleted_at')->whereNull('v.deleted_at')->lockForUpdate()->first(['p.id', 'p.name', 'v.id as variant']);
                $owned = $row && ($variant[5] > 0
                    ? DB::table('inventory_movements as m')->join('inventory_levels as l', 'l.id', '=', 'm.level_id')
                        ->where(['l.warehouse_id' => $warehouse, 'l.variant_id' => $row->variant, 'm.type' => 'INITIAL'])
                        ->whereRaw("m.source_key = 'trial-seed:' || l.id")->exists()
                    : DB::table('preorder_campaign_variants as v')->join('preorder_campaigns as c', 'v.campaign_id', '=', 'c.id')
                        ->where(['v.variant_id' => $row->variant, 'c.slug' => TrialCatalogSeeder::campaignSlug($definition[0]), 'c.status' => 'OPEN'])
                        ->whereRaw('c.starts_at <= clock_timestamp() AND c.ends_at > clock_timestamp()')->exists());
                if (! $owned) {
                    throw new RuntimeException("Missing or conflicting trial fixture: {$variant[0]}. Restore a clean trial snapshot.");
                }
                $products[$row->id] = $row->name;
            }
        }

        return $products;
    }

    /** @param array<int,string> $products */
    private function merchandise(User $actor, array $products): void
    {
        foreach ($products as $product => $name) {
            if (DB::table('product_media')->where('product_id', $product)->exists()) {
                continue;
            }
            $file = TrialImage::create('product', $product, 'catalog_media', $name, $actor->id);
            $media = app(CatalogEditor::class)->save(Resource::ProductMedia, ['product_id' => $product, 'file_id' => $file, 'alt' => $name, 'position' => 0, 'active' => true], null);
            app(Outbox::class)->record('ProductMediaChanged', 'product_media', $media, ['product_id' => $product]);
        }
        if (! DB::table('content_entries')->where('slug', 'trial-belanja')->exists()) {
            ContentEntries::save($actor, null, ['slug' => 'trial-belanja', 'type' => 'FEATURED', 'title' => 'Coba koleksi Snowe GO',
                'body' => '<p>Katalog simulasi. Jangan melakukan transfer atau pengiriman nyata.</p>', 'status' => 'DRAFT']);
        }
    }
}
