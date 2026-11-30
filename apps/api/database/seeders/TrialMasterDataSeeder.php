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

    /** Reason codes per domain that staff pick when adjusting stock, rejecting payments, etc. */
    public const REASONS = [
        'inventory' => ['INITIAL' => 'Stok awal', 'PURCHASE' => 'Pembelian dari supplier', 'STOCK_COUNT' => 'Koreksi stock opname',
            'DAMAGED' => 'Barang rusak', 'LOST' => 'Barang hilang', 'RETURN_RESTOCK' => 'Retur layak jual'],
        'orders' => ['CUSTOMER_REQUEST' => 'Permintaan pelanggan', 'OUT_OF_STOCK' => 'Stok tidak tersedia',
            'PAYMENT_ISSUE' => 'Masalah pembayaran', 'CAMPAIGN_CHANGE' => 'Perubahan jadwal kampanye'],
        'payments' => ['AMOUNT_MISMATCH' => 'Nominal tidak sesuai', 'PROOF_UNREADABLE' => 'Bukti tidak terbaca',
            'DUPLICATE_PROOF' => 'Bukti ganda', 'NOT_RECEIVED' => 'Dana belum masuk'],
        'refunds' => ['CUSTOMER_CANCEL' => 'Pembatalan pelanggan', 'OUT_OF_STOCK' => 'Stok tidak tersedia',
            'RETURN_APPROVED' => 'Retur disetujui', 'OVERPAYMENT' => 'Kelebihan bayar'],
        'returns' => ['DAMAGED_ON_ARRIVAL' => 'Rusak saat diterima', 'WRONG_ITEM' => 'Barang tidak sesuai',
            'MISSING_PART' => 'Kelengkapan kurang', 'NOT_AS_DESCRIBED' => 'Tidak sesuai deskripsi'],
        'procurement' => ['SUPPLIER_SHORTAGE' => 'Kekurangan dari supplier', 'SUPPLIER_DELAY' => 'Keterlambatan supplier',
            'QUALITY_ISSUE' => 'Masalah kualitas'],
        'request_orders' => ['UNAVAILABLE' => 'Barang tidak tersedia', 'PRICE_CHANGED' => 'Harga berubah',
            'CUSTOMER_DECLINED' => 'Pelanggan menolak'],
        'invoicing' => ['PRICE_CORRECTION' => 'Koreksi harga', 'SHIPPING_ADJUSTMENT' => 'Penyesuaian ongkir',
            'CUSTOMER_REQUEST' => 'Permintaan pelanggan'],
        'shipping' => ['ADDRESS_ISSUE' => 'Alamat bermasalah', 'LOST_IN_TRANSIT' => 'Hilang dalam pengiriman',
            'DAMAGED_IN_TRANSIT' => 'Rusak dalam pengiriman', 'COURIER_DELAY' => 'Kurir terlambat'],
    ];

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
        foreach (self::REASONS as $domain => $reasons) {
            DB::table('reason_codes')->insertOrIgnore(array_map(fn ($code, $label) => ['domain' => $domain, 'code' => $code, 'label' => $label], array_keys($reasons), $reasons));
        }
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
