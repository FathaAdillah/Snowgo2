<?php

namespace Database\Seeders;

use App\Modules\Catalog\ProductDirectory;
use App\Modules\Foundation\Audit\Journal;
use App\Modules\Foundation\Audit\Subject;
use App\Modules\Foundation\Outbox\Outbox;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class TrialCatalogSeeder extends Seeder
{
    public const CAMPAIGN = 'trial-preorder';

    /** Variant rows: SKU, name, attribute values, RTS price (null = preorder only), weight in grams, opening stock, campaign price, deposit. */
    public const PRODUCTS = [
        ['aurora-album-vol-1', 'Aurora - Album Vol. 1', 'aurora-records', ['album'], ['rilisan-baru'], ['official'], 'Album fisik berisi CD, photobook 80 halaman, dan satu photocard acak.', [
            ['TRIAL-AUR-V1-A', 'Versi A', ['version' => 'A'], 285000, 600, 25],
            ['TRIAL-AUR-V1-B', 'Versi B', ['version' => 'B'], 285000, 600, 20],
        ]],
        ['aurora-album-vol-2-digipack', 'Aurora - Album Vol. 2 (Digipack)', 'aurora-records', ['album'], ['terlaris'], ['official'], 'Rilisan digipack ringkas dengan lirik dan satu photocard.', [
            ['TRIAL-AUR-V2-DG', 'Digipack', ['version' => 'DIGIPACK'], 199000, 300, 30],
        ]],
        ['lumi-official-lightstick-v2', 'Lumi Official Lightstick v2', 'lumi-goods', ['lightstick'], ['terlaris'], ['official', 'edisi-terbatas'], 'Lightstick resmi dengan mode Bluetooth, tali, dan baterai AAA.', [
            ['TRIAL-LUMI-LS2-BLK', 'Hitam', ['color' => 'BLACK'], 750000, 900, 10],
            ['TRIAL-LUMI-LS2-WHT', 'Putih', ['color' => 'WHITE'], 750000, 900, 8],
        ]],
        ['lumi-photocard-set', 'Lumi Photocard Set (8 pcs)', 'lumi-goods', ['photocard'], ['rilisan-baru'], ['hadiah'], 'Delapan photocard glossy dalam sleeve pelindung.', [
            ['TRIAL-LUMI-PC8', 'Set 8 pcs', [], 85000, 100, 50, 'set'],
        ]],
        ['kaos-snowgo-logo', 'Kaos Snowgo Logo', 'snowgo-originals', ['kaos'], ['rilisan-baru'], [], 'Kaos katun combed 24s dengan sablon logo Snowgo.', [
            ['TRIAL-TEE-LOGO-S', 'S', ['size' => 'S'], 150000, 250, 15],
            ['TRIAL-TEE-LOGO-M', 'M', ['size' => 'M'], 150000, 250, 15],
            ['TRIAL-TEE-LOGO-L', 'L', ['size' => 'L'], 150000, 260, 12],
            ['TRIAL-TEE-LOGO-XL', 'XL', ['size' => 'XL'], 160000, 280, 6],
        ]],
        ['tote-bag-snowgo', 'Tote Bag Snowgo', 'snowgo-originals', ['merchandise'], ['terlaris'], ['hadiah'], 'Tote bag kanvas tebal dengan kantong dalam.', [
            ['TRIAL-TOTE', 'Standar', [], 95000, 350, 40],
        ]],
        ['aurora-album-vol-3-preorder', 'Aurora - Album Vol. 3 (Preorder)', 'aurora-records', ['album'], ['rilisan-baru'], ['official', 'edisi-terbatas'], 'Album terbaru Aurora. Dikirim setelah barang tiba dari Korea.', [
            ['TRIAL-AUR-V3-A', 'Versi A', ['version' => 'A'], null, 650, 0, 'pcs', 299000, 100000],
            ['TRIAL-AUR-V3-B', 'Versi B', ['version' => 'B'], null, 650, 0, 'pcs', 299000, 100000],
        ]],
        ['aurora-season-greeting-2027', "Aurora Season's Greeting 2027 (Preorder)", 'aurora-records', ['merchandise'], [], ['edisi-terbatas'], 'Kalender meja, diary, dan sticker set edisi 2027.', [
            ['TRIAL-AUR-SG27', 'Standar', [], null, 1200, 0, 'set', 450000, 150000],
        ]],
    ];

    public function run(): void
    {
        TrialDataSeeder::guard();
        DB::transaction(function () {
            $warehouse = $this->warehouse();
            foreach (self::PRODUCTS as [$slug, $name, $brand, $categories, $collections, $tags, $description, $variants]) {
                $campaign = [];
                if (DB::table('products')->where('slug', $slug)->exists() || DB::table('product_variants')->whereIn('sku', array_column($variants, 0))->exists()) {
                    continue;
                }
                $product = DB::table('products')->insertGetId(['slug' => $slug, 'name' => $name, 'description' => $description, 'status' => 'PUBLISHED',
                    'published_at' => now(), 'brand_id' => $this->id('brands', 'slug', $brand), 'tax_class_id' => ProductDirectory::activeTaxClasses()->where('code', 'PPN11')->value('id'),
                    'authenticity' => 'OFFICIAL', 'seo_description' => $description]);
                foreach (['categories' => [$categories, 'category_id'], 'collections' => [$collections, 'collection_id'], 'tags' => [$tags, 'tag_id']] as $table => [$slugs, $fk]) {
                    DB::table("product_$table")->insert(array_map(fn ($s) => ['product_id' => $product, $fk => $this->id($table, 'slug', $s)], $slugs));
                }
                foreach ($variants as $variant) {
                    [$sku, $label, $options, $price, $grams, $stock] = $variant;
                    $values = DB::table('attribute_values as v')->join('attributes as a', 'a.id', '=', 'v.attribute_id')
                        ->where(function ($q) use ($options) {
                            foreach ($options as $attribute => $code) {
                                $q->orWhere(fn ($w) => $w->where('a.code', $attribute)->where('v.code', $code));
                            }
                        })->when($options === [], fn ($q) => $q->whereRaw('false'))->orderBy('v.id')->get(['v.id', 'v.attribute_id']);
                    $id = DB::table('product_variants')->insertGetId(['product_id' => $product, 'unit_id' => $this->id('units', 'code', $variant[6] ?? 'pcs'),
                        'sku' => $sku, 'name' => $label, 'weight_g' => $grams, 'rts_enabled' => $price !== null, 'rts_price_amount' => $price,
                        'option_key' => $values->isEmpty() ? 'default' : hash('sha256', $values->pluck('id')->implode(','))]);
                    DB::table('variant_attribute_values')->insert($values->map(fn ($v) => ['variant_id' => $id, 'attribute_id' => $v->attribute_id, 'value_id' => $v->id])->all());
                    if ($stock > 0) {
                        $this->openingStock($warehouse, $id, $stock);
                    }
                    if (isset($variant[7])) {
                        $campaign[] = ['variant_id' => $id, 'unit_amount' => $variant[7], 'deposit_unit_amount' => $variant[8], 'quota' => 100, 'max_qty' => 5];
                    }
                }
                $this->campaign($campaign, self::campaignSlug($slug), $name);
            }
            $this->rates($warehouse);
        });
    }

    public static function campaignSlug(string $product): string
    {
        return $product === 'aurora-album-vol-3-preorder' ? self::CAMPAIGN : 'trial-po-'.$product;
    }

    private function warehouse(): object
    {
        $warehouse = DB::table('warehouses')->where(['is_default' => true, 'active' => true])->first();
        if ($warehouse) {
            return $warehouse;
        }
        $district = DB::table('regions')->where(['kind' => 'DISTRICT', 'active' => true])->orderByRaw("code <> '31.71.01'")->orderBy('code')->value('id')
            ?? throw new RuntimeException('No active district. Run geography:sync-wilayah first.');
        $row = ['code' => 'TRIAL-WH', 'name' => 'Gudang Uji Coba', 'district_id' => $district, 'address' => 'Alamat gudang uji coba, ubah di admin', 'is_default' => true];
        $id = DB::table('warehouses')->insertGetId($row);
        app(Journal::class)->audit('WarehouseChanged', Subject::Warehouse, $id, null, null, $row);
        app(Outbox::class)->record('WarehouseChanged', 'warehouse', $id, []);

        return DB::table('warehouses')->where('id', $id)->first();
    }

    private function openingStock(object $warehouse, int $variant, int $qty): void
    {
        $level = DB::table('inventory_levels')->insertGetId(['warehouse_id' => $warehouse->id, 'variant_id' => $variant]);
        $movement = DB::table('inventory_movements')->insertGetId(['level_id' => $level, 'type' => 'INITIAL', 'on_hand_delta' => $qty,
            'reason_id' => $this->id('reason_codes', 'code', 'INITIAL', ['domain' => 'inventory']), 'reason_code' => 'INITIAL',
            'source_key' => "trial-seed:$level", 'note' => 'Stok awal data uji coba']);
        app(Journal::class)->audit('StockReceived', Subject::Inventory, $level, null, ['quantity' => 0], ['quantity' => $qty]);
        app(Outbox::class)->record('StockReceived', 'inventory', $level, ['movement_id' => $movement, 'delta' => $qty]);
    }

    /** @param list<array<string,int>> $variants */
    private function campaign(array $variants, string $slug, string $name): void
    {
        if ($variants === [] || DB::table('preorder_campaigns')->where('slug', $slug)->exists()) {
            return;
        }
        $campaign = DB::table('preorder_campaigns')->insertGetId(['slug' => $slug, 'name' => 'Preorder: '.$name,
            'number' => sprintf('PO-%s-%06d', now()->format('Ymd'), DB::scalar("SELECT nextval('preorder_number_seq')")), 'status' => 'OPEN',
            'starts_at' => now()->subHour(), 'ends_at' => now()->addDays(30), 'ready_eta_from' => today()->addDays(45), 'ready_eta_to' => today()->addDays(60),
            'ship_eta_from' => today()->addDays(50), 'ship_eta_to' => today()->addDays(65), 'origin' => 'Korea Selatan', 'transport_mode' => 'AIR',
            'payment_scheme' => 'FULL_OR_DEPOSIT', 'terms' => 'Kampanye uji coba. Barang dan jadwal tidak nyata; jangan melakukan transfer sungguhan.']);
        DB::table('preorder_campaign_variants')->insert(array_map(fn ($v) => $v + ['campaign_id' => $campaign], $variants));
    }

    /** Manual rates from the default warehouse to every active district; cheaper within the same city or province. Re-run after syncing more regions. */
    private function rates(object $warehouse): void
    {
        $services = DB::table('courier_services as s')->join('couriers as c', 'c.id', '=', 's.courier_id')
            ->where('c.code', TrialMasterDataSeeder::COURIER)->pluck('s.id', 's.code');
        foreach (['REG' => [9000, 2000, 1, 3], 'EXP' => [18000, 4000, 0, 1]] as $code => [$base, $perKg, $min, $max]) {
            if (! isset($services[$code])) {
                continue;
            }
            DB::insert("INSERT INTO shipping_rates (service_id, origin_region_id, destination_region_id, base_amount, amount_per_kg, eta_min_days, eta_max_days)
                SELECT ?, o.id, d.id, ? * tier, ? * tier, ? + tier - 1, ? + tier - 1
                FROM regions o JOIN regions oc ON oc.id = o.parent_id
                CROSS JOIN regions d JOIN regions dc ON dc.id = d.parent_id
                CROSS JOIN LATERAL (SELECT CASE WHEN dc.id = oc.id THEN 1 WHEN dc.parent_id = oc.parent_id THEN 2 ELSE 3 END AS tier) t
                WHERE o.id = ? AND d.kind = 'DISTRICT' AND d.active
                ON CONFLICT (service_id, origin_region_id, destination_region_id) DO NOTHING",
                [$services[$code], $base, $perKg, $min, $max, $warehouse->district_id]);
        }
    }

    /** @param array<string,string> $where */
    private function id(string $table, string $column, string $value, array $where = []): int
    {
        return DB::table($table)->where([$column => $value] + $where)->value('id')
            ?? throw new RuntimeException("Missing $table.$value. Run TrialMasterDataSeeder first.");
    }
}
