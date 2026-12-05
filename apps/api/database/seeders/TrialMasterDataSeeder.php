<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

final class TrialMasterDataSeeder extends Seeder
{
    public const COURIER = 'TRIAL';

    public const BANK = 'TRIAL-BCA';

    public const TRIAL_ACCOUNT = '0000000000';

    public function run(): void
    {
        TrialDataSeeder::guard();
        DB::transaction(function () {
            $this->references();
            $this->couriers();
            $this->bank();
            $this->taxonomy();
            $this->fallbackRegions();
        });
    }

    private function references(): void
    {
        DB::table('units')->insertOrIgnore([['code' => 'pcs', 'name' => 'Pcs'], ['code' => 'set', 'name' => 'Set'], ['code' => 'box', 'name' => 'Box']]);
        DB::table('tax_classes')->insertOrIgnore([['code' => 'NONE', 'name' => 'Tanpa pajak', 'rate_bps' => 0], ['code' => 'PPN11', 'name' => 'PPN 11%', 'rate_bps' => 1100]]);
        $this->call(ReasonCodesSeeder::class);
    }

    private function couriers(): void
    {
        DB::table('couriers')->insertOrIgnore(['code' => self::COURIER, 'name' => 'Kurir Uji Coba']);
        $courier = DB::table('couriers')->where('code', self::COURIER)->value('id');
        DB::table('courier_services')->insertOrIgnore([
            ['courier_id' => $courier, 'code' => 'REG', 'name' => 'Reguler'],
            ['courier_id' => $courier, 'code' => 'EXP', 'name' => 'Ekspres'],
        ]);
    }

    private function bank(): void
    {
        if (DB::table('bank_accounts')->where('code', self::BANK)->exists()) {
            return;
        }
        $number = self::TRIAL_ACCOUNT;
        DB::table('bank_accounts')->insert(['code' => self::BANK, 'bank_code' => 'BCA', 'holder_name' => 'SNOWGO UJI COBA (JANGAN TRANSFER)',
            'masked_number' => '****'.substr($number, -4), 'account_ref_ciphertext' => Crypt::encryptString($number),
            'account_ref_hash' => hash_hmac('sha256', $number, config('app.key'))]);
    }

    private function taxonomy(): void
    {
        DB::table('brands')->insertOrIgnore([
            ['name' => 'Aurora Records', 'slug' => 'aurora-records'],
            ['name' => 'Lumi Goods', 'slug' => 'lumi-goods'],
            ['name' => 'Snowgo Originals', 'slug' => 'snowgo-originals'],
        ]);
        DB::table('categories')->insertOrIgnore([
            ['name' => 'Musik', 'slug' => 'musik', 'description' => 'Album dan rilisan fisik.'],
            ['name' => 'Merchandise', 'slug' => 'merchandise', 'description' => 'Barang koleksi dan aksesori.'],
            ['name' => 'Fashion', 'slug' => 'fashion', 'description' => 'Pakaian resmi dan aksesori.'],
        ]);
        $parents = DB::table('categories')->whereIn('slug', ['musik', 'merchandise', 'fashion'])->pluck('id', 'slug');
        DB::table('categories')->insertOrIgnore([
            ['name' => 'Album', 'slug' => 'album', 'parent_id' => $parents['musik'], 'description' => null],
            ['name' => 'Lightstick', 'slug' => 'lightstick', 'parent_id' => $parents['merchandise'], 'description' => null],
            ['name' => 'Photocard', 'slug' => 'photocard', 'parent_id' => $parents['merchandise'], 'description' => null],
            ['name' => 'Kaos', 'slug' => 'kaos', 'parent_id' => $parents['fashion'], 'description' => null],
        ]);
        DB::table('collections')->insertOrIgnore([
            ['name' => 'Rilisan Baru', 'slug' => 'rilisan-baru', 'description' => 'Produk yang baru masuk katalog.'],
            ['name' => 'Terlaris', 'slug' => 'terlaris', 'description' => 'Produk favorit pelanggan.'],
        ]);
        DB::table('tags')->insertOrIgnore([
            ['name' => 'Edisi terbatas', 'slug' => 'edisi-terbatas'],
            ['name' => 'Official', 'slug' => 'official'],
            ['name' => 'Hadiah', 'slug' => 'hadiah'],
        ]);
        DB::table('attributes')->insertOrIgnore([
            ['name' => 'Versi', 'code' => 'version'],
            ['name' => 'Ukuran', 'code' => 'size'],
            ['name' => 'Warna', 'code' => 'color'],
        ]);
        $attributes = DB::table('attributes')->whereIn('code', ['version', 'size', 'color'])->pluck('id', 'code');
        $values = ['version' => ['A' => 'Versi A', 'B' => 'Versi B', 'DIGIPACK' => 'Digipack'],
            'size' => ['S' => 'S', 'M' => 'M', 'L' => 'L', 'XL' => 'XL'], 'color' => ['BLACK' => 'Hitam', 'WHITE' => 'Putih']];
        foreach ($values as $attribute => $options) {
            $position = 0;
            DB::table('attribute_values')->insertOrIgnore(array_map(fn ($code, $label) => ['attribute_id' => $attributes[$attribute],
                'code' => $code, 'label' => $label, 'position' => $position++], array_keys($options), $options));
        }
    }

    /** Lets the catalog seed run before geography:sync-wilayah. Codes follow the wilayah dataset, so a later sync keeps these IDs. */
    private function fallbackRegions(): void
    {
        if (DB::table('regions')->where(['kind' => 'DISTRICT', 'active' => true])->exists()) {
            return;
        }
        $parent = null;
        foreach ([['COUNTRY', 'ID', 'Indonesia'], ['PROVINCE', '31', 'DKI Jakarta'], ['CITY', '31.71', 'Kota Adm. Jakarta Pusat'], ['DISTRICT', '31.71.01', 'Gambir']] as [$kind, $code, $name]) {
            DB::table('regions')->insertOrIgnore(compact('kind', 'code', 'name') + ['parent_id' => $parent]);
            $parent = DB::table('regions')->where('code', $code)->value('id');
        }
    }
}
