# Testing strategy

Rencana berikut menjadi acceptance development. Gunakan data sintetis, ID fixture, clock deterministik dan PostgreSQL versi produksi. Satu test concurrency menjalankan koneksi/proses terpisah dengan barrier, transaction isolation READ COMMITTED dan timeout. Jangan menjalankannya di dalam transaksi test tunggal yang membuat fixture tidak terlihat. Setelah join, baca saldo, constraints, ledger, invoice/event count dan log retry dari database baru.

| Lapisan | Tool dan cakupan |
|---|---|
| Unit | Pest, PHP money, state transitions, campaign, rounding, provider status map dan diskon |
| Architecture | Pest arch untuk import lintas modul, controllers, migrations dan permission naming |
| Feature dan API | Pest/Laravel HTTP, PostgreSQL dan OpenAPI response validation; happy path, 401/403/404/409/422, page/cursor dan idempotency |
| Integration dan database | PostgreSQL, Redis, MinIO, Mailpit di CI; FK, constraint, partial index, sequence, JSONB, queue dan rollback |
| Concurrency | Barrier multi-process, repeat race minimal 10× untuk SKU terakhir, verify, refund dan quote; fixture isolated schema |
| Queue dan email | Horizon/Redis job atau worker asli pada integration, fakes untuk unit; Mailpit API di staging/CI, recipient/subject/template tanpa PII berlebih |
| Storage | MinIO private buckets, scan fakes dan smoke scanner sungguhan, URL expiry, re-upload |
| Provider | ShippingProvider fake fixture repeat/out-of-order/outage; sandbox adapter Phase 2 bila kredensial tersedia; tidak hit layanan produksi |
| Frontend component | Vitest, Vue Test Utils, route guards, async states, SSR hydration dan aksesibilitas |
| E2E | Playwright di staging/CI, customer dan staff simulasi MFA, transfer proof, tracking, refund dan return |
| Security | Akses lintas akun, CSRF/cookie, MFA/recovery, file access, content sanitizer, rate limit, permission dan secret rotation |
| Load | k6 atau setara, warm-up, ramp dan contention 100 checkout; katalog p95, DB lock wait, queue lag. Publish fixture size dan machine profile |

## Test cases dan acceptance

TC-CHK-001 menyiapkan 100 keranjang dan quote sebelum melepas worker melalui barrier. Suite standar memakai 10 worker agar muat di Compose default. Untuk 100 proses konfirmasi serentak, gunakan PostgreSQL **uji** dengan setidaknya 110 koneksi tersedia dan jalankan `CHECKOUT_STRESS_100=1` pada kontainer API test. Mode ini menguji transaksi PostgreSQL, bukan throughput HTTP.

| ID | Jenis | Skenario | Lulus bila |
|---|---|---|---|
| TC-AUTH-001 | Feature/API/security | Daftar, verifikasi, reset dan sesi customer; revoke satu device, periksa owner | Gagal sebelum verified; sesi revoked 401; respons reset seragam |
| TC-AUTH-002 | Integration/security | Google fake, state kedaluwarsa dan akun dengan email sama, login staff + MFA | Tidak ada takeover; link setelah bukti akses akun, role staff membutuhkan MFA |
| TC-CUS-001 | Feature/E2E | Ubah alamat default, wishlist, cek snapshot order lama | Satu default; snapshot tidak berubah dan alamat lintas akun 404 |
| TC-GEO-001 | Database/API | Import dua kali, parent salah tipe dan code bentrok | Hierarchy valid, import kedua idempotent, audit tersedia |
| TC-CAT-001 | Feature/component | Publish varian/atribut dan media valid, duplikat SKU | Publik terlihat sesuai penawaran, invalid 422/409 dan editor bisa pulih |
| TC-INV-001 | Database/concurrency | Adjustment dan dispatch bersamaan, audit dan receipt ulang | Movement menjumlah ke saldo; available tidak negatif |
| TC-RTS-001 | Concurrency | Dua customer membeli SKU terakhir dengan koneksi PostgreSQL terpisah dan start barrier | Tepat satu sukses dan satu 409; invariant saldo + satu reservation + satu order |
| TC-RTS-002 | Concurrency/feature | Expiry reservation versus approval/proof; ulang expiry job | Satu pemenang, tidak ada release committed, late payment ke reconciliation |
| TC-PRE-001 | Concurrency | Dua customer membeli kuota preorder terakhir | Satu sukses; quota invariant dan ledger RTS tidak berubah |
| TC-PRE-002 | Feature/E2E | DP, ETA, partial supplier failure, lunasi item eligible | DP benar, revisi invoice dan refund shortage, unit lunas dapat ship |
| TC-PRC-001 | Feature/database | Batch berisi beberapa buyer, partial receipt, transition invalid dan retry | Qty tidak ganda, setiap buyer eligible independen, status maju |
| TC-REQ-001 | Concurrency/E2E | Accept quotation yang sama dari dua request paralel, versi expired | Satu conversion dan invoice; replay konsisten, versi invalid 409 |
| TC-CRT-001 | Feature/component | Cart campuran term dan edit dari dua tab | Stale version konflik, tidak ada inventory writes |
| TC-CHK-001 | Concurrency/load | 100 customer authenticated independent, masing-masing qty 1, stok 12, barrier start | Tepat 12 sukses dan 88 conflict stok, order/invoice dan saldo konsisten |
| TC-CHK-002 | API/database | Checkout campuran, salah satu grup gagal; retry dengan key sama/berbeda | Rollback seluruhnya; replay identik; payload berubah 422 |
| TC-ORD-001 | Feature/E2E | Cancel sebelum capture, setelah capture, pack sampai completion | Hold lepas sekali, captured membutuhkan kasus refund, completion hanya bila eligible |
| TC-IVC-001 | PostgreSQL/queue/MinIO | Dua penerbit pengganti, void saat review/applied, revisi jatuh tempo, PDF retry dan replay job | Satu nomor per source; snapshot dan line immutable; URL sementara berfungsi hanya setelah siap, unduh tanpa signature ditolak |
| TC-PAY-001 | Concurrency | Approve payment dipanggil dua kali dengan key sama/berbeda | Satu capture dan komitmen, audit approval dan allocations tunggal |
| TC-PAY-002 | Feature/integration | Mismatch dan late exact transfer, dua order atau invoice berbeda dan bank ref sama | Tidak ada double capture; recovery berizin apply atomik atau return dengan proof |
| TC-SHP-001 | Feature/E2E | Partial shipment, resi, tracking manual FAILED lalu selesai | Dispatch qty dan SALE sekali; order delivered setelah semua paket selesai |
| TC-SHP-002 | Provider mock/concurrency | Webhook shipping duplikat, out-of-order, invalid, polling dan provider 429/outage | Satu event per ID, signature invalid ditolak, status tidak mundur dan backoff benar |
| TC-RFD-001 | Concurrency/API | Refund request duplicate, approve paralel dan transfer retry | Satu case per replay, cap tidak terlampaui, transfer reference tidak gandakan refund |
| TC-RTN-001 | Feature/E2E | Ajukan dalam/di luar 48 jam, inspeksi, RTS restock dan replacement | Qty cap lintas klaim; movement sekali; resolusi menunggu outcome |
| TC-PRM-001 | Concurrency | Last coupon digunakan concurrent lintas user dan per user; rollback checkout | Aggregate dan per-user cap, expired release, promo deterministik |
| TC-CNT-001 | Component/feature | Render page draft dan published, payload HTML tak diizinkan | Publik hanya melihat published yang efektif dan markup aman |
| TC-NTF-001 | Queue/email | Crash sesudah publish, duplikat job, SMTP delay dan ambiguous send | Inbox sekali, retry delivery sesuai kebijakan, Mailpit menerima template QA |
| TC-SRC-001 | Load/API/SEO | 10 ribu SKU terbit + draft, search dan filter pada 50 RPS, cek sitemap/canonical | Draft tidak bocor, p95 ≤ 400 ms dan markup valid |
| TC-RPT-001 | Feature/API | Dataset campur capture/refund/pending, role laporan | Agregasi tepat dan akses non-finance dibatasi |
| TC-RPT-002 | API/admin · `FinanceDashboardTest` dan tes SSR admin | Capture DP di akhir bulan WIB, refund selesai bulan berikutnya, bukti belum diverifikasi, invoice jatuh tempo dan invoice void/diganti | Grafik memakai tanggal transaksi masing-masing; total per jalur sama dengan total periode, piutang hanya menghitung sisa tagihan yang berlaku; izin dashboard umum tidak membuka data finance |
| TC-RPT-003 | API/admin · direncanakan | Penerimaan DP sebelum pengakuan, penjualan Rp100.000 dengan HPP Rp60.000 dan biaya Rp10.000; ulangi dengan HPP kosong, retur/refund dan role hanya-baca | DP tidak menjadi laba; laba kotor Rp40.000 dan laba operasional Rp30.000; HPP kosong tidak menghasilkan laba final; koreksi tidak ganda, perubahan biaya tanpa izin ditolak |
| TC-ADM-001 | Security/API | Setiap permission route smoke CRUD, revoke dan administrator terakhir | Route 403 tanpa permission; privilege escalation dan last-admin removal ditolak |
| TC-FND-001 | Integration/ops | Health failure, Redis/DB restart, outbox recovery, restore terisolasi | Readiness 503 saat gagal, backlog pulih, RPO/RTO tercatat |
| TC-SEC-001 | Storage/security | MIME mismatch, malware fixture aman EICAR, akses file cross-owner dan URL expired | Upload ditolak/karantina, private bucket menolak anonymous, signed link expire |
| TC-SEC-002 | Component/E2E accessibility | Keyboard checkout, dialog dan form validation; axe, fokus, contrast | Core flow keyboard bisa selesai, tidak ada pelanggaran AA kritis |
| TC-EXT-001 | Integration/contract | Gateway sandbox/fake, Shopee fallback, guest cart merge, transfer antar gudang | Dedup finance, jalur manual, cart merge deterministic dan stok konsisten |

Checkout load case memisahkan conflict bisnis dari error teknis. Threshold tambahan awal P95 checkout ≤ 1.500 ms di staging tanpa pemanggilan provider eksternal dalam lock (ASSUMPTION). Test outbox dan SMTP mengakui semantik at-least-once; gunakan status AMBIGUOUS dan rekonsiliasi bila provider tidak memberikan dedup key.

Untuk TC-CHK-001, jalankan [benchmark HTTP checkout](../infrastructure/qa/checkout-http/README.md) pada host uji setara staging. Laporkan integritas transaksi dan p95 secara terpisah.

Untuk merge: Pint, Larastan, web lint/typecheck dan unit, feature/API/PostgreSQL integration, OpenAPI drift, dependency/image checks dan build container. Untuk promote staging: E2E, storage/email/provider mock, concurrency dan smoke migration/rollback. Untuk rilis: load baseline, review akses/permission dan restore exercise. Task hanya DONE setelah test requirement dan dokumen terkait lulus. Traceability menghubungkan tiap TC ke requirement dan task.

**TASK-015 / TC-ORD-001** · Jalankan `php artisan test --filter=OrderCoreTest` pada database PostgreSQL testing. Checkout nyata membentuk fixture RTS/PO; dua proses pembatalan PO hanya menghasilkan satu pelepasan. Guard completion diuji dengan proyeksi delivery, invoice dan dispute yang disiapkan sebagai fixture, bukan integrasi kurir atau bank. Akses staf diuji terpisah untuk lihat, lihat PII, cancel, complete, dan replay setelah izin dicabut.

**TASK-016 / TC-RTS-001, TC-CHK-002** · `php artisan test --filter=CheckoutTest` pada PostgreSQL testing. Dua pembeli, dua koneksi dan satu unit terakhir: satu order menunggu pembayaran, satu invoice, satu reservasi aktif; pihak lain mendapat `409 OUT_OF_STOCK` dan keranjangnya tetap aktif. Uji rollback juga mencakup kegagalan konversi cart sesudah konsumsi quote: pilihan kirim tetap bisa dipakai saat retry. Mengubah master kurir, layanan atau tarif tidak mengubah detail kirim historis.

## Verifikasi TASK-036

- `AdminPermissionsTest` membuat sesi staf yang aktif tanpa grant, lalu memverifikasi penolakan di setiap rute bisnis admin, termasuk perubahan profil. `ApiCachePolicyTest` dan `OperatorSafeLogTest` memeriksa penyimpanan respons API serta sanitasi log pada kedua pengaturan Log Viewer.
- Jalankan suite `StoredFilesTest`, `GoogleIdentityTest`, dan `StaffLoginTest` pada stack uji untuk memeriksa karantina, MinIO, OAuth, dan step-up.
- Di browser desktop dan ponsel, jalankan checkout dengan keyboard dari alamat hingga konfirmasi. Periksa fokus saat menghitung ulang ongkir, error terhubung ke field, dan fokus setelah order dibuat. Periksa pula urutan fokus dan Escape pada dialog admin, serta WCAG 2.2 AA dengan axe dan pemeriksaan kontras manual.

**Hasil 30 November 2026, Chromium lokal:** setelah distrik dinonaktifkan di antara preview dan konfirmasi, POST checkout mengembalikan 422. Fokus menuju alamat yang terlihat dan terhubung ke pesan; tidak ada order. Setelah distrik diaktifkan, retry menghasilkan satu order (201) dan fokus menuju “Pesanan dibuat”. Perubahan ongkir bisa dilakukan dengan keyboard. Tidak ada overflow di 320/390 px. Tab, Shift+Tab, Escape, dan pengembalian fokus dialog admin lulus. Kontras teks tombol terendah 7,51:1; indikator fokus 17,83:1. Axe tidak menemukan pelanggaran otomatis pada alur yang diuji. Ini bukan sertifikasi seluruh aplikasi, pengujian pembaca layar, atau uji perangkat fisik.

**Review teknis TASK-036, 30 November 2026.** Pada stack lokal dengan PostgreSQL, Redis, ClamAV dan MinIO, 69 tes identitas pelanggan/staf, OAuth, izin admin, file privat, cache, log dan kebijakan browser lulus. `BrowserRequestPolicyTest` memeriksa respons biasa dan preflight tanpa izin CORS lintas origin. Ia juga memakai pasangan cookie dari Sanctum untuk login tanpa metadata `Sec-Fetch-Site`: token yang tidak dikirim menghasilkan 419, token yang cocok menghasilkan sesi pelanggan.

Seluruh 52 tes admin/storefront lulus. Hasil browser di atas berasal dari [uji checkout dan dialog admin](https://github.com/FathaAdillah/Snowgo2/pull/70); kode kedua UI tidak berubah sejak uji tersebut. [CI revisi dasar](https://github.com/FathaAdillah/Snowgo2/actions/runs/46375565847) memverifikasi audit dependensi terkunci dan pemindaian image API, admin dan storefront. Review ini menutup lingkup teknis TASK-036, bukan persetujuan go-live TASK-039 atau aktivasi konsol operator di produksi.

## Baseline lokal TASK-037

Docker, 8 vCPU, RAM sekitar 31 GiB, PostgreSQL 16.10 (`max_connections=160`), provider eksternal nonaktif, satu gudang. Bukan pengukuran VPS staging. Gunakan **hanya DB disposable**; suite checkout membersihkan tabel.

| Skenario | Hasil |
|---|---|
| Konfirmasi serentak TC-CHK-001 | 100 proses PHP, masing-masing sudah terhubung ke `snowego_test` sebelum barrier. Pada setiap run: 12 sukses dan 88 `409 OUT_OF_STOCK`, tanpa error teknis. Tepat 12 order/invoice/reservasi aktif dan event masing-masing `InvoiceIssued`/`StockReserved`; available 0, reserved 12. |
| Durasi transaksi | p95 submit pada tiga pengulangan terakhir: 1.261,2 / 1.508,5 / 1.329,9 ms. Target awal 1.500 ms belum konsisten. Sampling PostgreSQL menunjukkan antrean lock baris `inventory_levels` pada SKU yang sama. Jangan buang lock reservasi untuk mengejar angka. Verifikasi HTTP pada ukuran pool dan kapasitas staging sebelum promosi. |
| Katalog TC-SRC-001 | 10.000 produk terbit/10.000 SKU terbit, satu draf. HTTP loopback, 8 worker PHP CLI dengan OPcache, tanpa proxy/TLS. Pada 50 RPS selama 15 detik, 750 respons valid, p95 **101,8 ms** (batas 400 ms). Termasuk waktu menunggu worker; kueri draf menghasilkan nol. Ini baseline singkat, bukan soak test. |

Untuk mengulang: naikkan `max_connections` PostgreSQL uji dengan overlay [`checkout-stress.compose.yml`](../infrastructure/qa/checkout-stress.compose.yml), lalu jalankan di container API uji `CHECKOUT_STRESS_100=1 php artisan test tests/Feature/Checkout/CheckoutTest.php --filter='RTS contention'`. Contoh: `docker compose -f docker-compose.yml -f infrastructure/qa/checkout-stress.compose.yml run --rm -e APP_ENV=testing -e DB_DATABASE=snowego_test -e CACHE_STORE=array -e CHECKOUT_STRESS_100=1 api php artisan test …`. Tes gagal lebih awal dengan pesan `raise max_connections` bila koneksi bebas kurang dari jumlah worker; default Compose (100) tidak cukup untuk 101 koneksi. Untuk katalog, migrasikan DB kosong bernama `qa_catalog_load`, muat [`catalog-fixture.sql`](../infrastructure/qa/catalog-fixture.sql) menggunakan `psql`, lalu arahkan **API lokal** ke DB tersebut. Bind port ke loopback. Jalankan `python3 infrastructure/qa/catalog-baseline.py --port <port>` dari host. Script memeriksa isi respons, melakukan pemanasan 10/25 RPS, lalu keluar nonzero bila p95 50 RPS melewati batas.

### Pengulangan pada host QA 4 vCPU — 1 Desember 2026

Host Linux terpisah dari VPS trial: Docker 29.9.2 (overlayfs, disk VM), 4 vCPU Intel Xeon, RAM 15,6 GiB, tanpa beban latar lain. Ini **bukan** VPS staging; spesifikasi staging belum tercatat, sehingga angka di bawah adalah baseline kapasitas terendah yang diuji, bukan bukti kapasitas staging.

**Integritas transaksi (Pest, 5 run berturut-turut, `max_connections=160`).** Setiap run: 12 `OK` dan 88 `409 OUT_OF_STOCK`, 15 asersi lulus (order, invoice, checkout, reservasi aktif, event outbox, quote terpakai, cart aktif tersisa, saldo `available=0 reserved=12`). p95 submit: 2.587,6 / 1.894,0 / 1.775,2 / 1.889,5 / 1.919,2 ms; 100 proses PHP CLI berbagi 4 vCPU.

**HTTP checkout TC-CHK-001 ([benchmark](../infrastructure/qa/checkout-http/README.md)).** Image `prod` dibangun lokal dari `master` b59e5a9 (`sha256:af27626f1e4d…`); Nginx 1.28 → PHP-FPM `pm=dynamic`, `max_children=20`; PostgreSQL 16.10 dan Redis 7.4 dalam stack yang sama; sesi di database. 10 run berurutan, 02:52–03:03 UTC. Semua run: 12 `201`, 88 `409 OUT_OF_STOCK`, `integrity=pass replay=pass`.

| Run | p95 semua (ms) | p50 semua (ms) | p95 `201` (ms) | p95 `409` (ms) |
|---:|---:|---:|---:|---:|
| 1–5 | 1.586,5 / 1.461,9 / 1.593,7 / 1.466,8 / 1.470,3 | — | — | — |
| 6 | 1.509,4 | 897,8 | 385,6 | 1.525,3 |
| 7 | 1.596,1 | 930,3 | 395,0 | 1.623,3 |
| 8 | 2.109,3 | 1.227,6 | 528,5 | 2.124,1 |
| 9 | 1.519,8 | 918,5 | 412,9 | 1.527,2 |
| 10 | 1.441,4 | 871,7 | 379,1 | 1.457,1 |

Run 1–5 dijalankan sebelum benchmark melaporkan rincian per hasil. Target 1.500 ms hanya tercapai pada 4 dari 10 run (median p95 1.514,6 ms). Ke-12 pembeli yang mendapat stok selesai ≤ 530 ms; p95 ditentukan oleh 88 penolakan yang mengantre di 20 worker FPM dan tetap menjalankan pricing serta pembuatan order sebelum rollback. Jangan menurunkan isolasi atau melepas lock reservasi untuk mengejar angka. Sebelum go-live (TASK-039), ulangi benchmark pada VPS staging dan catat CPU, RAM, storage serta `max_children`; bila p95 tetap > 1.500 ms, pilih antara menambah CPU/worker atau menolak lebih awal saat stok habis.

## Regression: production operator tools

TC-ADM-001 / TC-SEC-001 / TC-SEC-002: uji kedua feature flag secara independen, guest, staf biasa dengan explicit grant, superadmin dengan MFA, sesi dicabut/kedaluwarsa, host storefront, OmniDB, mutasi/unduh, penolakan detail payload Horizon, cache-control dan sanitization file log. Jalankan smoke staging lewat HTTPS/Cloudflare Access dan pastikan asset UI tersedia; jangan gunakan data pelanggan nyata.

## TASK-036 — Release security dan aksesibilitas

Jalankan `make test-api` dengan konfigurasi Compose: `StaffLoginTest` (TC-ADM-001 dan TC-AUTH-002), `GoogleIdentityTest` (TC-AUTH-002), `StoredFilesTest` (TC-SEC-001, termasuk grup `integration`), serta `HealthTest`, `JournalTest`, dan `OperatorSafeLogTest` untuk redaksi log. Jangan mengganti tes integrasi penyimpanan dengan disk atau scanner palsu. `make test-web` meliputi regresi status komponen dan nama aksi inbox.

**TC-SEC-002 (browser, data sintetis):**

1. Storefront: pakai Tab/Shift+Tab/Enter dari tautan lewati navigasi ke keranjang. Uji jumlah di luar batas, alamat, pilihan ongkir, harga yang dihitung ulang, dan konfirmasi. Fokus harus terlihat, tetap dapat digunakan selama kalkulasi, dan tiba di hasil sesudah pesanan dibuat.
2. Admin: buka konfirmasi dari keyboard, periksa nama dialog, urutan dan penahanan fokus, tutup dengan Esc dan periksa fokus kembali. Pada tindakan step-up, verifikasi fokus ke password dan umpan balik validasi yang diasosiasikan dengan isian.
3. Notifikasi: uji keadaan loading/kosong/gagal dan coba lagi, filter belum dibaca, tanda baca yang bertahan setelah muat ulang, fokus setelah tombol hilang, dan nama tautan tujuan.
4. Jalankan axe (WCAG A/AA hingga 2.2) pada setiap keadaan utama. Periksa kontras teks dan batas input/fokus secara visual, serta fokus tidak tertutup navigasi mobile. Simpan rekaman/tangkapan layar dan hasil pemeriksaan manual; axe saja bukan bukti konformitas.
