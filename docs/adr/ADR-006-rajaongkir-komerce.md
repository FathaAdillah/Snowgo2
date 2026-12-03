# ADR-006 — RajaOngkir (Komerce) sebagai penyedia ongkir, pengiriman, dan pembayaran

Status: Diterima PO pada 1 Desember 2026 sebagai arah integrasi. Aktivasi di trial atau produksi menunggu keputusan terbuka di bawah, API key, dan uji sandbox.

**Pembaruan:** Keputusan switch pengiriman di bawah telah diganti. Pengiriman selalu RajaOngkir; hanya pembayaran yang memiliki switch. Konfigurasi aktif: [panduan deployment](../10-DEPLOYMENT.md#pengiriman-rajaongkir).

## Context

Ongkir realtime saat ini memakai api.co.id (TASK-025) dengan cadangan tarif manual. Pembuatan resi, pickup, label, dan tracking masih manual. Pembayaran hanya transfer bank yang diverifikasi staf (ADR-004). PO memilih RajaOngkir untuk enam layanan:

| Layanan | Endpoint utama (dokumentasi RajaOngkir V2) |
|---|---|
| Cek ongkir realtime domestik, 17 ekspedisi (JNE, SiCepat, J&T, dll.) | `GET rajaongkir.komerce.id/api/v1/destination/domestic-destination`, `POST /calculate/domestic-cost`; header `key` |
| Cek ongkir internasional, 6 ekspedisi | `GET /destination/international-destination`, `POST /calculate/international-cost` |
| Tracking resi | `POST /track/waybill?awb=…&courier=…` |
| Shipping Delivery (buat AWB, pickup, tracking, cetak label) — `/tariff/api/v1/destination/search`, `/tariff/api/v1/calculate`, | `api.collaborator.komerce.id/order/api/v1/orders/store`, `/orders/detail`, `/pickup/request`, `/orders/print-label`, `PUT /orders/cancel`, `/orders/history-airway-bill`, `PUT /webhook`; header `x-api-key`; **wajib paket Enterprise** |
| Payment Service (VA, e-wallet, QRIS, notifikasi otomatis) | `api.collaborator.komerce.id/user/api/v1/user/methods`, `/user/payment/create`, `/user/payment/status/{id}`; callback ditandatangani HMAC-SHA256 di header `X-Callback-Api-Key` |
| QRISLY (QRIS statis → dinamis) | `/user/api/v1/qrisly/upload-qris`, `/qrisly/generate-qris`, `/qrisly/payment-status/{history_id}`; webhook `payment.success` / `payment.expired` |

Sandbox tersedia di `api-sandbox.collaborator.komerce.id`; Shipping Cost selalu memakai data live.

## Options

1. Tetap api.co.id untuk ongkir dan manual untuk sisanya.
2. Ganti langsung kode api.co.id dengan RajaOngkir.
3. Port provider per kemampuan (tarif, pengiriman, tracking, pembayaran, QRIS) dengan adapter api.co.id, RajaOngkir/Komerce, dan manual; aktif-tidaknya ditentukan konfigurasi.

## Decision

Opsi 3, dengan dua switch di **Pengaturan Toko** admin (permintaan PO 1 Desember 2026):

| Switch | Pilihan | Default |
|---|---|---|
| Pembayaran | **Manual** (transfer bank + verifikasi staf) atau **RajaOngkir** (VA dan QRIS; e-wallet membayar dengan memindai QRIS) | Manual |
| Pengiriman | **api.co.id** (ongkir realtime, resi/label manual) atau **RajaOngkir penuh** (ongkir, buat order/AWB, pickup, label PDF, tracking dan webhook status Komship) | api.co.id |

- Kedua switch independen; keempat kombinasi didukung. Contoh **Pembayaran Manual + Pengiriman RajaOngkir penuh**: pembeli transfer manual dan diverifikasi staf, sedangkan ongkir ke kurir dipotong dari saldo deposit Komerce toko. Order/AWB Komship baru dibuat setelah invoice yang mewajibkan pengiriman lunas, agar saldo tidak terpakai untuk pesanan belum dibayar.
- Switch disimpan di database, diubah oleh staf dengan izin pengaturan toko dan step-up TOTP, serta dicatat di audit log.
- Switch ke RajaOngkir ditolak bila API key belum diisi, uji koneksi gagal, atau pemetaan wilayah belum lengkap.
- Provider dicatat pada setiap invoice payment attempt dan shipment; mengganti switch tidak mengubah pesanan berjalan.
- Mode **RajaOngkir penuh** mengambil ongkir checkout dari kalkulator Komship (`/tariff/api/v1/calculate`) karena order/AWB wajib memakai ID destinasi dan layanan yang sama. API Shipping Cost (`rajaongkir.komerce.id`) dipakai untuk cek ongkir internasional dan sebagai cadangan tracking.
- Kunci rahasia (`RAJAONGKIR_COST_KEY`, `KOMERCE_DELIVERY_KEY`, `KOMERCE_PAYMENT_KEY`, `KOMERCE_CALLBACK_KEY`, `QRISLY_KEY`) dan `KOMERCE_ENV=sandbox|production` hanya di secret Dokploy, tidak bisa dilihat dari admin.

### Fitur yang tampil per mode

Switch menampilkan atau menyembunyikan fitur pendukung. API ikut menolak aksi milik mode yang tidak aktif (409), jadi penyembunyian menu bukan satu-satunya kontrol; izin role tidak diubah.

| Area | Pembayaran Manual | Pembayaran RajaOngkir |
|---|---|---|
| Storefront | Pilih rekening tujuan, unggah bukti transfer | Pilih VA bank atau QRIS; status lunas otomatis dari callback |
| Admin **Pembayaran** | Antrean verifikasi bukti oleh staf | Daftar transaksi gateway, hanya baca; tanpa tombol verifikasi |
| Admin **Rekening Tujuan** | Tampil | Disembunyikan |
| Admin **Rekonsiliasi** | Mutasi rekening vs invoice | Settlement Komerce (setelah potongan biaya) vs invoice |
| Refund | Transfer manual oleh Finance | Tetap transfer manual: Payment Service tidak mendokumentasikan API refund |

| Area | Pengiriman api.co.id | Pengiriman RajaOngkir penuh |
|---|---|---|
| Ongkir checkout | api.co.id dengan master kurir, layanan, dan tarif cadangan | Kalkulator Komship realtime; tidak memakai tabel master |
| Admin **Kurir**, **Layanan Kurir**, **Tarif Kirim** | Tampil | Disembunyikan; diganti daftar kurir aktif dan alamat pickup di Pengaturan Toko |
| Admin **Paket & Dispatch** | Input nomor resi manual | Tombol Buat AWB, Minta pickup, Cetak label (PDF, massal), Batalkan sebelum dikirim |
| Admin **Tracking** | Status yang diisi staf | Webhook Komship + riwayat AWB |
| Storefront **Lacak paket** | Status yang diisi staf | Timeline yang sama dengan Tracking admin, per paket |

Peralihan mode tidak memutus pekerjaan berjalan: antrean verifikasi manual tetap tampil selama masih ada bukti transfer menunggu review, dan paket dengan resi manual tetap dilacak secara manual. Data master kurir dan tarif tidak dihapus agar bisa kembali ke api.co.id.

Fakta dokumentasi yang membatasi desain: Shipping Delivery hanya untuk paket Enterprise dan memotong saldo deposit Komerce (metode `BANK TRANSFER`); QRIS Payment Service kedaluwarsa 5 menit; VA minimal Rp10.000 dengan masa berlaku minimal 1 jam; QRIS maksimal Rp10.000.000; webhook Komship tidak terdokumentasi bertanda tangan.

Aturan yang tidak berubah:

- Transfer manual tetap tersedia sebagai pilihan terpisah. Dalam mode Pengiriman RajaOngkir penuh, tarif manual tidak menjadi fallback: paket tanpa pemetaan atau tarif Komship menghasilkan `NO_SHIPPING_RATE`.
- AWB yang dikembalikan oleh permintaan pickup Komship masuk melalui aksi dispatch yang sama dengan pengiriman manual agar transisi fulfillment dan stok tetap satu sumber.
- Webhook pengiriman hanya menerima `POST /api/v1/webhooks/komerce/delivery`; payload tanpa tanda tangan diperlakukan sebagai petunjuk, didedup memakai hash SHA-256 body mentah, lalu riwayat AWB diminta ulang dari Komerce.
- Harga ongkir yang dibayar pembeli tetap snapshot saat checkout; respons provider disimpan sebagai bukti.
- Webhook masuk lewat inbox idempoten (dedup per event/ID provider) lalu diproses job; status provider dinormalisasi ke status internal.
- Callback pembayaran wajib lolos verifikasi HMAC atas raw body. Webhook pengiriman dan QRISLY yang tidak bertanda tangan memakai token rahasia di URL, lalu status dikonfirmasi ulang lewat endpoint detail/status sebelum mengubah data.
- Nominal QRIS dinamis dapat berisi kode unik (`amount` ≠ `original_amount`); pencocokan invoice memakai `original_amount` dan menyimpan selisihnya.

## Keputusan terbuka

| ID | Pertanyaan | Usulan |
|---|---|---|
| RO-1 | Paket RajaOngkir apa yang dipakai? Shipping Delivery hanya tersedia di Enterprise. | Mulai Shipping Cost + Payment; Delivery setelah Enterprise aktif. |
| RO-2 | Siapa menanggung biaya pembayaran? VA Rp4.440/transaksi; QRIS 0,29% (+0,7% di atas Rp100.000). | Ditanggung toko, tidak dibebankan ke pembeli. |
| RO-3 | Apakah transfer manual tetap tersedia setelah gateway aktif? | Ya, sebagai cadangan. |
| RO-4 | Apakah toko melayani pengiriman internasional? Butuh aturan bea cukai, alamat luar negeri, dan barang terlarang. | Hanya cek ongkir sampai kebijakan ekspor disetujui. |
| RO-5 | Apakah COD dan asuransi Komship dipakai? | Asuransi opsional per paket; COD tidak dulu. |
| RO-6 | Pemetaan wilayah: master wilayah memakai kode api.co.id, RajaOngkir memakai ID destinasi sendiri. | Tabel kode per provider; dicocokkan per kecamatan/kode pos dengan antrean review manual. |
| RO-7 | Alamat pickup dan jadwal pickup dari satu gudang yang ada. | Alamat gudang utama; jadwal ditentukan Gudang. |

## Consequences

Integrasi dapat disiapkan dan diuji dengan fake tanpa API key. Biaya bertambah untuk normalisasi status, pemetaan wilayah, dan contract test per adapter. Saldo dan settlement Komerce perlu direkonsiliasi Finance terpisah dari rekening bank.
