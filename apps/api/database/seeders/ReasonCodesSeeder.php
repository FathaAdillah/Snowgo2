<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

final class ReasonCodesSeeder extends Seeder
{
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
        foreach (self::REASONS as $domain => $reasons) {
            DB::table('reason_codes')->insertOrIgnore(array_map(fn ($code, $label) => ['domain' => $domain, 'code' => $code, 'label' => $label], array_keys($reasons), $reasons));
        }
    }
}
