# Audit UI/UX admin dan tasklist perbaikan

Tasklist ini melacak audit dan refactor panel admin (`apps/admin`) agar berorientasi pekerjaan staf operasional, bukan struktur database. Cabang kerja: `devin/1796180635-admin-ux-refactor`. Belum di-merge atau di-deploy; menunggu persetujuan.

Status: `[ ]` belum, `[~]` sebagian, `[x]` selesai dan terverifikasi. Kolom **Sumber masalah** membedakan kelalaian frontend (FE), field/endpoint API yang kurang (API), atau pembatasan yang disengaja (Sengaja).

## Standar acuan (wajib di setiap route)

1. **Data relasional terbaca**: kolom nama (produk + varian, gudang, pelanggan, kurir) menggantikan ID; thumbnail bila relevan; status dengan `UBadge` semantik; angka dan uang rata kanan; ID internal tidak tampil.
2. **Halaman daftar**: judul + deskripsi + aksi utama kanan; tab status hanya bila bermakna; toolbar cari/filter/reset; tabel; "Menampilkan x–y dari n" + `UPagination`. Tanpa form permanen di atas/bawah tabel.
3. **Halaman detail**: tautan kembali (mempertahankan filter), nomor referensi + waktu WIB, badge status, aksi kontekstual, grup informasi terstruktur (2 kolom responsif), linimasa aktivitas (`UTimeline`).
4. **Penempatan form**: kategori/brand/bank/gudang → `UModal`/`USlideover`; produk → halaman khusus; varian & media → bagian dari produk; verifikasi pembayaran → modal; rekonsiliasi → detail/slideover; persetujuan refund → modal konfirmasi; rencana paket → form khusus/slideover; koreksi stok → modal; detail pelanggan → halaman; detail audit → slideover. Tidak ada input ID manual: gunakan pemilih bercari dan isi otomatis data turunan.
5. **Label & format terpusat** (`utils/labels.ts`, `utils/format.ts`): enum, kode alasan, event audit, Rupiah, bps → persen, waktu WIB. Nilai enum/API tidak diubah.
6. **Navigasi target**: Dashboard · Commerce (Pesanan & RTS, Kampanye Preorder, Batch Pengadaan, Request Order, Invoice, Retur) · Keuangan (Dashboard, Pembayaran, Rekonsiliasi, Refund, Rekening Tujuan, Laporan Transaksi) · Pengiriman (Paket & Dispatch, Tracking, Kurir, Layanan Kurir, Tarif Kirim, Wilayah & Pemetaan) · Katalog (Produk, Varian & SKU, Kategori & Brand, Koleksi & Tag, Atribut) · Inventori (Gudang, Saldo Stok, Mutasi Stok, Reservasi Stok, Penerimaan & Koreksi) · Pelanggan · Konten & Promo (Banner & Carousel, Promo & Kupon) · Administrasi (Pengguna, Role & Izin, Audit Log, Pengaturan Toko: Informasi Toko, Satuan, Konfigurasi Pajak). Kode alasan = referensi sistem; reservasi = monitoring.
7. **Sudut pandang staf operasional**: setiap halaman dirancang dari tugas harian staf (apa yang harus dikerjakan sekarang, langkah berikutnya). Antrean/tab status diurutkan sesuai alur kerja, aksi utama sesuai status record, pesan error menjelaskan cara memperbaiki. Istilah tidak awam (rekonsiliasi, reservasi stok, alokasi, mutasi, batch pengadaan, maker-checker, bps, provider mode, dispatch, preorder/RTS/RO, dll.) diberi penjelasan singkat di layar: deskripsi halaman 1 kalimat tentang proses yang terjadi, `UTooltip`/ikon info pada label kolom/field, dan `UAlert` netral (dapat ditutup) untuk alur bertahap. Kalimat sederhana, tanpa jargon teknis/database.
8. **Checklist halaman**: Nuxt UI native, tanpa komponen kustom yang tak perlu, tujuan & aksi utama jelas, form tepat tempat, data relasi terbaca, tanpa ID/enum/ISO mentah, fungsi bisnis lengkap berizin, status muat/kosong/error, responsif, terang/gelap, API nyata, aturan bisnis utuh, diverifikasi di browser.

## Temuan lintas modul

### Notifikasi dan serah-terima pekerjaan

Rencana rinci: [Tasklist notifikasi lintas siklus](13-NOTIFICATION-WORKFLOW-TASKLIST.md).
Mencakup notifikasi pelanggan, inbox staf, pengalihan pekerjaan antar tim, reminder
dan eskalasi dengan referensi transaksi yang sama.

- [ ] Hubungkan bell admin ke inbox nyata dan antrean pekerjaan berizin.
- [ ] RO: permintaan → review/penawaran → respons pelanggan → pembayaran awal → pengadaan privat.
- [ ] Finance → gudang/pengiriman: hanya beri tugas packing/dispatch ketika persyaratan
  barang, pembayaran dan biaya terkait terpenuhi; DP PO/RO mengarah ke pengadaan.
- [ ] Sambungkan procurement/checker → pelunasan/biaya → packing → pengiriman →
  retur/refund/ulasan, beserta pengingat keterlambatan tanpa pembatalan otomatis PO/RO.
- [ ] Pisahkan status dibaca, tugas diambil dan pekerjaan selesai; uji lintas akun
  dengan data tester terhubung, deduplikasi dan channel lokal.

| # | Temuan | Sumber | Status |
|---|---|---|---|
| G1 | Tidak ada pola kepala halaman baku; sebagian halaman hanya `<h1>` tanpa deskripsi atau aksi utama | FE | [ ] |
| G2 | Form buat/ubah ditempel permanen di atas/bawah tabel (`UCard` + form inline) alih-alih modal/slideover | FE | [~] |
| G3 | ID internal (ID gudang, ID saldo, ID produk, ID promosi, ID atribut, ID pelaku) tampil sebagai kolom utama dan diminta diketik manual | FE + API | [~] |
| G4 | Kode alasan, jenis biaya, aksi audit, dan enum lain tampil mentah | FE | [~] |
| G5 | Format uang/tanggal tersebar (`invoiceMoney`, `formatRupiah`, `toLocaleString`, ISO mentah) | FE | [ ] |
| G6 | Status muat hanya teks "Memuat…"; tanpa skeleton dan empty state yang bermakna | FE | [ ] |
| G7 | Halaman generik `/directory/[group]` menampilkan tabel baca-saja untuk katalog, pelanggan, wilayah dan referensi walau API mendukung buat/ubah/arsip | FE | [ ] |
| G8 | Filter dan pencarian daftar hilang saat kembali dari halaman detail | FE | [~] |
| G9 | Navigasi: menu Media berdiri sendiri, Wilayah di Master Data, Unit/Pajak/Alasan di Master Data, entri "Integrasi" mati | FE | [ ] |

## Temuan audit fungsional (kekurangan sistem)

| # | Modul | Kekurangan | Rencana perbaikan | Status |
|---|---|---|---|---|
| F1 | Konten | Banner tidak punya tautan tujuan; storefront selalu menautkan ke `/konten/<slug>` | Tambah kolom `link_url` (opsional, URL internal `/…` atau https) pada `content_entries` + snapshot publikasi; storefront memakai `link_url` bila ada | [ ] |
| F2 | Konten | Penjadwalan hanya `publish_at`; tidak ada batas akhir tayang | Tambah `unpublish_at`; `GET /content` menyaring entri yang sudah lewat masa tayang | [ ] |
| F3 | Konten | Storefront hanya menampilkan satu banner pertama, bukan carousel | Beranda storefront memakai `UCarousel` untuk semua banner aktif sesuai `sort_order` (perubahan integrasi minimal) | [ ] |
| F4 | Konten | Entri ARCHIVED berpotensi tetap tampil karena direktori membaca publikasi efektif terakhir | Terverifikasi aman: `ContentEntries::save` menghapus publikasi saat ARCHIVED | [x] |
| F12 | Konten | Gambar banner hanya bisa memakai gambar produk katalog yang sudah terbit (`media_id` harus media katalog); staf tidak bisa mengunggah gambar banner sendiri | Unggah gambar banner langsung dari pengelola konten memakai alur unggah berkas aman yang ada (pindai ClamAV, publish ke disk publik), lalu pratinjau | [ ] |
| F5 | Pelanggan | Daftar pesanan/pembayaran/retur staf tidak dapat difilter per pelanggan, sehingga detail pelanggan tidak bisa menampilkan riwayat transaksi | Tambah filter `customer_id` (kompatibel mundur) pada `GET /admin/orders`, `/admin/payments`, `/admin/returns` dengan otorisasi yang sama | [x] |
| F6 | Pelanggan | Ringkasan pelanggan tanpa total pembelian/pesanan aktif | Tambah `paid_total_amount` dan `active_order_count` di `GET /admin/customers/{id}` mengikuti definisi bisnis yang ada (pesanan CONFIRMED/COMPLETED) | [x] |
| F7 | Audit log | API hanya mengembalikan `actor_id`, `subject_type`, `subject_ref`; tanpa nama pelaku, referensi entitas, atau detail perubahan | Tambah `actor_name`, `subject_label` (nomor ORD/INV/PAY/SKU bila ada); endpoint detail `GET /admin/audit-logs/{id}` (izin `admin.audit.view`) memuat `request_id`, before/after tersaring | [ ] |
| F8 | Audit log | Filter pelaku memakai ID | Pemilih staf (RemoteSelect ke `/admin/staff`) | [ ] |
| F9 | Master data | Satuan, kelas pajak, kode alasan dan wilayah tampil sebagai tabel baca-saja di `/directory/*` walau API mendukung buat/ubah | Satuan & pajak → tab Pengaturan Toko (CRUD modal, tarif dalam %); wilayah → Pengiriman › Wilayah & Pemetaan; kode alasan → hanya referensi (tanpa menu) | [x] |
| F10 | Promo | Kupon menampilkan `promotion_id` mentah; promo/kupon di halaman directory generik | Halaman `/promotions` bertab Promo & Kupon dengan nama promo, form modal, masa berlaku, kuota, target | [ ] |
| F11 | Preorder | Kampanye hanya daftar baca di directory | Halaman daftar + detail kampanye dengan CRUD berizin | [x] |

## Alur baru: vendor pengadaan & tracking sumber barang (keputusan 2 Des 2026)

Keputusan pemilik produk:
- Vendor (pemasok, termasuk luar negeri) menjadi master data. Batch pengadaan memilih vendor; `supplier_ref` tetap sebagai "No. pesanan di vendor".
- Satu batch dapat memiliki **banyak resi vendor**. Tiap resi: kurir/ekspedisi vendor, nomor resi, status manual, tanggal kirim, perkiraan tiba, catatan. Ada halaman rekap resi lintas batch.
- Tracking untuk customer PO/RO **diturunkan dari tahap batch** (admin tidak input dua kali), hanya 3 milestone, tanpa nama vendor/resi/tahap internal:

| Milestone customer | Tercapai saat | Waktu yang ditampilkan |
|---|---|---|
| Barang sudah dipesankan | Batch berisi item mencapai PURCHASED atau tahap sesudahnya (SELLER_SHIPPED, AT_ORIGIN_WAREHOUSE, INTERNATIONAL_TRANSIT, …) | Waktu event tahap pertama yang memenuhi |
| Barang sudah sampai di Indonesia | AT_DESTINATION_WAREHOUSE atau IMPORT_FEE_ASSESSMENT (atau sesudahnya) | Waktu event tahap pertama yang memenuhi |
| Barang sudah sampai di gudang | Receipt pertama dengan `received_qty > 0` untuk item tersebut, atau tahap RECEIVED | Waktu receipt/event |

- Batch CANCELLED tidak dihitung; FAILED tidak ditampilkan sebagai milestone (ditangani alur kekurangan/refund yang ada). Bila tahap dilompati (mis. langsung RECEIVED), milestone sebelumnya dianggap tercapai pada waktu yang sama.
- Setelah barang di-dispatch dari gudang, tracking customer mengikuti API pengiriman (RajaOngkir/Komerce) yang sudah ada (`/pengiriman/[number]`).

| # | Item | Status |
|---|---|---|
| V1 | Tabel `suppliers` + CRUD admin `/procurement/vendors` (izin baru `procurement.supplier.view`, `procurement.supplier.manage`) | [x] |
| V2 | `procurement_batches.supplier_id` (nullable FK) + pemilih vendor saat buat/ubah batch; `PATCH /admin/procurement/{number}` untuk vendor/no. pesanan vendor/catatan selama batch belum final | [x] |
| V3 | Tabel resi vendor + endpoint buat/ubah per batch + rekap `/procurement/shipments` (filter vendor, status, cari resi/batch) | [x] |
| V4 | Field `sourcing` pada `GET /orders/{number}` (customer) dan detail pesanan staf: milestone per item PO/RO | [x] |
| V5 | Storefront `pesanan/[number]`: linimasa 3 milestone per item, lalu tautan tracking pengiriman | [x] |
| V6 | Dokumentasi alur (06-BUSINESS-FLOWS, 05-API-CONTRACT, 04-DATABASE-SCHEMA, 07-ADMIN-MENU-MATRIX) | [x] |

## Alur bisnis terbaru PO / RO / RTS (keputusan 2 Des 2026, menggantikan pemetaan 3 milestone di V4–V5)

### Ringkas alur
- **Preorder (dibuka admin):** admin membuka kampanye → customer bayar minimal DP sesuai kampanye → admin membuka batch pengadaan ke vendor → admin memperbarui tahap → barang diterima di gudang Snowego → tagihan pelunasan terbit otomatis → customer melunasi → admin dispatch (tracking API RajaOngkir/Komerce) **atau** customer mengambil di gudang.
- **Request Order (diajukan customer):** customer mengirim form permintaan + tautan produk → admin review & verifikasi → quotation diterima customer (DP/penuh) → admin membuka batch pengadaan khusus request tersebut → tahap sama seperti preorder.
- **Ready Stock:** seperti e-commerce biasa; stok berkurang saat checkout, tanpa pengadaan per order. Penambahan stok lewat Penerimaan & Koreksi.
- **GoSend (instant)** tersedia untuk ketiga alur; **ambil di gudang** tersedia untuk PO dan RO.

### Tracking customer (PO/RO) — diturunkan otomatis, admin tidak input dua kali
| # | Langkah customer | Tercapai saat |
|---|---|---|
| 1 | Dipesan dari supplier | Tahap PURCHASED atau SELLER_SHIPPED |
| 2 | Tiba di gudang luar negeri | AT_ORIGIN_WAREHOUSE |
| 3 | Dalam pengiriman ke Indonesia | INTERNATIONAL_TRANSIT; AT_DESTINATION_WAREHOUSE (forwarder) dan IMPORT_FEE_ASSESSMENT (bea masuk) tetap internal di langkah ini |
| 4 | Tiba di gudang Snowego | Receipt pertama `received_qty > 0` (barang dihitung di gudang admin) atau tahap RECEIVED |
| 5 | Menunggu pelunasan | Invoice BALANCE ISSUED belum lunas (hanya termin DEPOSIT) |
| 6 | Siap dikirim / Siap diambil | Pelunasan PAID (atau termin FULL setelah langkah 4) |
| 7 | Dikirim (tracking API) / Sudah diambil | Dispatch → tracking Komerce yang ada; pickup → dikonfirmasi admin |

Tahap yang dilompati dianggap tercapai pada waktu tahap sesudahnya. Batch CANCELLED diabaikan; FAILED tidak ditampilkan. Vendor, resi vendor, catatan dan aktor tidak pernah tampil ke customer. Usulan: "arrive in INA" = barang diterima & dihitung di gudang admin (receipt), karena pelunasan dihitung per unit yang benar-benar diterima (logika BALANCE yang ada).

### Pelunasan dan batas waktu
- Saat receipt dicatat untuk pesanan termin DEPOSIT, invoice BALANCE untuk unit yang diterima **terbit otomatis** (memakai `BalanceInvoices::issue`, aktor = staf pencatat receipt) dengan jatuh tempo `now + preorder.balance_due_days` (pengaturan, default 30 hari). Customer diberi notifikasi email/in-app yang ada + WhatsApp.
- Pengingat: tombol kirim pengingat WA per pesanan/invoice, broadcast dari antrean "Menunggu pelunasan" (pilih banyak), dan pengingat otomatis opsional H-7/H-3/H-1 (pengaturan aktif/nonaktif).
- Lewat jatuh tempo: pesanan masuk antrean "Lewat batas pelunasan". **Kendali penuh di admin**: admin menjalankan **"Batalkan pesanan karena tidak lunas"** (konfirmasi + alasan wajib) dan memilih salah satu: **Refund sebagian DP** (DP terbayar × `preorder.dp_refund_bps`, pengaturan default 5000 = 50%) atau **Tanpa refund** (DP hangus seluruhnya). Refund diproses lewat alur refund yang ada (transfer manual, maker-checker tetap); pilihan dan alasan tercatat di audit. Unit belum dikirim dibatalkan; DP yang tidak dikembalikan tercatat sebagai DP hangus sesuai definisi finance yang ada.
- Barang dari pesanan yang dibatalkan **masuk stok Ready Stock** gudang penerima (mutasi masuk berizin dengan alasan `PREORDER_FORFEIT`, tetap lewat safeguard inventori). Item RO tanpa varian katalog: admin memilih/membuat varian tujuan di dialog pembatalan; bila belum ada, barang ditahan di gudang dan masuk antrean tindak lanjut.
- Tidak ada pembatalan otomatis tanpa tindakan admin.

### Ambil di gudang (PO/RO)
- Pilihan pemenuhan di checkout preorder dan saat menerima quotation RO: "Dikirim kurir" atau "Ambil di gudang" (pilih gudang yang mengaktifkan pickup; alamat & jam layanan tampil). Tanpa ongkir.
- Setelah lunas: admin menandai **Siap diambil** (notifikasi WA/email), lalu **Sudah diambil** dengan nama pengambil, waktu, dan foto bukti opsional → paket selesai tanpa kurir.

### GoSend instant (PO/RO/RTS)
- Alamat customer dan gudang memiliki titik koordinat (pinpoint) yang dipilih di peta (Leaflet + tile OpenStreetMap).
- Bila kedua pinpoint ada, perhitungan ongkir Komerce menyertakan pinpoint sehingga layanan GoSend Instant/Same Day muncul bila rute tersedia; tarif diberi keterangan "dapat berubah sesuai kondisi real-time".

### WhatsApp (GOWA) di Pengaturan Toko
- Tab **WhatsApp** di `/shop-settings`: URL server, username, password (terenkripsi, hanya bisa diganti, tidak pernah ditampilkan; `.env` sebagai cadangan), tes koneksi.
- Perangkat: daftar perangkat (`GET /devices`), tambah (`POST /devices`), hubungkan lewat QR (`GET /devices/:id/login`, status dipantau) atau kode pairing, logout/reconnect/hapus, pilih perangkat pengirim default.
- Template pesan dapat diubah: tagihan pelunasan terbit, pengingat pelunasan, siap diambil, pesanan dikirim; placeholder nama, nomor pesanan/invoice, nominal, jatuh tempo, tautan.
- Kirim pesan tes. Semua pesan tercatat (nomor tersamar, template, pesanan/invoice terkait, status, id pesan provider, pelaku) dan diaudit.
- Izin baru `admin.whatsapp.manage` (pengaturan & perangkat, dengan step-up MFA untuk kredensial) dan `orders.reminder.send` (kirim pengingat/broadcast).

| # | Item | Status |
|---|---|---|
| W1 | Tracking customer 7 langkah (ganti V4/V5) di API + storefront + detail pesanan admin | [ ] |
| W2 | Invoice BALANCE otomatis saat receipt + pengaturan `preorder.balance_due_days` | [ ] |
| W3 | Antrean Menunggu pelunasan & Lewat batas; aksi Batalkan karena tidak lunas (pilih refund 50% DP atau tanpa refund); barang → stok RTS | [ ] |
| W4 | Integrasi WhatsApp GOWA: pengaturan, perangkat (QR), template, log, pengingat & broadcast | [ ] |
| W5 | Ambil di gudang untuk PO/RO (checkout, quotation, siap diambil, sudah diambil) | [ ] |
| W6 | Pinpoint peta alamat & gudang + GoSend instant lewat Komerce | [ ] |
| W7 | Perbarui dokumen alur, API, skema, menu | [ ] |

## Fondasi bersama

### Pemeriksaan form dan latihan checker gudang

- Refund dan retur: pilih pesanan dan barang di panel pengajuan. Antrean kekurangan pemasok dapat dibuka terpisah dari daftar refund.
- Kampanye preorder: panel buat/ubah diperlebar; identitas, jadwal, pembayaran dan varian dipisahkan. Petunjuk panjang pada form tidak lagi berdesakan dengan label. Masih perlu pemeriksaan visual menyeluruh pada formulir konten, pengguna, promosi dan kupon (form inline).
- Detail pengadaan: catat resi pertama untuk mengonfirmasi pembelian, lalu **Catat tahap** untuk memperbarui posisi barang. Dari gudang asal staf dapat langsung mencatat tiba di gudang tujuan. Melacak paket tidak menambah stok.
- Lampiran foto/PDF pada resi vendor merupakan arsip privat per paket vendor. Pemindaian harus selesai sebelum unduh; tidak muncul pada tracking pelanggan. Tombol penerimaan fisik baru tersedia setelah batch tiba di gudang tujuan Indonesia, termasuk tahap penilaian biaya impor setelah kedatangan.
- **Catat penerimaan atau kekurangan** mencatat checker, gudang dan jumlah fisik per item. Penerimaan sebagian dibolehkan. Sisa yang belum datang tidak sama dengan gagal final. Inventori → Saldo Stok → **Stok khusus PO / RO** menampilkan barang diterima yang belum dikirim; bukan stok bebas RTS.
- Lokal: `php artisan db:seed --class=TrialCheckerSeeder` menambahkan batch RO aktif untuk latihan dua unit dan menggunakan kembali skenario RTS, PO, RO, pembayaran, retur dan refund di `TrialOperationsSeeder`. Tidak perlu `migrate:fresh`. Batch lama yang telah ditutup tetap riwayat baca-saja.

| Item | Keterangan | Status |
|---|---|---|
| `utils/format.ts` | Satu sumber format Rupiah, tanggal, waktu WIB, persen (bps), kuantitas bertanda | [x] |
| `utils/labels.ts` | Label Indonesia untuk kode alasan, jenis biaya, jenis mutasi, aksi audit, entitas | [x] |
| `AdminPage` | Komposisi kepala halaman (judul, deskripsi, tombol kembali, aksi). Justifikasi: `UPageHeader` ditujukan untuk halaman konten/dokumentasi dan tidak memuat tautan kembali; komposisi tipis ini menyeragamkan seluruh route | [x] |
| `AdminDataTable` | Pembungkus `UTable` + toolbar + `UPagination` + empty/error/skeleton (pengganti `InventoryListTable`) | [x] |
| `RemoteSelect` | `USelectMenu` dengan pencarian ke API untuk relasi (produk, SKU, gudang, kurir, wilayah, pesanan). Justifikasi: logika debounce + pemetaan label dipakai di >15 form | [x] |
| `ReasonSelect` | Pilihan kode alasan per domain dari `/admin/reason-codes` dengan label terbaca | [x] |
| `DetailList` | Daftar label–nilai untuk halaman detail. Justifikasi: Nuxt UI tidak memiliki komponen description list | [x] |
| `FilePreview` | Pratinjau bukti/berkas privat melalui signed URL | [x] |
| Persistensi filter | Filter daftar disimpan di query URL | [x] |

## Route per modul

### Dashboard dan akun
| Route | Perbaikan | Status |
|---|---|---|
| `/` | Rapikan KPI dan antrean; tautkan antrean ke daftar terfilter | [ ] |
| `/login`, `/activate` | Tinjau konsistensi komponen dan status | [ ] |
| `/settings` | Tinjau form profil | [ ] |

### Commerce
| Route | Perbaikan | Status |
|---|---|---|
| `/orders` | Kolom pelanggan, total, tanggal; filter cara beli/tanggal; kepala baku | [x] |
| `/orders/[number]` | Detail lengkap: pelanggan, tabel produk, ringkasan, alamat, pembayaran, invoice, pengiriman, aksi kontekstual, linimasa | [x] |
| `/preorders`, `/preorders/[number]` (baru; ganti `/directory/preorders`) | CRUD berizin, detail kampanye, produk, kuota, periode, skema bayar, transisi status | [x] |
| `/procurement`, `/procurement/[number]` | Info pemasok, pesanan terkait, qty diterima/gagal, stepper tahap | [x] |
| `/request-orders`, `/request-orders/[number]` | Tab permintaan, spesifikasi, lampiran, percakapan, versi penawaran, termin | [x] |
| `/invoices`, `/invoices/[number]` | Detail profesional, rincian bayar, aksi PDF; biaya tambahan lewat modal dengan pratinjau hitung | [x] |
| `/returns`, `/returns/[number]` | Produk, qty klaim, pelanggan, pratinjau bukti, alasan, riwayat, aksi per status | [x] |

### Keuangan
| Route | Perbaikan | Status |
|---|---|---|
| `/finance/dashboard` | Keterbacaan grafik, filter tanggal, label "penerimaan bersih" (bukan laba) | [x] |
| `/finance/payments`, `/finance/payments/[number]` | Detail, referensi invoice/pelanggan, metode, pratinjau bukti, riwayat verifikasi | [x] |
| `/finance/reconciliations` | Nominal diharapkan/diterima/selisih, alur setuju/tolak kontekstual; hapus form ID mentah permanen | [x] |
| `/finance/refunds`, `/finance/refunds/[number]` | Detail, pembayaran asal, alasan, riwayat proses | [x] |
| `/finance/banks` | Dialog buat/ubah, nomor tersamar, pilihan bank | [x] |
| `/finance/transactions` | Kepala baku dan format | [x] |

### Pengiriman
| Route | Perbaikan | Status |
|---|---|---|
| `/shipping/packages` | Pemilih pesanan/gudang/layanan; item otomatis; pratinjau ongkir; packing; dispatch | [x] |
| `/shipping/tracking` | Halaman pemantauan tersendiri: kurir, resi, linimasa, paket gagal; tanpa form rencana paket | [x] |
| `/shipping/couriers`, `/shipping/courier-services`, `/shipping/shipping-rates` | Nama relasi, dialog CRUD, tarif terformat, sinkronisasi provider | [x] |
| `/shipping/regions` (baru; pindahan dari Master Data) | Pemetaan wilayah hierarkis dan sinkronisasi provider | [x] |

### Katalog
| Route | Perbaikan | Status |
|---|---|---|
| `/catalog/products`, `/catalog/products/new`, `/catalog/products/[id]` (baru) | Daftar dengan thumbnail; buat/ubah/detail; varian; media terintegrasi; status terbit | [x] |
| `/catalog/taxonomy` (baru) | Tab Kategori dan Brand dengan CRUD | [x] |
| `/catalog/collections` (baru) | Tab Koleksi dan Tag dengan CRUD | [x] |
| `/catalog/attributes` (baru) | Atribut dengan nilai di dalam konteks induknya | [x] |
| `/catalog/variants` (baru) | Daftar Varian & SKU lintas produk (thumbnail, produk, SKU, harga, stok, status) menautkan ke tab varian produk | [x] |
| Menu Media | Dihapus dari navigasi; API media tetap dipakai di editor produk | [x] |

### Inventori
| Route | Perbaikan | Status |
|---|---|---|
| `/inventory/warehouses` | Dialog buat/ubah | [x] |
| `/inventory/stock` | Nama produk/varian/SKU/gudang; indikator ketersediaan; filter | [x] |
| `/inventory/movements` | Label jenis/alasan, qty bertanda, konteks; tetap immutable | [x] |
| `/inventory/reservations` | Monitoring baca-saja; detail, pesanan terkait, kedaluwarsa | [x] |
| `/inventory/operations` | Form penerimaan/koreksi di modal dengan pemilih SKU/gudang dan konfirmasi | [x] |

### Pelanggan
| Route | Perbaikan | Status |
|---|---|---|
| `/customers`, `/customers/[id]` (baru; ganti `/directory/customers`) | Detail bertab: profil, alamat, pesanan, pembayaran, retur, aktivitas; hormati `pii_view` dan izin modul terkait | [x] |

### Konten dan promo
| Route | Perbaikan | Status |
|---|---|---|
| `/content` | Pengelola banner (unggah, pratinjau, tautan, urutan, jadwal) + halaman/FAQ; verifikasi konsumsi storefront | [ ] |
| `/promotions` (baru; ganti `/directory/promotions`) | Form promo/kupon di modal, syarat, masa berlaku, status | [ ] |

### Administrasi
| Route | Perbaikan | Status |
|---|---|---|
| `/staff` | Form undang/ubah ke modal | [ ] |
| `/roles`, `/roles/[id]` | Tinjau konsistensi | [ ] |
| `/audit` | Nama pelaku, deskripsi aktivitas, WIB, referensi entitas, detail teknis di slideover | [ ] |
| `/shop-settings` | Tab: Informasi/Operasional, Satuan, Pajak (tarif diisi persen, disimpan bps) | [x] |
| Kode alasan | Dihapus dari navigasi; tetap referensi sistem | [x] |

## Perubahan API (kompatibel mundur)

Diisi saat implementasi: setiap field/endpoint tambahan dicatat di sini beserta tesnya.

| Endpoint | Tambahan | Tes | Status |
|---|---|---|---|
| `GET /admin/variants`, `GET /admin/variants/{id}` | `thumbnail_url` (media varian, jatuh ke thumbnail produk); pencarian `q` mencakup SKU, nama varian dan nama produk | `tests/Feature/Catalog/CatalogTest.php` (skenario media) | [x] |
| `GET /admin/stock-levels`, `GET /admin/stock-levels/{id}` | `sku`, `warehouse_code`, `warehouse_name`, `variant_name`, `product_name`, `thumbnail_url`; filter `q` | `tests/Feature/Inventory/InventoryTest.php` | [x] |
| `GET /admin/stock-movements`, `GET /admin/stock-movements/{id}` | `sku`, `variant_name`, `product_name`, `warehouse_name`, `order_number`; filter `q` | `tests/Feature/Inventory/InventoryTest.php` | [x] |
| `GET /admin/stock-adjustments`, `GET /admin/stock-adjustments/{id}` | `sku`, `variant_name`, `product_name`, `warehouse_name` | `tests/Feature/Inventory/InventoryTest.php` | [x] |
| `GET /admin/stock-reservations`, `GET /admin/stock-reservations/{id}` | `warehouse_name`, `variant_name`, `product_name`; detail: `events` (riwayat mutasi reservasi); `occurred_at` kini ISO 8601 | `tests/Feature/Inventory/ReservationTest.php` | [x] |
| `GET /admin/products` | `preorder_price_from` — `unit_amount` termurah dari kampanye preorder SCHEDULED/OPEN, agar produk khusus preorder tidak tampil "—" | `tests/Feature/Catalog/CatalogTest.php` | [x] |
| `GET /admin/orders` | filter `q` (nomor/nama pelanggan/email) dan `fulfillment` (status pemenuhan) untuk pemilih pesanan | `tests/Feature/Orders/OrderCoreTest.php` | [x] |
| `GET /admin/shipments`, `GET /admin/shipments/{number}` | `customer_name`, `created_at` (ISO), `order_number` | `tests/Feature/Shipping/ShipmentDispatchTest.php` | [x] |
| `GET /admin/courier-services` | `courier_name` | `tests/Feature/Shipping/CourierRatesTest.php` | [x] |
| `GET /admin/shipping-rates` | `service_name`, `courier_name`, `origin_name`, `destination_name`; `q` mencari nama layanan/kurir selain ID | `tests/Feature/Shipping/CourierRatesTest.php` | [x] |
| `GET /admin/regions` | filter `kind` (tingkat hierarki) dan `parent` (kode induk) untuk jelajah wilayah | `tests/Feature/Geography/ReferenceDataTest.php` | [x] |
| `GET /admin/orders`, `GET /admin/orders/{number}` | `customer_name` pada baris/detail staf; `q` email hanya untuk pemegang `customers.customer.pii_view`; detail mendapat `subtotal/discount/tax/shipping_amount` | `tests/Feature/Orders/OrderCoreTest.php` | [x] |
| `GET /admin/preorder-campaigns/{number}` | item kampanye: `name`/`variant`/`product_name` tampilan | `tests/Feature/Preorders` | [x] |
| `GET /admin/procurement-batches(/…)` | `items[].name`, `items[].variant`; `supplier_id`, `supplier_name`, `vendor_shipments` | `tests/Feature/Procurement/BatchTest.php` | [x] |
| `PATCH /admin/procurement-batches/{number}` | ubah `supplier_id`/`supplier_ref`/`notes` selama OPEN/IN_PROGRESS | `tests/Feature/Procurement/BatchTest.php` | [x] |
| `GET/POST/PATCH /admin/suppliers[/{id}]` | master vendor baru (izin `procurement.supplier.view`/`manage`) | `tests/Feature/Procurement/BatchTest.php` | [x] |
| `POST /admin/procurement-batches/{number}/vendor-shipments`, `PATCH /admin/procurement-vendor-shipments/{id}`, `GET /admin/procurement-vendor-shipments` | resi vendor per batch + rekap lintas batch (optimistic lock `version`) | `tests/Feature/Procurement/BatchTest.php` | [x] |
| `GET /orders/{number}` (customer) dan `GET /admin/orders/{number}` | `sourcing`: milestone pengadaan per item PO/RO tanpa data internal vendor | `tests/Feature/Procurement/BatchTest.php` | [x] |
| `GET /admin/orders` | filter `customer_id` untuk riwayat transaksi pelanggan | `tests/Feature/Orders/OrderCoreTest.php` | [x] |
| `GET /admin/payments`, `GET /admin/payments/{number}` | filter `customer_id` dan `q` (nomor pembayaran/pesanan/nama pelanggan); `customer_name`, `order_numbers`, `history` untuk konteks staf | `tests/Feature/Payments/PaymentFlowTest.php` | [x] |
| `GET /admin/returns` | filter `customer_id` | `tests/Feature/Shipping/ShipmentDispatchTest.php` | [x] |
| `GET /admin/customers`, `GET /admin/customers/{id}` | `active_order_count` dan `paid_total_amount` (penerimaan bersih: alokasi pembayaran diterapkan dikurangi transfer refund selesai) | `tests/Feature/Payments/PaymentFlowTest.php`, `tests/Feature/Customers/CustomerAccountTest.php` | [x] |
| `GET /admin/payment-reconciliations`, `GET /admin/payment-reconciliations/{id}` | `order_number`, `customer_name`, `invoice_numbers`, `expected_amount`, `difference_amount`, `reason_label`, `proof_file_id`, catatan review/keputusan, `history`, `opened_by_me`, `reviewed_by_me` | `tests/Feature/Payments/PaymentFlowTest.php` | [x] |
| `GET /admin/refunds`, `GET /admin/refunds/{number}` | `order_number`, `customer_name`, `payment_numbers`, `reason_label`, `items`, `evidence`, `history`, penanda maker/reviewer/executor | `tests/Feature/Payments/PaymentFlowTest.php` | [x] |

## Verifikasi

| Pemeriksaan | Hasil |
|---|---|
| `npx eslint app` | lulus, 0 error (4 warning bawaan pada komponen yang tidak disentuh batch ini) |
| `npx nuxt typecheck` | lulus |
| `npm test` (@snowego/admin) | 58 lulus, 0 gagal |
| `php artisan test` (payments + customers + finance dashboard + orders + shipping/returns targeted) | 14 tes, 259 asersi; semua lulus (dilaporkan Pest sebagai warning/risky bawaan) |
| Inspeksi browser per route (desktop/tablet/mobile, terang/gelap) | belum dijalankan |

## Blocker dan keputusan terbuka

Belum ada.
