# Deployment dan operasi

Untuk rilis lewat Dokploy, gunakan [runbook produksi: env, Docker commands, smoke test dan rollback](DEPLOY-DOKPLOY.md). Perintah Compose tanpa `-f` pada contoh lokal di bawah **bukan** perintah deploy produksi. Daftar perintah artisan produksi ada di [perintah operasi produksi](PRODUCTION-COMMANDS.md).

## Environment dan network

| Environment | Ingress dan data | Mail, provider dan credential |
|---|---|---|
| Development | Compose di workstation, localhost dan admin.localhost. OmniDB dan Log Viewer hanya pada host admin dengan sesi MFA superadmin. PostgreSQL/Redis internal; MinIO API/console dan Mailpit UI lewat loopback. | Mailpit SMTP 1025, UI 8025, local-only; Google sandbox, fake shipping/payment provider; dummy secrets hanya di env lokal |
| Staging | Hostname terpisah, HTTPS, arsitektur setara produksi, DB/bucket/Redis terpisah. Data sintetis. | Mailpit atau SMTP sandbox allowlist; credential sandbox, jobs aktif |
| Production | snowego.shop dan admin.snowego.shop di edge TLS. DNS/ingress ke Nginx, Nitro → private API upstream. Private network untuk DB, Redis, queue, scheduler, MinIO console dan metrics. | SMTP produksi dengan SPF/DKIM/DMARC; secret references dan IAM terpisah. URL private storage presigned lewat object endpoint HTTPS yang kompatibel dengan Host yang ditandatangani. |

API publik terjangkau same-origin melalui storefront/admin menurut route surface. Probe internal dan console diblokir di edge. TLS edge → upstream harus sesuai trust boundary, HSTS setelah domain siap, Nginx request ID/limits dan forwarded header allowlist. Named volumes lokal, volume data produksi dengan backup off-host. Dokploy/Cloudflare Tunnel merupakan opsi, sesuai Q-08.

## Compose dan environment contract

1. Ingress, api-nginx/PHP-FPM, Nuxt admin, Nuxt storefront, redis dan postgres adalah service terpisah. MinIO menyimpan media dan dokumen, scan service memeriksa quarantine; Mailpit hanya dev/staging sandbox.
2. Init bucket/idempotent policy setelah object storage sehat. Migrate one-shot bergantung DB readiness. API memakai liveness dan readiness berbeda. Worker Horizon dan scheduler memakai digest image sama dengan API. Demo seed hanya untuk dev/staging sintetis.
3. Set APP_KEY, APP_ENV, APP_URL, SESSION_*, SANCTUM_STATEFUL_DOMAINS, TRUSTED_PROXIES, DB_*, REDIS_*, QUEUE_CONNECTION, MAIL_*, S3_*, GOOGLE_*, dan provider references melalui konfigurasi lingkungan. Nitro menggunakan API internal origin dan config publik tanpa secret. Set dev cookie behavior eksplisit, Secure wajib staging/prod.
4. Target perintah development: make setup, make up, make migrate, make test, make lint; make down menjaga volume. Service lokal health checks dan Mailpit UI masuk smoke. Service tidak memakai tag latest, build dan lockfile dikunci.

| Probe | Sinyal dan tindak lanjut |
|---|---|
| API liveness | Process/route hidup; 200 tubuh minimal, restart jika gagal persisten |
| API readiness internal | DB login/migration compatible, Redis ping, private bucket probe; 503 jika dependensi wajib gagal |
| Queue | Horizon supervisor heartbeat, lag/dead letter; alert bila critical lag > 60 detik selama 5 menit (ASSUMPTION) |
| Scheduler / outbox | Heartbeat tiap menit dan oldest unpublished; alert > 3 menit, check lease, queue dan DB |
| SMTP/Mailpit | Dev SMTP/HTTP health dan test email; prod delivery failure / bounce di dashboard |
| Provider dan storage | Latency/error/429, signed object smoke, scanner backlog; fallback manual untuk shipping |
| Bisnis | Payment unreviewed lewat SLA, reservation expired masih aktif, capture/refund mismatch; finance dan operator menerima antrean |

Runbook initial: filter logs berdasarkan request ID dan job ID. Cek DB/Redis/storage probes, Horizon failed jobs dan outbox backlog. Untuk retry, cocokkan event key, DB state dan apakah side effect eksternal sudah terjadi. Replay job only dari objek sumber dengan audit/lease; untuk transfer ambigu cek mutasi sebelum retry. Jadwal default, expiry tiap menit, quote/charge expiry tiap menit, completion tiap jam, rekonsiliasi dan backup harian, polling provider Phase 2 sesuai policy. Horizon queue critical, default, notifications, low memiliki supervisor eksplisit, retry backoff/jitter (default 10s, 60s, 300s), timeout worker lebih pendek dari retry_after. Audit key dan destination disanitasi sebelum log.

### Operasi notifikasi

- Inbox pelanggan ada di **Akun → Notifikasi**. Email challenge auth tidak masuk inbox; tautan/kode sekali pakai tetap terpisah dari payload outbox dan delivery.
- Jalankan `docker compose exec api php artisan notifications:status` untuk jumlah per status, atau tambahkan ID delivery untuk melihat template, jumlah percobaan, waktu pembaruan dan SMTP Message-ID tanpa alamat atau isi pesan. `SENT` berarti SMTP menerima pesan, bukan bahwa pesan masuk kotak masuk tujuan.
- Scheduler memanggil `notifications:dispatch` setiap menit untuk memasukkan ulang intent tertunda yang hilang dari Redis. Penolakan SMTP 4xx dicoba ulang setelah 10, 60, 300 dan 900 detik sesuai siklus scheduler; penolakan permanen dan challenge kedaluwarsa berakhir `FAILED`.
- Putus koneksi atau worker mati saat mengirim dapat menghasilkan `AMBIGUOUS`. Cocokkan Message-ID di Mailpit/log provider sebelum menjalankan `notifications:reconcile <id> sent` bila sudah diterima atau `notifications:reconcile <id> retry` bila dipastikan belum diterima. Jangan kirim ulang bila hasilnya tidak dapat ditentukan. Untuk challenge yang sudah kedaluwarsa, minta challenge baru.
- QA lokal: buat pesanan atau minta verifikasi di akun sintetis, tunggu relay dan worker, lalu cek penerima, subjek dan tautan pada [Mailpit](http://localhost:8025). Cocokkan dengan `notifications:status`; tandai satu notifikasi dibaca di storefront dan pastikan hilang dari filter belum dibaca.

### Admin lokal cepat (tanpa hot reload)

Di stack development yang sudah berjalan, gunakan bundle admin siap pakai untuk mencoba dashboard seperti pengguna. Host dan port tetap sama; Laravel tetap lokal dengan pemeriksaan sesi, MFA, dan izin biasa. Tidak perlu migrasi atau menghapus volume.

```sh
docker compose -f docker-compose.yml -f docker-compose.admin-preview.yml up -d --build --no-deps --wait admin
```

Ulangi perintah itu setelah mengubah frontend, atau kembali ke Vite untuk hot reload langsung: `docker compose -f docker-compose.yml up -d --no-deps --wait admin`. Compose biasa tetap menggunakan mode development; gunakan kedua `-f` setiap kali ingin mempertahankan mode preview saat membuat ulang stack.

Untuk mengukur waktu render, request frontend dan latensi API secara terpisah, gunakan [skill admin-performance](../.agents/skills/admin-performance/SKILL.md).

### Operasi file (TASK-003)

- Development: `docker compose build api`, `docker compose run --rm --no-deps minio-init`, `docker compose run --rm migrate`, lalu `docker compose up -d --wait`. Perintah init juga memperketat policy bucket lama. Sediakan RAM untuk database signature ClamAV (disarankan 4 GiB untuk scanner); jangan publish port 3310. Mount signature volume dan izinkan outbound FreshClam. Pantau health, usia signature dan pembaruan image.
- Produksi: pisahkan bucket, batasi principal aplikasi ke kedua bucket, blokir semua public access untuk bucket privat, izinkan hanya `GetObject` pada `published/*` di bucket publik; jangan izinkan listing anonim. `S3_DOWNLOAD_ENDPOINT` adalah origin S3 yang dapat dicapai browser (HTTPS di produksi), bukan URL bucket. Host/port/path tidak boleh diganti sesudah penandatanganan.
- Scheduler mengklaim sampai 25 baris per menit (`files:dispatch-scans`); Horizon memindai di antrean `default`. Cek `SELECT status,count(*),min(created_at) FROM stored_files WHERE status IN ('QUARANTINED','SCANNING') GROUP BY status`. Bila backlog bertambah, cek log ClamAV, Redis dan Horizon. Setelah layanan pulih, lease 10 menit yang lewat dikirim ulang; jangan mengubah status ke READY secara manual.
- `files:prune` harian membersihkan objek privat tak terpakai berumur >24 jam di `quarantine/` dan `ready/`, termasuk sisa dari transaksi yang batal. Tidak menyentuh objek aktif maupun prefix lain. Jangan pasang lifecycle berbasis umur saja pada prefix aktif.

## Pipeline dan release

**Operasi TASK-002:** jalankan `docker compose run --rm migrate` sebelum worker/scheduler memakai skema baru, lalu `docker compose restart horizon scheduler`. Cek `docker compose exec api php artisan schedule:list` dan `docker compose exec api php artisan horizon:status`. Relay dan reconciler berjalan tiap menit, hingga 100 klaim per proses. Event yang gagal enqueue dicoba ulang setelah lease satu menit; receipt yang hilang dari Redis dicoba ulang setelah 15 menit. Periksa backlog dengan `SELECT count(*), min(occurred_at) FROM outbox_events WHERE published_at IS NULL`.

Untuk receipt `FAILED`, gunakan `docker compose exec api php artisan queue:failed`. Periksa exception, event dan handler, perbaiki penyebab, lalu `docker compose exec api php artisan queue:retry <uuid>`. Reconciler tidak mengulang `FAILED` tanpa keputusan operator. Receipt `COMPLETED` membuat job duplikat menjadi no-op.

| Tahap | Gate |
|---|---|
| Pull request | Pint, Larastan, lint/typecheck kedua frontend, Pest PostgreSQL test, OpenAPI drift, dependency/image scan |
| Build | Build image API, admin dan storefront sekali, publish digest dan manifest; no build secret di layer akhir |
| Staging | Apply migration pada data sintetis, smoke login/checkout/worker/storage, E2E, concurrency, demo restore |
| Production preflight | Approve artifact, cek health dan kapasitas, ambil backup/checkpoint, cek kompatibilitas versi |
| Release | Expand migration → deploy API/workers/Nitro → refresh pods/container → smoke probes dan satu journey terkontrol → canary/monitor bila tersedia |
| Rollback | Jika runtime regression, redeploy digest sebelumnya yang kompatibel dengan expanded schema; pause affected jobs bila belum kompatibel. Jangan otomatis down-migrate data produksi. Destructive contract migration dipisah setelah data dan rollback window selesai. |

## Menjalankan TASK-006 dan alat operator lokal

- Setelah pull, jalankan `docker compose build`, `docker compose run --rm --no-deps api composer install --no-interaction`, `docker compose run --rm migrate`, lalu `docker compose up -d`. Jangan hapus volume. `web-deps` menjalankan `npm ci` saat lockfile/manifest atau versi Node berubah, sebelum admin dan storefront mulai.
- Pada Docker lokal, admin dan storefront memakai volume `node_modules` bersama. Jika lockfile berubah saat salah satu dev server aktif, hentikan keduanya (`docker compose stop admin storefront`), lalu jalankan `docker compose up -d --build admin storefront`. Jika Nitro sudah menampilkan `ENOENT` tetapi modulnya ada setelah `web-deps` selesai, restart dev server yang masih memakai cache lama; tidak perlu menghapus volume atau database.
- Untuk login Google, buat OAuth client **Web application**. Isi `GOOGLE_CLIENT_ID` dan `GOOGLE_CLIENT_SECRET` hanya pada environment runtime. Authorized redirect URI harus **persis** `APP_URL` ditambah `/api/v1/auth/google/callback`; contoh port 8080: `http://localhost:8080/api/v1/auth/google/callback`. Gunakan HTTPS di produksi. Email yang sama tidak cukup untuk menautkan akun: pemilik harus masuk dan membuktikan password; jika tidak punya password, reset lalu mulai ulang.
- OmniDB (`/db`) dan Log Viewer (`/log-viewerx`) hanya tersedia di host admin development melalui **Profil** setelah login superadmin + MFA. Alias storefront dihapus. Kredensial OmniDB hanya untuk login kedua di dalam OmniDB, bukan akses edge. Viewer hanya membaca log aplikasi; unduh dan hapus ditolak. Pertahankan binding loopback.
- **Profil → Horizon** (`/horizon`) menampilkan statistik antrean Laravel pada host admin lokal, bukan konsol Docker. Haknya hanya-baca: retry job, mutasi tag dan batch ditolak. Di produksi halaman dan API Horizon nonaktif secara default; worker tetap berjalan. Akses agregat read-only dan Log Viewer metadata dapat diaktifkan secara terpisah sesuai [runbook Dokploy](DEPLOY-DOKPLOY.md#operator-tools-production-opt-in). Untuk mengaktifkan sesudah pull: `docker compose exec api php artisan db:seed --class=OperatorToolsPermissionsSeeder --force`, `docker compose up -d --force-recreate --no-deps edge`, lalu build ulang admin jika memakai admin-preview, dan refresh sesi. Jalankan scheduler untuk merekam snapshot metrik setiap lima menit; grafik tidak mengisi riwayat sebelum snapshot pertama. Tidak ada migrasi atau port baru.

## Login staf dan superadmin pertama

Tidak ada akun atau password superadmin bawaan. Setelah pull, jalankan ini di direktori proyek (ganti email contoh):

```sh
docker compose run --rm migrate
docker compose up -d
docker compose restart horizon scheduler
docker compose exec api php artisan staff:invite nama@example.test --role=super_admin
```

Buka [Mailpit](http://localhost:8025), ikuti **Aktifkan akun staf**, lalu buat dan konfirmasi kata sandi. Pindai QR menggunakan aplikasi authenticator pada perangkat lain dan masukkan kode enam digit dari aplikasi. QR dibuat langsung di browser; jangan bagikan tangkapan layarnya. Simpan kode pemulihan yang hanya ditampilkan sekali. Buka [login admin](http://admin.localhost:8080/login) dan masuk dengan kata sandi serta **kode berikutnya**. Pastikan `ADMIN_URL` dan `SANCTUM_STATEFUL_DOMAINS` di environment sesuai host dan port. Undangan kedaluwarsa setelah satu jam; ulangi perintah dengan role yang sama untuk mengirim pengganti.

Untuk staf biasa gunakan `--role=admin`, atau undang melalui **Administrasi → Pengguna**. Mutasi keamanan meminta password dan TOTP baru; kode pemulihan tidak berlaku untuk konfirmasi ini. SMTP selain Mailpit harus dikonfigurasi di produksi.

### Akun demo per role staf (lokal)

Setelah migrasi, jalankan `docker compose exec api php artisan db:seed --class=StaffDemoUsersSeeder`. Seeder opsional ini tidak dijalankan oleh `make seed` atau saat deploy. Hanya environment `local` dan `testing` yang diizinkan.

Setiap role Spatie `web`, termasuk role kustom, mendapat satu undangan ke `<kode_role>@staff.snowego.test`. Contoh: `super_admin@staff.snowego.test`, `admin@staff.snowego.test`, dan `finance@staff.snowego.test`. Role lama dengan kode di luar format admin memakai `role-<id>@staff.snowego.test`. Alamat dicetak oleh perintah. Buka email di [Mailpit](http://localhost:8025) untuk membuat password dan mengaktifkan MFA seperti panduan di atas; tidak ada password demo bersama untuk staf.

Jalankan ulang setelah menambah role. Email yang sudah terdaftar dilewati, termasuk akun nonaktif atau akun yang role-nya telah diubah; tidak ada perubahan password, MFA, role, atau tautan undangan. Untuk undangan **kedaluwarsa**, kirim ulang secara eksplisit, misalnya `docker compose exec api php artisan staff:invite finance@staff.snowego.test --role=finance`.

### Manajemen staf dan role

Setelah memperbarui kode, jalankan `docker compose run --rm migrate` lalu `docker compose exec api php artisan db:seed --class=PermissionSeeder --force`. Seeder ini tidak mengganti grant role yang sudah ada. Jika memakai mode admin preview, bangun ulang bundle seperti langkah preview di bawah.

**Pengguna** hanya menampilkan staf internal. Cari berdasarkan nama atau email, undang staf dan pilih role, ubah nama/role, nonaktifkan akun atau cabut semua sesi. Tidak ada hapus permanen atau kolom organisasi: Snowego memisahkan pelanggan dan tidak menggunakan struktur cabang CrowdFunding.

**Role & Izin** mengadaptasi katalog CrowdFunding ke seeder per fitur Snowego, bukan menyalin role fundraising. Pilih bagian, resource, kemudian aksi. Nama izin berasal dari seeder Spatie, tidak dapat dibuat lewat formulir. Staf hanya dapat memberikan izin yang dimilikinya. Role `super_admin` dilindungi; Log Viewer dan OmniDB tidak ada dalam pilihan izin. Mengubah grant role mengeluarkan anggotanya dari sesi lama. Role bawaan atau yang masih memiliki anggota tidak dapat dihapus.

Saat deploy fitur baru, jalankan migrasi lalu `php artisan db:seed --class=PermissionSeeder --force` sebelum membuka traffic. Seeder permission ini tidak membuat user atau data demo. Bila nama `super_admin` sudah dipakai role non-sistem, seeder berhenti tanpa mempromosikan anggotanya: periksa anggota dan ubah nama role lama sebelum melanjutkan.

### Mengaktifkan Setting akun staf

Setelah memperbarui kode, jalankan `docker compose run --rm migrate` lalu `docker compose exec api php artisan db:seed --class=PermissionSeeder`. Muat ulang worker (`docker compose restart horizon scheduler`) dan build ulang admin sesuai mode lokal. Ini tidak mengubah kredensial atau mematikan MFA pada akun lama.

Buka **Profil → Setting**. Jika staf biasa perlu mengubah akunnya, berikan `admin.profile.view` dan hanya [izin aksi yang diperlukan](07-ADMIN-MENU-MATRIX.md) lewat **Administrasi → Role & Izin**. Untuk ganti email, salin kode yang dikirim ke alamat baru (di development: Mailpit). Jangan hapus entri authenticator setelah mematikan MFA **saat login**; kode tetap diperlukan saat mengubah kredensial.

## Backup, restore dan disaster recovery

Baseline usulan RPO 24 jam dan RTO 4 jam. Snapshot/pg_dump konsisten harian dan backup sebelum migrasi risiko tinggi, repositori off-host terenkripsi, retention 14 harian dan 3 bulanan (ASSUMPTION). Simpan object versioning/replica dan manifest file keys, serta versi env/secret refs secara terpisah. Redis disposable untuk cache; outbox PostgreSQL dan idempotency ledger memungkinkan rekonstruksi queue kritis. Gunakan PITR jika target RPO lebih ketat. Private bucket backup tunduk pada kebijakan retensi dan akses yang sama.

- Isolasi aplikasi write dan worker; simpan bukti/log serta tentukan restore point bersama operator dan finance.
- Restore PostgreSQL, object version yang berkaitan dan key enkripsi dengan izin recovery di jaringan terisolasi.
- Validasi FK, ledger versus inventory balance, allocations versus payment/refund bank records, private object checksum/signed access dan smoke seluruh cara beli.
- Cocokkan transaksi manual/provider sejak restore point sebelum menerima traffic. Pulihkan antrean dari outbox/failed delivery dengan dedup dan aktifkan worker bertahap.
- Alihkan traffic setelah rekonsiliasi dan review; catat waktu RTO, data gap RPO dan tindakan follow-up. Uji restore tiap kuartal dan sebelum go-live.

### Hasil latihan disposable

30 November 2026, data sintetis, tanpa akses VPS live. Sumber dibekukan sebelum `pg_dump -Fc` dan snapshot volume MinIO single-node yang dihentikan. Arsip cold disimpan terpisah dari volume sumber; checksum SHA-256 keduanya diverifikasi. PostgreSQL dipulihkan dengan `pg_restore --exit-on-error --single-transaction` ke database kosong; MinIO ke **volume kosong** dengan image yang sama. Redis tidak dipulihkan dari backup. Kunci dan izin di sini hanya untuk QA.

| Pemeriksaan | Bukti latihan |
|---|---|
| Titik pemulihan | Umur checkpoint pada insiden simulasi **0,97 detik**. Marker yang ditulis sesudah backup tidak ikut kembali; tidak ada kehilangan pesanan sebelum checkpoint. |
| Waktu pemulihan | **15,92 detik** dari insiden simulasi sampai restore, rekonsiliasi, replay dan smoke selesai. Target sudah dipersiapkan. Ini bukan SLA produksi, tidak mencakup penyediaan host, pengambilan kunci atau transfer backup off-host. |
| Data dan akses | FK tervalidasi; saldo stok sama dengan ledger; alokasi preorder selesai dan dibayar. Total capture Rp1.275.150 dan refund Rp5.000. Snapshot pembayaran bisa didekripsi. SHA-256 22 objek privat dan 8 sampul cocok, dua versi objek uji dengan ID dan ETag yang sama pulih. Bukti transfer: URL tanpa tanda tangan 403, URL bertanda tangan 200 dan checksum cocok. |
| Antrean dan transaksi | Satu event belum terbit dan satu failed job dipulihkan lewat `outbox:relay` dan `queue:retry <uuid>`. Setelah worker, 19 receipt selesai, 9 invoice menghasilkan tepat 9 PDF, tidak ada failed job. Pada DB hasil restore, buat checkout RTS, checkout PO, dan request order sampai pengiriman di transaksi uji yang di-rollback. Tidak ada transfer, email atau pengiriman nyata. |
| Health dan migrasi | Readiness berubah 200→503→200 saat Redis dihentikan/dijalankan dan saat database menolak/menerima koneksi. Rekonsiliasi lulus lagi setelah restart PostgreSQL terpisah dengan volume persisten. Rollback/re-apply satu migrasi notifikasi diuji **di DB katalog terpisah dengan tabel notifikasi kosong**, bukan strategi rollback data produksi. |

Untuk memeriksa ulang dataset `TrialOperationsSeeder`, bandingkan output [`check-trial-restore.php`](../infrastructure/qa/check-trial-restore.php) sebelum dan sesudah restore (sebelum melanjutkan worker). Contoh: `docker compose exec -T api php < infrastructure/qa/check-trial-restore.php` dari root repo, dengan API QA berada di direktori kerja Laravel. Script hanya menerima `APP_ENV=testing`, DB `qa_trial_source` atau `qa_trial_restore`, memakai transaksi read-only, dan keluar nonzero bila data berbeda dari ekspektasi. Arahkan DB, Redis, kedua bucket, dan signing endpoint ke **lingkungan disposable**; signing endpoint harus dapat dijangkau dari API QA.

Jangan salin isi container MinIO yang berjalan sebagai backup produksi: periksa bahwa **volume persisten yang benar** terambil, beserta versi, metadata, IAM, dan marker readiness. Dalam latihan, arsip dari container dengan `/data` berupa tmpfs menjadi kosong setelah stop. Checksum arsip saja tidak membuktikan arsip berisi data. Gunakan mekanisme backup konsisten sesuai topologi object store; buktikan dengan restore terisolasi. Backup off-host terenkripsi, pemulihan kunci melalui prosedur operator dan pengiriman alert ke PIC belum diverifikasi pada infrastruktur rilis.

### Keputusan go-live

**Persetujuan PO tercatat; cutover produksi masih ditahan.** Pada 1 Desember 2026 pukul 05.10 WIB, Fatharoni (PO) menyatakan “untuk golive saya setujui” dalam [sesi review](https://app.devin.ai/sessions/563df3d8a1714b25856729ee2df0b242). Persetujuan ini tidak menutup keputusan kebijakan transaksi, menggantikan bukti staging, atau mengizinkan perubahan pada VPS live yang terpisah.

**Keputusan 30 November 2026 — TASK-038:** verifikasi staging dilewati untuk iterasi ini karena tidak ada host QA terpisah. Hanya latihan lokal di atas yang lulus; kemampuan memulihkan backup staging terenkripsi dari luar host belum terbukti. Keputusan ini tidak mengubah syarat go-live TASK-039 atau hasil uji kapasitas checkout TASK-037.

| Pemilik keputusan | Bukti yang harus diarsipkan sebelum go-live | Status |
|---|---|---|
| PO & Finance | [Q-01–Q-04](01-BRD.md#asumsi-dan-pertanyaan-terbuka): IDR saja, reservasi 60 menit, verifikasi dan review terlambat tanpa batas, biaya impor/EMS per item sebelum kirim, retur 48 jam, semua refund lewat review. Siklus Ready Stock, Preorder, Request Order dan retur/refund lulus trial ([PR #98](https://github.com/FathaAdillah/Snowgo2/pull/98)). | Diputuskan Fatharoni, 2 Desember 2026 |
| Gudang | Lokasi asal di Inventori → Gudang; SLA dispatch `orders.dispatch_sla_hours` di Pengaturan Toko, pesanan lewat SLA ditandai di daftar pesanan admin. | Diputuskan Fatharoni, 2 Desember 2026 |
| Platform | Backup harian PostgreSQL di Dokploy dan restore drill lulus (lihat di bawah). p95 checkout 4/10 run diterima PO sebagai risiko; ukur ulang di VPS pada minggu pertama. Pengingat cukup di panel Dokploy, tanpa alarm ke PIC. | Diterima Fatharoni, 2 Desember 2026; salinan masih satu host |
| PO | Persetujuan bisnis untuk go-live. Revisi rilis = SHA commit `master` yang dipasang sebagai tag image `ghcr.io/fathaadillah/snowgo2/*`; rollback = deploy ulang tag sebelumnya. Produksi saat ini menjalankan `1ac9019`. PIC rilis dan rollback: Fatharoni. | Disetujui Fatharoni, 1–2 Desember 2026 |

**Backup Dokploy (2 Desember 2026).** Compose `Ecommerce/app` punya backup `postgres` → database `snowego`, jadwal `0 19 * * *` (02.00 WIB bila host UTC), simpan 14 file terakhir, tujuan `snowgo-minio-backups` (bucket `snowgo-backups` di MinIO `MinIO/minio`, dijangkau Dokploy lewat alias `snowgo-backup-s3` di `dokploy-network`). Backup manual pertama 117 KiB; restore lewat Dokploy ke database sementara `snowgo_restore_drill` selesai dalam 35 detik dengan 112 tabel, 7 pesanan dan 5 user, sama dengan sumber, lalu database sementara dihapus. RPO 24 jam. Status dan riwayat backup dilihat di tab Backups Dokploy.

**Risiko yang masih terbuka:** MinIO berada di VPS yang sama, jadi backup ini melindungi dari kerusakan data atau salah hapus, tetapi tidak dari hilangnya VPS. Tambahkan destination S3 di luar host bila tersedia. Object privat (bukti bayar/retur) belum ikut backup Dokploy.

[Arsitektur](03-TECH-STACK-ARCHITECTURE.md) · [Testing](09-TESTING-STRATEGY.md) · [Task tracker](11-TASK-PROGRESS-TRACKER.md)

## Sinkronisasi wilayah Indonesia

Sumber TASK-008: [API Wilayah Indonesia v2](https://fathaadillah.github.io/api-wilayah-indonesia/v2/provinces.json), diterbitkan dari [repo referensi](https://github.com/FathaAdillah/api-wilayah-indonesia). Pembeli membaca PostgreSQL, bukan GitHub Pages. Sinkronisasi dilakukan eksplisit oleh operator; `migrate` dan `db:seed` tidak menghubungi layanan luar.

```sh
docker compose exec api php artisan migrate
docker compose exec api php artisan db:seed --class=PermissionSeeder
```

**Untuk mencoba satu cabang**, jalankan dari atas ke bawah. Setiap perintah mengambil **satu** daftar dari host tersebut, tanpa API key. Perintah pertama tidak otomatis mengimpor kecamatan seluruh Indonesia.

```sh
docker compose exec api php artisan geography:sync-wilayah --parent=ID
docker compose exec api php artisan geography:sync-wilayah --parent=11
docker compose exec api php artisan geography:sync-wilayah --parent=11.01
```

Ketiganya mengambil `provinces.json`, `regencies/11.json`, dan `districts/11.01.json`. Periksa `GET /api/v1/regions?parent=11.01&kind=DISTRICT`: Bakongan berkode `11.01.01`. `CITY` mencakup kabupaten maupun kota; `DISTRICT` adalah kecamatan. Desa, kode pos, koordinat, dan poligon tidak diimpor.

**Untuk seluruh Indonesia**, unduh satu [arsip branch publikasi `gh-pages`](https://github.com/FathaAdillah/api-wilayah-indonesia/archive/refs/heads/gh-pages.zip) (atau arsip SHA tertentu agar dapat direproduksi). Ekstrak di luar checkout Snowgo2. Dari hasil ekstraksi gunakan direktori `v2` yang berisi `stats.json`, `provinces.json`, `regencies/`, dan `districts/`. Contoh bila direktori tersebut tersedia sebagai `./v2` dan tujuan di container belum ada:

```sh
docker compose cp ./v2 api:/tmp/wilayah-v2
docker compose exec api php artisan geography:sync-wilayah --snapshot=/tmp/wilayah-v2
```

Snapshot divalidasi menurut relasi, jumlah per level dan tanggal publikasi sebelum commit. Kegagalan tidak menerapkan sebagian data. Sinkronisasi mempertahankan arsip lokal dan tidak menghapus kode yang tidak lagi dikirim sumber; tinjau perubahan administratif sebelum menonaktifkan wilayah. Impor ulang data identik melaporkan `Changed regions: 0`, tanpa audit/event tambahan.

**Impor CSV oleh staf:** unggah melalui `POST /api/v1/admin/files` dengan `owner_type=staging`, `owner_ref=regions`, `collection=region_import` dan file UTF-8 (maks. 5 MiB, 20.000 baris). Perlu `foundation.file.create` dan `geography.region.import`. Tunggu pemeriksaan antivirus: status file dapat dibaca dengan `foundation.file.view`. Kirim `{"file_id":"<ULID>"}` ke `POST /api/v1/admin/region-imports` dengan `Idempotency-Key` baru; `202` berarti perubahan sudah tersimpan. File harus milik pengunggah dan `READY`; staging berumur lebih dari sehari dibersihkan oleh scheduler harian.

```csv
kind,code,name,parent_code,active
COUNTRY,ID,Indonesia,,1
PROVINCE,11,Aceh,ID,1
CITY,11.01,Kabupaten Aceh Selatan,11,1
DISTRICT,11.01.01,Bakongan,11.01,1
```

CSV memakai `1`/`0` untuk aktif/arsip dan boleh tidak berurutan. Kode duplikat, induk salah tingkat, atau penonaktifan induk yang masih memiliki anak aktif membatalkan seluruh impor. Izin baru untuk role yang sudah ada diberikan secara eksplisit melalui **Role & Izin**, bukan ditambahkan kembali oleh reseed.

## Mengaktifkan API akun pelanggan

Sesudah pull TASK-009, jalankan `docker compose exec api php artisan migrate`, lalu `docker compose exec api php artisan db:seed --class=PermissionSeeder`. Tidak perlu membuat ulang akun atau build frontend. Sinkronkan minimal satu **kecamatan** sebelum mencoba membuat alamat; data provinsi saja belum cukup.

Pada role baru, `admin` dan `customer_service` memperoleh izin ringkasan dan alamat, sedangkan `order_staff` hanya ringkasan. Untuk role lama pilih izin `customers.customer.view` (daftar, detail, aktivitas) dan, hanya bila diperlukan, `customers.customer.pii_view` (alamat lengkap) di **Role & Izin**. Reseed tidak memulihkan izin yang sengaja dicabut. Belum ada menu Customers baru di admin.

## Mengaktifkan katalog (TASK-010)

Sesudah deploy API, jalankan migrasi dan `PermissionSeeder` seperti di atas. Identitas produk TASK-009 tetap memakai ID yang sama; produk lama berstatus PUBLISHED kembali menjadi DRAFT sampai memiliki kategori dan varian aktif. Wishlist tidak dihapus. Tidak ada perubahan storefront.

Untuk role yang sudah ada, berikan izin Catalog yang diperlukan di **Role & Izin**. Seeder tidak mengembalikan izin yang pernah dicabut. Jalankan ulang worker Horizon dengan kode baru dan pastikan scheduler/relay berjalan untuk publikasi serta pencabutan media. `S3_PUBLIC_URL` harus menunjuk bucket katalog yang dapat dibaca browser, bukan bucket privat.

## Mengaktifkan inventori (TASK-011)

Jalankan `docker compose exec api php artisan migrate --force` dan `docker compose exec api php artisan db:seed --class=PermissionSeeder --force`. Untuk role yang sudah ada, pilih izin inventori yang diperlukan di **Role & Izin**. Seeder tidak mengubah grant lama.

Lewat API admin, buat alasan aktif di domain `inventory`, siapkan satu kecamatan aktif dan SKU aktif, lalu buat gudang. Gudang aktif pertama otomatis menjadi default. Untuk mengganti default, buat gudang lain dengan `is_default:false` lalu PATCH gudang itu dengan `is_default:true`. Gudang yang masih memiliki stok tidak dapat diarsipkan.

Kirim `POST /api/v1/admin/stock-receipts` (`INITIAL` untuk saldo pembuka, `PURCHASE` untuk penerimaan berikutnya), dengan `Idempotency-Key` baru per transaksi fisik, bukan per retry. Saldo berubah lewat ledger; jangan isi `on_hand` langsung. `GET /api/v1/admin/stock-levels?low_stock=true` memilih level dengan `available <= reorder_point` (default 0); filter `warehouse` memakai kode gudang. Adjustment langsung `APPLIED` tanpa draft. Reservasi/dispatch, transfer dan layar admin tidak diaktifkan oleh migrasi ini.

Setelah backend TASK-011 aktif, perbarui frontend admin untuk menampilkan **Inventori → Gudang, Saldo Stok, Mutasi, Penerimaan & Koreksi**. Pada mode admin preview lokal, jalankan `docker compose -f docker-compose.yml -f docker-compose.admin-preview.yml up -d --build --no-deps --wait admin`, lalu muat ulang dashboard. Tidak perlu migrasi atau seeder tambahan untuk keempat layar ini.

## Mengaktifkan reservasi stok (TASK-012)

Setelah pull, jalankan:

```sh
docker compose exec api php artisan migrate --force
docker compose exec api php artisan db:seed --class=PermissionSeeder --force
docker compose restart scheduler
docker compose -f docker-compose.yml -f docker-compose.admin-preview.yml up -d --build --no-deps --wait admin
```

Superadmin langsung mendapat menu **Inventori → Reservasi**. Untuk role lama, berikan `inventory.reservation.view` lewat **Role & Izin**; seeder tidak mengubah grant yang sudah ada. Halaman ini baca-saja dan akan kosong sampai checkout menghasilkan reservasi.

`StockReservations` adalah port internal: pemanggil mengunci order, memvalidasi sumber (checkout, bukti valid pertama, capture verified, pembatalan atau dispatch), lalu memanggil port dalam transaksi bisnis yang sama. Fitur ini belum membuka checkout atau memproses pembayaran. Tabel Orders baru hanya berisi identitas pemilik stok; state, nominal dan snapshot lengkap ditambahkan pada task Orders. Capture terlambat ditolak; jalur rekonsiliasi milik Payments (TASK-023).

Scheduler menjalankan `inventory:expire-holds` setiap menit. Klaim yang ditinggalkan dapat diambil lagi setelah 60 detik. Untuk mengejar backlog, perintah aman diulang. Setelah ada histori reservasi, jangan rollback skema ledger: pulihkan dari backup atau perbaiki maju tanpa menghapus histori.

## Mengaktifkan keranjang pelanggan (TASK-013)

Setelah pull, jalankan `docker compose exec api php artisan migrate --force`. Tidak perlu seeder izin atau build frontend: keempat endpoint hanya mengizinkan pelanggan terverifikasi mengakses keranjangnya sendiri. Tidak ada menu admin baru.

`GET /api/v1/cart` tidak membuat baris di database. Gunakan `version` dari respons terakhir untuk setiap mutasi; pada `409 VERSION_CONFLICT`, muat ulang keranjang sebelum pelanggan mengedit lagi. Penawaran RTS memakai stok gudang default. Keranjang bisa membaca penawaran PO terbuka, tetapi pembuatan dan pengelolaan kampanye baru tersedia di TASK-017. Tidak ada stok atau kuota yang ditahan oleh keranjang.

## Mengaktifkan checkout pelanggan (TASK-014)

Setelah pull, jalankan `docker compose exec api php artisan migrate --force` dan `docker compose restart scheduler`. Tidak perlu seeder izin atau build frontend: ketiga endpoint baru khusus pelanggan terverifikasi. Belum ada layar checkout, tagihan bank, atau UI untuk mengelola tarif. Tidak ada tarif contoh di produksi.

1. Kirim `cart_version` dan `address_id` ke `POST /api/v1/checkout/previews`. Untuk RTS, diperlukan gudang default dengan stok dan tarif manual aktif antara kecamatan gudang dan alamat pelanggan. Tanpa tarif, respons `409 NO_SHIPPING_RATE`, bukan gratis. Untuk PO saja tidak perlu tarif.
2. Untuk RTS, pilih `shipping_quote_id` dari daftar dan kirim preview lagi dengan pilihan itu. `quote_hash` hanya tersedia untuk pilihan akhir, berlaku paling lama 15 menit. Ongkir PO ditagih belakangan. Pajak dihitung half-up per baris; untuk DP, pajak awal dihitung atas bagian yang ditagih sekarang.
3. Kirim input preview akhir beserta `quote_hash` ke `POST /api/v1/checkout` dengan `Idempotency-Key`. Bila koneksi putus, ulangi dengan key/payload yang sama. Jika quote berubah atau kedaluwarsa, tampilkan preview baru dan gunakan key baru setelah pembeli mengonfirmasi. `GET /api/v1/checkouts/{id}` mengambil nomor pesanan dan invoice awal milik pelanggan.

Tenggat pembayaran awal 24 jam (asumsi MVP), terpisah dari masa berlaku quote. Jangan aktifkan penjualan live sebelum lifecycle pesanan, kuota PO, pembayaran dan rekonsiliasi tersedia. Jika ada histori transaksi, gunakan backup atau perbaikan maju, bukan rollback yang menghapus snapshot.

Jika kelas pajak produk diarsipkan, checkout ditolak sampai staf menetapkan kelas aktif atau melepas penugasannya. Produk tanpa kelas pajak tetap memakai tarif default 0; invoice lama tidak dihitung ulang.

## Mengaktifkan API pesanan (TASK-015)

```sh
docker compose exec api php artisan migrate --force
docker compose exec api php artisan db:seed --class=PermissionSeeder --force
docker compose restart scheduler
docker compose exec api php artisan orders:reconcile-expired-stock
```

Perintah rekonsiliasi aman diulang: hanya pesanan RTS lama yang belum dibayar dan seluruh reservasinya sudah `EXPIRED` yang ditutup; tidak mengubah saldo stok. Kedaluwarsa baru diproses atomik oleh scheduler.

Tidak perlu build frontend: belum ada halaman pesanan baru. Seeder tidak menambah hak ke role lama. Di **Role & Izin**, berikan `orders.order.view` untuk membaca; untuk membatalkan atau menyelesaikan, tambahkan `orders.order.manage` dan masing-masing `orders.order.cancel` atau `orders.order.complete`. Superadmin tetap wajib login. Untuk pembatalan pelanggan, buat minimal satu kode alasan aktif dengan domain `orders` melalui API referensi.

Belum ada pemrosesan pembayaran, refund, dispatch, atau konfirmasi delivery dari kurir. Jangan menandai pesanan lunas/terkirim lewat SQL: producer pembayaran, tracking, dispute dan scheduler auto-completion menyusul. Setelah ada transaksi nyata, perbaiki maju atau pulihkan backup; rollback migrasi menghapus bukti aksi dan data penghalang transisi.

## Mengaktifkan checkout siap kirim (TASK-016)

Setelah pull, jalankan `docker compose exec api php artisan migrate --force` sebelum melayani checkout dengan kode baru. Tidak ada izin, seeder, atau build frontend baru. Pada detail pesanan, `checkout_shipping` menunjukkan ongkir dan ETA saat pembelian; nama kurir dan kode layanan tersedia untuk checkout baru, bukan hasil rekonstruksi dari master untuk order lama. Belum ada pembayaran atau dispatch. Setelah transaksi nyata, jangan rollback migrasi ini: rollback menghapus nama kurir dan kode layanan historis.

## Mengaktifkan kampanye preorder (TASK-017)

```sh
docker compose exec api php artisan migrate --force
docker compose exec api php artisan db:seed --class=PermissionSeeder --force
docker compose restart scheduler
```

Tidak perlu build frontend: ini API, belum ada menu kampanye. Seeder tidak mengubah grant role yang sudah ada. Melalui **Role & Izin**, berikan `preorders.campaign.view` untuk membaca dan `preorders.campaign.manage` beserta izin aksi yang diperlukan untuk menulis ([matriks](07-ADMIN-MENU-MATRIX.md)).

Scheduler membuka/menutup kampanye menurut jam PostgreSQL dan melepas alokasi kedaluwarsa milik pesanan yang belum dibayar serta tidak ditahan untuk review. Kedua perintah `preorders:advance-windows` dan `preorders:expire-holds` aman dijalankan ulang. Checkout tetap memeriksa waktu meskipun scheduler terlambat.

Penambahan kuota tidak menambah stok gudang. Perubahan SKU penawaran di PATCH adalah upsert; SKU yang tidak dikirim tetap ada. Gunakan kuota nol untuk menutup penawaran yang belum dialokasikan. Alokasi terkonfirmasi tetap memakai kuota historis. Jangan mengubah invoice lewat SQL: konfirmasi alokasi adalah port internal settlement, bukan endpoint untuk mengakui transfer. Penerimaan/shortage pemasok, pelunasan dan refund belum termasuk.

## Mengaktifkan batch pengadaan (TASK-018)

```sh
docker compose exec api php artisan migrate --force
docker compose exec api php artisan db:seed --class=PermissionSeeder --force
docker compose -f docker-compose.yml -f docker-compose.admin-preview.yml up -d --build --no-deps --wait admin
```

Buka **Commerce → Batch Pengadaan**. Superadmin tetap login; untuk role lama tambahkan `procurement.batch.view` lewat Role & Izin. Aksi tulis juga membutuhkan `procurement.batch.manage` dan izin aksi dari [matriks](07-ADMIN-MENU-MATRIX.md). Daftarkan kode alasan aktif domain `procurement` untuk pembatalan dan kekurangan final.

Pilihan item hanya berisi alokasi PO terkonfirmasi pada kampanye IN_PROCUREMENT/FULFILLING atau item request yang sudah dikonversi dan dibayar awal. Daftar kosong sebelum ada unit yang layak adalah normal. Alur pengajuan/konversi request, settlement transfer, tagihan lanjutan dan pembayaran refund tetap milik task masing-masing. Jangan mengubah status pembayaran manual untuk membuat data muncul.

Rollback migrasi batch hanya diizinkan sebelum batch pertama dibuat. Sesudah itu rollback aplikasi tanpa menghapus skema; perbaiki data melalui migrasi lanjutan agar histori tetap terhubung ke order dan hold refund.

## Mengaktifkan Request Order (TASK-019)

```sh
docker compose exec api php artisan migrate --force
docker compose exec api php artisan db:seed --class=PermissionSeeder --force
docker compose -f docker-compose.yml -f docker-compose.admin-preview.yml up -d --build --no-deps --wait admin
```

Setelah login, superadmin dapat membuka **Commerce → Request Order**. Untuk role lama, berikan `request_orders.request.view` lewat **Role & Izin**; seeder tidak menimpa grant yang sudah disesuaikan. Untuk menulis, tambahkan `request_orders.request.review` dan izin aksi yang diperlukan dari [matriks](07-ADMIN-MENU-MATRIX.md). Izin membalas pelanggan dan menulis catatan internal terpisah. Siapkan kode alasan aktif domain `request_orders` di master alasan untuk pembatalan pelanggan.

Antrean kosong sebelum ada pengajuan. Pelanggan terverifikasi mengajukan item melalui API, lalu mengunggah lampiran ke `POST /files` dengan `owner_type=request_order`, `owner_ref` nomor request, dan `collection=request_attachment`. Aktifkan layanan file privat, scanner dan worker seperti pada TASK-003. Lampiran milik pengajuan pelanggan, bukan catatan staf. Staf memerlukan `foundation.file.view` untuk melihat metadata dan `foundation.file.download` untuk mengunduh file yang berstatus `READY`. Tautan bertanda tangan berlaku lima menit.

Rollback migrasi hanya sebelum ada item atau pesan. Sesudah dipakai, rollback aplikasi tanpa menghapus skema. Penawaran dan konversi menunggu TASK-020; halaman pelanggan menunggu TASK-034.

## Mengaktifkan penawaran Request Order (TASK-020)

```sh
docker compose exec api php artisan migrate --force
docker compose exec api php artisan db:seed --class=PermissionSeeder --force
docker compose restart scheduler
docker compose -f docker-compose.yml -f docker-compose.admin-preview.yml up -d --build --no-deps --wait admin
```

Buka **Commerce → Request Order → detail → Penawaran harga**. Mulai review sebelum membuat draf. Untuk role lama, tambahkan `request_orders.request.view` dan `request_orders.quotation.view`; aksi tulis memerlukan `request_orders.quotation.manage` beserta izin `create`, `update`, `dispatch`, atau `withdraw` sesuai tugas. Penarikan membutuhkan kode alasan aktif domain `request_orders`.

Harga barang dan invoice dalam IDR. Kurs pemasok hanya referensi internal; estimasi ongkir belum ditagih. Pengiriman versi baru menggantikan versi aktif sebelumnya. Scheduler menjalankan `quotations:expire` tiap menit; persetujuan tetap memeriksa waktu database jika scheduler terlambat. Customer memutuskan lewat API; halaman storefront belum termasuk. Sesudah penawaran pertama, rollback aplikasi tanpa menghapus skema atau snapshot.

## Mengaktifkan invoice dan PDF privat (TASK-021)

Jika sudah menerima transaksi, hentikan checkout dan persetujuan penawaran selama rollout. Versi lama langsung menyimpan invoice `ISSUED`; setelah migrasi, barisnya hanya dapat ditambahkan oleh versi baru sebelum invoice disegel.

```sh
docker compose exec api php artisan migrate --force
docker compose exec api php artisan db:seed --class=PermissionSeeder --force
docker compose restart horizon scheduler
docker compose -f docker-compose.yml -f docker-compose.admin-preview.yml up -d --build --no-deps --wait admin
```

Buka **Commerce → Invoice**. Seeder mendaftarkan izin dan tidak menimpa role lama: berikan `invoicing.invoice.view` untuk daftar/detail. Unduh perlu `invoicing.invoice.download`, `foundation.file.view` dan `foundation.file.download`; perubahan perlu `invoicing.invoice.manage` beserta izin aksi `void`, `issue`, `revise_due`, atau `retry_pdf`. Tambahkan kode alasan aktif domain `invoicing` sebelum membatalkan atau merevisi jatuh tempo.

Invoice lama ikut antre tanpa mengirim ulang email. Penerbitan baru mencatat `InvoiceIssued` dalam transaksi; outbox memicu notifikasi tanpa lampiran dan antrean dokumen. Scheduler `invoices:dispatch-pdfs` mengirim job ke queue `low`. Pastikan bucket privat, signing endpoint, scheduler dan Horizon aktif. Tautan unduh berlaku lima menit. Jika PDF `FAILED`, pulihkan storage/worker lalu pilih **Ulangi pembuatan PDF**; jangan terbitkan invoice lagi. Lease kedaluwarsa kembali ke antrean otomatis.

PDF terbit berada di prefix privat `generated/invoice_pdf/`, bukan prefix upload sementara. Jangan pasang aturan expiry untuk prefix ini. Untuk nama barang beraksara Korea, image membawa [Nanum Gothic Regular](https://github.com/google/fonts/tree/16680f8688ffcd467d2eb2146a9ce0343404581d/ofl/nanumgothic) berlisensi SIL OFL dan metrik Dompdf; worker tidak memerlukan unduhan font.

Sesudah ada invoice, jangan rollback skema. Pembayaran tetap di TASK-022/023; sumber saldo, biaya tambahan dengan persetujuan, dan koreksi shortage di TASK-024. Staf tidak dapat mengetik nominal tagihan baru.

## Mengaktifkan pembayaran manual (TASK-022)

Jalankan migrasi, `php artisan db:seed --class=PermissionSeeder --force` di kontainer API, restart scheduler dan build ulang admin. Di **Finance → Rekening Tujuan**, buat setidaknya satu rekening aktif. Seeder tidak mengganti grant role lama; berikan `payments.bank.view` atau `payments.payment.view` dan izin aksi sesuai tugas masing-masing. Pemeriksa membutuhkan sesi MFA. Buat kode alasan aktif pada domain `payments` sebelum menolak pembayaran.

Pelanggan memilih invoice miliknya dan rekening aktif, mengunggah bukti melalui API file privat dengan `owner_type=payment`, lalu mengirim ID bukti setelah scan READY. Antrean **Finance → Pembayaran** mendukung klaim selama 15 menit, pelepasan dan penolakan. Bukti pertama memperpanjang hold paling lama 24 jam; penggantian bukti tidak mengulang waktu. Persetujuan dan dana pengecualian mengikuti TASK-023.

## Settlement dan rekonsiliasi (TASK-023)

Migrasikan, seed PermissionSeeder, restart scheduler dan build admin. Finance mencocokkan nominal dan referensi mutasi rekening sebelum melunasi invoice; stok RTS berpindah dari reserved ke committed, bukan terjual. Untuk role lama, grant `payments.reconciliation.view`, `payments.payment.recover` dan `payments.reconciliation.review` sesuai tugas. Pembuat kasus dan pemeriksa harus berbeda; pemeriksa tidak dapat mengeksekusi keputusan sendiri. APPLY hanya untuk transfer tepat dalam jendela pemulihan tujuh hari dengan seluruh stok/kuota tersedia. RETURN membutuhkan referensi transfer balik serta bukti privat READY dan tidak mencatat pendapatan.

## Mengaktifkan termin dan persetujuan biaya (TASK-024)

Jalankan `php artisan migrate --force` dan `php artisan db:seed --class=PermissionSeeder --force` di kontainer API, restart scheduler, lalu build ulang admin. Untuk role lama, berikan `orders.charge.propose` bersama izin lihat/kelola pesanan, dan `invoicing.invoice.credit_adjust` bersama izin lihat/kelola invoice hanya kepada petugas terkait. **Commerce → Invoice → detail** menyediakan penerbitan saldo berdasarkan receipt, usulan biaya dan koreksi shortage. Pelanggan menerima/menolak melalui API pesanan sendiri. Tidak ada debit otomatis; penerimaan biaya menghasilkan invoice terpisah. Sumber quote domestik per paket disediakan TASK-025.

### Mengaktifkan paket dan pengiriman (TASK-025)

Setelah TASK-022–024, jalankan `docker compose exec api php artisan migrate --force` dan `docker compose exec api php artisan db:seed --class=PermissionSeeder --force`, lalu build ulang admin. Saat role dibuat, Order Staff mendapat akses baca paket, kurir, layanan, dan tarif serta izin packing dan tracking. Customer Service mendapat akses baca paket. Untuk role lama, sesuaikan izin lewat **Role & Izin**. Arsipkan tarif atau layanan agar tidak bisa dipilih pada paket baru.

Jalankan migrasi dan perbarui semua proses API serta worker tracking sebelum membuat paket yang menggabungkan rentang unit terpisah. Setelah paket tersebut tercatat, skema lama tidak bisa mewakili rinciannya. Gunakan perbaikan maju untuk mempertahankan riwayat paket dan retur.

Di **Pengiriman**, isi kurir, layanan, dan tarif per pasangan kecamatan. Untuk RTS gunakan layanan checkout dan gudang reservasi. Untuk PO/RO gunakan jumlah yang sudah diterima, input berat terukur jika snapshot berat tidak tersedia, lalu ajukan quote paket melalui **Commerce → Invoice**. Paket dengan ongkir nol tidak perlu invoice ongkir; paket berbayar membutuhkan persetujuan pelanggan dan pelunasan. Packing bertahap tidak memotong stok. Dispatch membuat event awal dan SALE hanya untuk RTS; timeline setelah serah ke kurir masuk TASK-026. Replacement dari return menunggu TASK-028.

### Mengaktifkan tracking dan completion (TASK-026)

Jalankan migrasi, `php artisan db:seed --class=PermissionSeeder --force` di container API, restart scheduler dan rebuild admin-preview. Berikan `shipping.shipment.view` dan `shipping.tracking.manage` ke staf pelacakan. Form dan timeline berada pada detail Paket & Dispatch. Untuk FAILED atau RETURNED isi catatan kejadian. Scheduler memeriksa pesanan tiap jam setelah jangka terlama dari `RETURN_WINDOW_HOURS` (48) dan `COMPLETION_DELAY_HOURS` (72). Polling memakai adapter fake dalam pengujian. Integrasi kurir jaringan dijadwalkan pada Phase 2.

### Mengaktifkan refund manual (TASK-027)

Jalankan migrasi dan PermissionSeeder. Berikan izin melalui Role & Izin pada role yang sudah ada. Pelanggan dapat meminta refund dari alokasi pembayaran yang telah dicapture. Finance mereview nominal, lalu staf lain memeriksa mutasi sebelum START/RETRY. Pemindahan dana dilakukan di bank. Catat satu referensi, bukti privat READY dan daftar alokasi sesuai transfer aktual. FAILED tetap memegang cap sampai bank terkonfirmasi. Izin pembatalan memerlukan izin review dan cancel. Alur yang menutup order hanya berlaku saat belum ada unit dikirim.

### Mengaktifkan retur per paket (TASK-028)

Jalankan migrasi dan PermissionSeeder. Berikan izin review dan resolve ke CS, serta inspect ke warehouse. Retur dalam jendela 48 jam memerlukan dua foto privat (barang dan label) yang telah lulus scan untuk approval. Hanya barang RTS yang diterima fisik dan lolos inspeksi yang dapat direstock. Paket pengganti dipacking, dikirim, dan dilacak di halaman pengiriman. Selesaikan kasus setelah paket pengganti delivered, refund selesai atau perbaikan dikonfirmasi.

### Mengaktifkan laporan (TASK-029)

Jalankan PermissionSeeder dan rebuild admin. Dashboard memerlukan reporting.dashboard.view. Berikan reporting.transaction.view untuk membuka Finance → Laporan Transaksi. Periode transaksi berdasarkan tanggal capture atau transfer refund di Asia/Jakarta (maksimum 92 hari). Antrean dan stok menipis memakai kondisi saat ini. Laporan tidak menyertakan rekening, bukti atau alamat pelanggan.

### Mengaktifkan antrean operasional (TASK-030)

Jalankan migrasi, PermissionSeeder, restart worker/scheduler dan rebuild admin. Untuk role yang sudah ada, berikan grant baca dan mutasi yang dibutuhkan melalui Role & Izin. Menu baru meliputi Pesanan, Return, Refund, Audit Log dan Pengaturan Toko. Pengaturan profil tetap di menu profil. Migrasi menginisialisasi jendela retur dan waktu penyelesaian dari konfigurasi lingkungan. Reservasi RTS baru berlaku 60 menit sesuai asumsi bisnis dan dapat dikonfigurasi antara 5 dan 180 menit. Deadline yang telah diterbitkan tetap berlaku. Konfirmasi transfer refund harus memakai bukti privat READY dan pelaksana yang berbeda dari penyetuju.

Pada Finance → Refund, grant `refunds.shortage.review` menampilkan kekurangan pemasok yang belum diputuskan, termasuk receipt yang sudah ada saat migrasi. Catat alasan aktif domain `refunds` untuk menutup satu receipt tanpa pengembalian atau memulai refund item dengan grant create. Pembukaan refund mengganti hold receipt dengan hold kasus sampai keputusan finance. Jika refund retur ditolak atau dibatalkan, CS dapat menentukan perbaikan atau penggantian pada retur yang sama.

### Mengaktifkan konten storefront (TASK-031)

Jalankan migrasi, `php artisan db:seed --class=PermissionSeeder --force` di container API dan build ulang admin. Dari **Konten & Promo → Konten Storefront**, buat halaman, FAQ, banner atau kurasi. Berikan izin content.entry per aksi pada role lama. Gunakan media katalog yang sudah terbit. Draf tersimpan dapat dipratinjau staf, sedangkan publikasi terjadwal menggantikan versi publik pada waktu efektifnya. Arsip menarik halaman dari publik.

### Mengaktifkan storefront Snowe GO (TASK-032–034)

Set APP_URL ke origin toko yang dibuka pembeli. Compose meneruskannya sebagai NUXT_PUBLIC_SITE_URL untuk canonical dan sitemap. Jalankan migrasi API, build ulang storefront dan admin, lalu akses host storefront. Halaman Home dan Shop membaca katalog aktif, termasuk saat katalog masih kosong.

Pesanan siap kirim membutuhkan SKU dengan stok, alamat kecamatan dan tarif aktif. Untuk preorder buka kampanye dan pilih termin. Request Order dimulai dari pengajuan pelanggan dan penawaran staf. Aktifkan rekening tujuan untuk transfer, isi kode alasan aktif pada master untuk pengajuan purnajual, dan jalankan worker pemindaian serta PDF. Pembeli membuka invoice, transfer dan paket dari detail pesanan, refund dari pesanan, serta retur dari paket terkirim.

## Pengiriman RajaOngkir

Pengiriman baru selalu memakai RajaOngkir. Pengaturan Toko menampilkan kesiapan, bukan sakelar penyedia. Konfigurasi pembayaran terpisah. Tidak ada tarif manual atau penyedia cadangan saat RajaOngkir gagal.

- Direktori dan estimasi alamat: `RAJAONGKIR_COST_KEY` (Shipping Cost V2, header `key`, hanya backend). Untuk cek ongkir, atur `RAJAONGKIR_DOMESTIC_ORIGIN` (ID hasil pencarian domestik), `RAJAONGKIR_DISTRICT_ORIGIN` (ID kecamatan form-base), `RAJAONGKIR_INTERNATIONAL_ORIGIN` sesuai kontrak internasional, serta daftar `RAJAONGKIR_DOMESTIC_COURIERS` dan `RAJAONGKIR_INTERNATIONAL_COURIERS` yang tersedia pada akun toko. Jangan menukar namespace ID. Berat estimasi dalam gram, mata uang mengikuti respons penyedia.
- Checkout domestik yang menghasilkan AWB tetap memakai kalkulator Komship, `KOMERCE_DELIVERY_KEY`, kontak pengirim dan **pemetaan Komship** untuk gudang dan tujuan. ID Shipping Cost tidak otomatis menjadi ID Komship. Tanpa layanan valid, checkout berhenti; bukan ongkir gratis. Snapshot lama tidak dihitung ulang.
- Internasional: pencarian negara, penyimpanan alamat dan estimasi ongkir tersedia. Estimasi bukan invoice dan tidak mengaktifkan checkout/dispatch lintas negara.

### Empat layanan dan callback

Timezone operasional mengikuti `APP_TIMEZONE=Asia/Jakarta` di environment.
Laravel (termasuk worker dan scheduler), sesi PostgreSQL milik aplikasi, serta
timezone proses Node menerima pengaturan ini melalui Compose. Tanggal kalender
provider seperti `order_date` memakai `config('app.timezone')`; jangan mengambil
tanggal UTC atau menetapkan zona terpisah di tiap integrasi. Setelah mengubah
environment, recreate API/Horizon/scheduler dan aplikasi web, lalu bersihkan
cache konfigurasi. Timestamp ISO dengan `Z` tetap menyatakan waktu absolut yang
sama; tampilan admin/storefront menggunakan WIB. Data transaksi lama tidak perlu
digeser tujuh jam atau dimigrasikan.

Jika AWB sandbox ditolak dengan `Insufficent Balance`, akun Shipping Delivery
sandbox belum memiliki saldo yang cukup. Aplikasi menampilkan pesan khusus dan
mempertahankan paket sebagai `FAILED`, tanpa nomor order. Periksa fasilitas saldo
uji akun/sandbox bersama Komerce sebelum mencoba lagi; jangan mengganti environment
ke production untuk mengatasi saldo latihan.

Di **Pengiriman → Paket & Dispatch**, staf dengan izin `shipping.shipment.view`
dan `shipping.awb.create` dapat menekan **Perbarui saldo**. API internal
`GET /api/v1/admin/shipping-balance` membaca `GET /user/api/v1/wallet/balance`
pada base URL Shipping Delivery yang sedang dikonfigurasi, memakai
`KOMERCE_DELIVERY_KEY`. Kartu menampilkan lingkungan akun, saldo IDR, waktu data
provider dan waktu pemeriksaan dalam WIB. Pembacaan tidak membuat order atau
top-up. Endpoint dibatasi 10 permintaan per menit dan memakai `private, no-store`.
Jika provider gagal, saldo sebelumnya ditandai belum diperbarui; respons gagal
atau tidak valid tidak diubah menjadi angka nol.

Kontak pengirim dapat diisi per gudang di **Inventori → Gudang → Edit** (telepon,
email, alamat, latitude dan longitude). Nilai per gudang didahulukan atas
`KOMERCE_SHIPPER_PHONE`/`KOMERCE_SHIPPER_EMAIL`; email sistem `MAIL_FROM_ADDRESS`
tidak lagi dianggap sebagai kontak pengiriman. Koordinat harus diisi berpasangan.
Tombol **Petakan wilayah kirim** pada daftar gudang memilih hasil pencarian Shipping
Delivery, dengan izin `shipping.region.map` dan akses wilayah. Pemetaan berlaku
untuk kecamatan, sehingga perubahan memengaruhi alamat lain di kecamatan yang sama.
Jika pemetaan asal/tujuan berubah dari snapshot tarif, AWB ditolak agar tarif lama
tidak dikirim untuk rute baru. Koordinat asal disertakan pada payload order; dukungan
kurir instan masih memerlukan pinpoint penerima dan tarif yang sesuai.

Dashboard Collaborator menyediakan empat jenis API key:

| Layanan | Konfigurasi aplikasi | Status |
| --- | --- | --- |
| Shipping Cost | `RAJAONGKIR_COST_KEY` | Wilayah dan estimasi ongkir; API juga menyediakan tracking |
| Shipping Delivery | `KOMERCE_DELIVERY_KEY` | Pemesanan pengiriman dan tracking berdasarkan history AWB |
| Payment API | `KOMERCE_PAYMENT_KEY` | VA/QRIS yang dibuat Payment API |
| QRISLY API | Belum tersedia | Integrasi QRIS milik merchant belum diimplementasikan |

`KOMERCE_CALLBACK_KEY` adalah secret yang dibuat aplikasi, dikirim sebagai
`callback_api_key` saat membuat pembayaran dan dipakai untuk HMAC-SHA256 raw body
terhadap header `X-Callback-Api-Key`. Ini bukan API key layanan kelima dan bukan
secret QRISLY APK. Environment, kontak pengirim, ID asal dan kode kurir bukan API key.

Receiver Shipping Delivery yang ada: `POST {APP_URL}/api/v1/webhooks/komerce/delivery`.
Daftarkan URL HTTPS publik aplikasi pada konfigurasi webhook Shipping Delivery
di akun dan environment yang sama. Localhost tidak dapat dijangkau provider.
Pendaftaran belum otomatis dan belum dilakukan oleh perubahan dokumentasi ini.
Dokumen provider menyebut PUT dan memberi contoh PUT ke handler; route aplikasi
saat ini hanya menerima POST. Pastikan metode aktual konfigurasi provider sebelum
aktivasi; jika provider mengirim PUT, receiver perlu disesuaikan terlebih dahulu.
Receiver memakai `order_no` dan `cnote` untuk mengambil ulang history AWB melalui
API terautentikasi; nilai `status` dari callback tidak langsung mengubah pesanan.

Callback Payment API: `POST {APP_URL}/api/v1/webhooks/komerce/payments`.
Aplikasi menyertakan URL ini saat membuat pembayaran apabila callback secret terisi.
Pastikan `APP_URL` merupakan origin publik yang benar dan aplikasi sudah dideploy.

QRISLY memiliki dua arah berbeda:

- **APK Webhook**: URL milik Komerce untuk listener/aplikasi ponsel.
- **Outbound Webhook**: URL receiver milik toko untuk notifikasi QRISLY.

Jangan arahkan outbound QRISLY ke receiver Payment API: payload dan mekanismenya
berbeda. Menampilkan gambar QRIS saja tidak menyediakan konfirmasi pembayaran
otomatis. Integrasi QRISLY harus menghubungkan transaksi/invoice dengan referensi
QRISLY, memverifikasi status/nominal dan memproses notifikasi secara idempoten
sebelum menandai invoice lunas. Belum ada receiver QRISLY di aplikasi ini.

Referensi:
[Shipping Delivery webhook](https://rajaongkir.com/docs/delivery-order-api/webhook),
[Payment callback](https://rajaongkir.com/docs/payment-api/getting-started/callback-handling),
[Payment create](https://rajaongkir.com/docs/payment-api/getting-started/endpoint),
[QRISLY webhook](https://rajaongkir.com/docs/qrisly/getting-started/webhook).
