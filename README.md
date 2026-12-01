# Snowgo2 · Snowe GO

Snowgo2 adalah platform perdagangan untuk **Ready Stock, Open Preorder, dan Request Order**. Pembeli memilih barang atau mengajukan permintaan di storefront Snowe GO. Staf toko, finance, pengadaan, dan gudang menggunakan panel admin untuk menindaklanjuti transaksi, dari pesanan pertama sampai pengiriman atau pengembalian dana.

**Status MVP storefront: verifikasi selesai sampai TASK-034. Validasi rilis produksi masih terbuka.** [Progres pengembangan](#progres-pengembangan) · [Panduan pembeli dan staf](docs/PANDUAN-OPERASIONAL-PEMBELIAN.md) · [Jalankan lokal](#jalankan-lokal) · [Deploy dengan Dokploy](docs/DEPLOY-DOKPLOY.md)

## Tiga cara membeli

| Skema | Kapan barang atau kuota ditahan? | Apa yang terjadi berikutnya? |
|---|---|---|
| **Ready Stock** | Checkout yang berhasil menahan unit di gudang; menambahkan barang ke keranjang tidak menahan stok. | Pembeli memilih ongkir saat checkout. Setelah finance memverifikasi transfer, unit dialokasikan. Stok fisik baru berkurang ketika gudang menyerahkan paket ke kurir. |
| **Open Preorder** | Checkout menahan kuota varian kampanye, bukan stok fisik. Dua pembeli tidak bisa mengambil slot terakhir yang sama. | Pembayaran awal terverifikasi mengonfirmasi slot. DP bukan pelunasan. Pengadaan mencatat unit yang diterima atau gagal; sisa harga dan ongkir ditagih sesuai unit yang bisa dikirim. |
| **Request Order** | Pengajuan dan percakapan belum membuat pesanan. Pesanan dan invoice awal baru terbit saat pembeli menerima penawaran yang masih berlaku. | Staf mengadakan barang sesuai permintaan. Pembeli dapat meminta revisi penawaran; ongkir domestik diajukan saat paket bisa ditimbang, bukan berdasarkan estimasi awal. |

Ketiganya memakai **transfer bank manual**. Mengunggah bukti tidak mengubah invoice menjadi lunas. Finance mencocokkan mutasi bank; transfer terlambat atau salah nominal masuk rekonsiliasi. [Lihat flowchart dan langkah di aplikasi](docs/PANDUAN-OPERASIONAL-PEMBELIAN.md).

## Fitur yang tersedia di `master`

| Area | Yang dapat dilakukan |
|---|---|
| Storefront dan akun | Jelajahi Shop dan Drops, cari/filter produk, lihat detail varian, simpan favorit, kelola profil dan alamat. Tersedia registrasi, verifikasi email, reset kata sandi, dan login Google bila dikonfigurasi. |
| Katalog dan konten | Kelola produk, kategori, varian/SKU, harga dan media melalui API. Editor konten admin mendukung draf, pratinjau, serta publikasi terjadwal untuk banner, FAQ, dan halaman kebijakan. Katalog publik mendukung SSR, metadata dan sitemap. |
| Keranjang dan pesanan | Lihat tagihan sebelum konfirmasi. Satu checkout campuran memisahkan barang siap kirim dan preorder menjadi pesanan dan invoice sesuai skemanya. Pembeli dapat melihat status, invoice, dan paket dari detail pesanan. |
| Inventori dan pengadaan | Catat saldo, penerimaan, penyesuaian, reservasi dan pergerakan stok per gudang. Kelola kampanye preorder melalui API staf; gunakan panel admin untuk memproses batch pengadaan, penerimaan parsial dan kekurangan pemasok. |
| Invoice dan pembayaran | Terbitkan invoice serta PDF privat, tagih DP atau sisa pembayaran, dan minta persetujuan pembeli atas ongkir atau biaya tambahan preorder/request. Finance memeriksa bukti, mencatat penerimaan, dan menangani selisih. |
| Ongkir dan pengiriman | Simpan wilayah, kurir, dan layanan secara lokal. Ambil tarif per rute dan berat dari API.co.id; jika tidak tersedia, gunakan tarif manual aktif yang cocok. Tanpa keduanya, ongkir tidak tersedia, bukan gratis. Gudang dapat membagi pesanan menjadi paket, mencatat resi, dan memperbarui pelacakan secara manual. |
| Retur dan refund | Pembeli mengajukan retur per paket. Staf memeriksa bukti dan kondisi barang untuk menentukan penggantian, perbaikan, pengembalian stok, atau refund. Refund dibatasi dana yang sudah diterima; penyetuju dan pelaksana transfer adalah orang berbeda. Aplikasi mencatat transfer balik, bukan mengirim uang dari bank. |
| Admin dan laporan | Dashboard menampilkan antrean, stok menipis, dan ringkasan transaksi. Laporan finance menghitung **penerimaan terverifikasi dikurangi refund yang sudah ditransfer**, bukan laba. Staf berizin dapat melihat audit, mengelola pengguna/role, dan mengatur toko. |

## Progres pengembangan

**37 dari 46 task selesai.** [PO telah menyetujui go-live](docs/10-DEPLOYMENT.md#keputusan-go-live); cutover produksi masih menunggu gate operasional.

| Status | Cakupan |
|---|---|
| Selesai · TASK-001–032 | Fondasi, identitas, katalog, stok, tiga jalur transaksi, operasi staf, konten dan pencarian. |
| Selesai · TASK-033–034 | Akun, katalog, tiga jalur pembelian, dan purnajual di storefront. Tampilan desktop dan ponsel serta checkout Ready Stock dengan keyboard sudah diuji di browser. |
| Selesai · TASK-035 | Email transaksi dan inbox pelanggan. |
| Selesai · TASK-036 | [Review keamanan dan aksesibilitas MVP](docs/09-TESTING-STRATEGY.md#verifikasi-task-036): izin admin, sesi, file privat, dan navigasi keyboard checkout serta dialog admin. |
| Verifikasi · TASK-037 | Baseline checkout/katalog lokal tersedia. Kapasitas checkout di staging belum terukur. |
| Dilewati untuk iterasi ini · TASK-038 | Latihan pemulihan lokal lulus. Restore backup staging tidak diuji karena tidak ada host QA terpisah; ini bukan persetujuan go-live. |
| Menunggu keputusan · TASK-000, 039 | Satu badan usaha tanpa cabang dan satu gudang sudah dikonfirmasi. Signoff PO untuk go-live sudah tercatat; kebijakan transaksi, bukti staging dan signoff Finance, Gudang dan Platform masih terbuka. |
| Selesai · TASK-044 | Keuangan → Dashboard Keuangan menampilkan penerimaan, refund, tren dan piutang saat ini. |
| Dalam pengerjaan · TASK-040 | **Konten & Promo → Promo & Kupon** mendukung editor promosi serta pembuatan, perubahan kuota dan pengarsipan kupon sesuai izin. Diskon belum terintegrasi ke checkout. |
| Direncanakan · TASK-041–043, 045 | Payment gateway, pelacakan kurir otomatis dan integrasi Shopee, keranjang tamu, transfer stok antargudang, serta laporan laba rugi berbasis HPP dan biaya operasional. |

Lihat [tracker terkini beserta kriteria selesai per task](docs/11-TASK-PROGRESS-TRACKER.md) dan [keputusan bisnis yang masih terbuka](docs/01-BRD.md#asumsi-dan-pertanyaan-terbuka).

## Jalankan lokal

Dari root repo, gunakan Docker dengan Compose v2.24+, Make, dan OpenSSL. PHP dan Node berjalan di container.

```sh
make setup   # Siapkan env lokal, dependensi, image, dan migrasi
make up      # Nyalakan stack dan tunggu service sehat
make ps      # Lihat status container
```

Buka [storefront lokal](http://localhost) dan [admin lokal](http://admin.localhost). Tidak ada password superadmin bawaan. Ikuti [aktivasi staf pertama](docs/10-DEPLOYMENT.md#login-staf-dan-superadmin-pertama) untuk undangan email dan MFA. Gunakan port yang sesuai dengan env lokalmu. Untuk berhenti tanpa menghapus data, jalankan `make down`.

## Arsitektur dan pengembangan

| Komponen | Peran |
|---|---|
| [API](apps/api) | Laravel 13 / PHP 8.4, modular monolith dengan PostgreSQL 16. Redis, Horizon, dan scheduler menjalankan pekerjaan latar belakang. Audit journal, transactional outbox dan idempotensi menjaga jejak perubahan dan mencegah pemrosesan ulang transaksi yang sama. |
| [Admin](apps/admin) dan [storefront](apps/storefront) | Nuxt 4: panel staf dengan Nuxt UI dan storefront SSR. Browser mengakses API melalui proxy Nitro pada origin aplikasi; Laravel tetap memeriksa izin. |
| [Kontrak API](apps/api/api.json) dan [tipe TypeScript](packages/api-types) | OpenAPI v1 menjadi kontrak bersama kedua frontend. Setelah mengubah API, jalankan `make migrate` lalu `make contracts`; sertakan hasil generasi dalam PR, jangan edit manual. |
| [Infrastruktur](infrastructure) | Nginx sebagai pintu masuk, object storage kompatibel S3 untuk media dan berkas privat, serta ClamAV untuk memindai unggahan. MinIO dan Mailpit tersedia untuk pengembangan lokal. |

Untuk memeriksa perubahan, jalankan `make test`, `make lint`, `make contracts-check`, dan `make test-contract`. [CI](.github/workflows/ci.yml) memeriksa kontrak, menjalankan pengujian dan audit dependensi, lalu membangun dan memindai tiga image produksi. CI tidak memublikasikan image atau melakukan deploy.

## Keamanan dan operasi

- **Akses staf:** login dan MFA tetap wajib, termasuk untuk superadmin. Setiap fitur admin baru membutuhkan seeder izin per aksi; menu dan tombol mengikuti izin, dan otorisasi tetap ditegakkan di API. Konsol DB tidak diekspos di produksi. Horizon (monitoring agregat) dan Log Viewer (metadata tersanitasi) hanya tersedia melalui opt-in, sesi MFA superadmin, dan host admin; default tetap nonaktif.
- **Data dan kredensial:** simpan secret hanya di environment; key penyedia ongkir tidak dikirim ke browser. Jangan lampirkan `.env`, bukti transfer, data pelanggan, atau log berisi kredensial di issue maupun PR. Gunakan data sintetis saat melaporkan masalah.
- **Deployment:** gunakan [panduan Dokploy](docs/DEPLOY-DOKPLOY.md), [template env produksi](.env.production.example), dan [Compose produksi](docker-compose.prod.yml). Panduan mencakup registry, domain HTTPS, S3, SMTP, migrasi, seeder izin, pemeriksaan kesehatan, dan rollback.

**Lisensi:** [manifest API](apps/api/composer.json) menyatakan `proprietary`. Tidak ada lisensi open-source di root repositori; jangan mengasumsikan izin redistribusi dari akses baca saja.

[Indeks dokumentasi](docs/README.md) · [Matriks menu dan izin](docs/07-ADMIN-MENU-MATRIX.md) · [Kebijakan keamanan](docs/08-SECURITY.md) · [Strategi pengujian](docs/09-TESTING-STRATEGY.md)
