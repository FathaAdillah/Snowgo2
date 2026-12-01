# Perintah operasi produksi

Kumpulan perintah untuk setup, rilis, sinkronisasi data dan pemulihan stack produksi Dokploy. Urutan rilis lengkap, env dan smoke test tetap mengikuti [runbook Dokploy](DEPLOY-DOKPLOY.md).

## Cara image sampai ke produksi

| Tahap | Yang terjadi |
|---|---|
| PR dibuka/diperbarui | [Foundation CI](../.github/workflows/ci.yml) menjalankan test, lint, kontrak dan build + scan image. **Tidak ada image yang di-push** dari PR. |
| Merge ke `master` | [Publish Production Images](../.github/workflows/publish-images.yml) membangun `api`, `admin`, `storefront` dari commit merge dan push ke GHCR dengan dua tag: `ghcr.io/fathaadillah/snowgo2/<app>:master` (bergerak) dan `:<sha commit>` (tetap). Digest tercatat di summary run. Workflow ini berjalan **paralel** dengan Foundation CI pada `master`, tidak menunggunya lulus. |
| Deploy Dokploy | Dokploy hanya memakai image yang ditulis di `SNOWEGO_API_IMAGE`, `SNOWEGO_ADMIN_IMAGE`, `SNOWEGO_STOREFRONT_IMAGE`. Perintah default Dokploy adalah `compose … up -d --build --remove-orphans`; image baru hanya ditarik bila opsi pull image aktif (`--pull always`). Deploy juga **tidak** menjalankan migrasi atau `PermissionSeeder` karena service `migrate` berada di profil `release`. |

Akibatnya:

- Jika env memakai `@sha256:…` atau `:<sha>`, AutoDeploy setelah merge hanya mengambil ulang file Compose. Container tetap memakai image lama sampai env diganti ke digest/SHA baru.
- Jika env memakai `:master` tanpa pull, Docker memakai image `:master` yang sudah tersimpan di host. Itu bisa berasal dari merge sebelumnya. Webhook Git juga bisa berjalan sebelum publish image selesai (sekitar 1 menit).
- Commit image yang sedang berjalan dapat dicek dengan `docker image inspect --format '{{index .Config.Labels "org.opencontainers.image.revision"}}' <image>` di host. Bandingkan dengan SHA merge di GitHub.

Rilis yang disarankan: tunggu **kedua** workflow pada commit merge lulus, isi ketiga variabel image dengan tag `:<sha>` atau digest dari summary Publish, lalu jalankan tahap rilis di [runbook Dokploy](DEPLOY-DOKPLOY.md#4-perintah-docker-dan-urutan-rilis-di-dokploy). Host perlu login pull ke GHCR karena package bersifat privat.

## Cara menjalankan perintah

Pilih salah satu:

- **Dokploy → Docker / Containers → container `api` → Terminal**, lalu jalankan `php artisan …` langsung.
- **SSH host** dengan helper yang sama seperti runbook Dokploy:

```sh
dc() { docker compose -p "$PROJECT" --env-file "$RELEASE_ENV" -f "$COMPOSE_FILE_PATH" "$@"; }
dc exec -T api php artisan migrate:status
```

Contoh di bawah memakai bentuk `dc exec api php artisan …`. Container `api`, `horizon`, `scheduler` dan `migrate` memakai image dan env yang sama. Jangan jalankan perintah tulis dari dua tempat sekaligus.

## Setup pertama

```sh
dc --profile release config --quiet
dc --profile release pull
dc up -d --wait postgres redis
dc --profile release run --rm --no-deps migrate
dc --profile release run --rm --no-deps migrate php artisan db:seed --class=PermissionSeeder --force --no-interaction
dc up -d --wait
dc exec api php artisan staff:invite owner@domain-toko --role=super_admin
```

Lalu, lewat admin atau CLI:

1. Buka email undangan, buat password dan daftarkan TOTP. Tidak ada password bawaan.
2. Sinkronkan wilayah ([bagian data master](#sinkronisasi-data-master)) minimal untuk kecamatan gudang dan pelanggan.
3. Di admin, buat gudang, kategori/produk/SKU, rekening tujuan, tarif manual atau master kurir, serta kode alasan aktif per domain (`inventory`, `payments`, `refunds`, dll.).
4. Undang staf lain dan atur grant di **Administrasi → Role & Izin**.

Migrasi juga mengisi pengaturan operasional bawaan (`OperationalDefaultsSeeder`) tanpa menimpa nilai yang sudah ada.

## Setiap rilis

```sh
dc --profile release pull
dc --profile release run --rm --no-deps migrate
dc --profile release run --rm --no-deps migrate php artisan db:seed --class=PermissionSeeder --force --no-interaction
dc up -d --wait
dc exec api php artisan migrate:status
dc exec api php artisan horizon:status
dc exec api-nginx wget -qO- http://127.0.0.1:8000/api/v1/internal/readiness
```

Ambil backup sebelum migrasi. `up -d` dengan digest baru membuat ulang `horizon` dan `scheduler`, sehingga worker memakai kode baru. Jika hanya env yang berubah, buat ulang service terkait: `dc up -d --force-recreate --no-deps api horizon scheduler`.

## Seeder

| Seeder | Produksi | Fungsi |
|---|---|---|
| `PermissionSeeder` | **Ya**, setiap rilis | Membuat izin Spatie baru, role `super_admin` dan role bawaan (`admin`, `product_manager`, `inventory_staff`, `order_staff`, `finance`, `customer_service`, `warehouse`, `content_manager`). Grant awal hanya diberikan saat role pertama kali dibuat; grant role lama tidak diubah. |
| `OperatorToolsPermissionsSeeder` | Sudah termasuk di `PermissionSeeder` | Izin Horizon/Log Viewer. Akses tetap memerlukan flag `OPERATOR_*_ENABLED`. |
| `OperationalDefaultsSeeder` | Otomatis lewat migrasi | Nilai awal TTL reservasi, hold verifikasi, jendela retur, auto-complete. |
| `TrialDataSeeder` | **Hanya staging/uji coba**, perlu `ALLOW_TRIAL_SEED=true` | Master data dan katalog contoh. Lihat [data uji coba](#data-uji-coba-staging). |
| `TrialOperationsSeeder` | **Hanya staging terisolasi**, flag yang sama, belum ada pesanan | Memanggil `TrialDataSeeder`, menambahkan gambar serta transaksi simulasi yang **masuk laporan keuangan**. |
| `DatabaseSeeder` (`db:seed` tanpa `--class`) | **Ditolak** | Data demo pelanggan; melempar error di produksi. |
| `StaffDemoUsersSeeder` | **Ditolak** | Akun demo staf, hanya `local`/`testing`. |

Setelah mengubah grant lewat database atau seeder, jalankan `dc exec api php artisan permission:cache-reset`.

Saat upgrade TASK-044, aktifkan `reporting.finance.view` lewat **Administrasi → Role & Izin** untuk role Finance lama yang disetujui. `PermissionSeeder` mendaftarkan izin tanpa menimpa grant lama. Izin dashboard operasional saja tetap menampilkan volume pesanan dan antrean, tetapi tidak menampilkan nominal.

## Data uji coba (staging)

`TrialDataSeeder` mengisi database staging dengan data yang cukup untuk mencoba checkout RTS dan preorder:

- **Master data** (`TrialMasterDataSeeder`): satuan `pcs/set/box`, pajak `NONE` dan `PPN11`, kode alasan untuk semua domain (stok, order, pembayaran, refund, retur, procurement, request order, invoice, pengiriman), kurir manual `TRIAL` (REG, EXP), rekening `TRIAL-BCA` (nomor palsu), brand, kategori, koleksi, tag, dan atribut versi/ukuran/warna.
- **Katalog** (`TrialCatalogSeeder`): 8 produk terbit, 14 SKU `TRIAL-*`, stok awal di gudang default, dan 2 produk dalam kampanye preorder `trial-preorder` yang terbuka 30 hari. Seeder juga membuat tarif ongkir dari gudang default ke semua kecamatan aktif; tarif dalam satu kota lebih murah daripada tarif dalam satu provinsi atau antarprovinsi.

Urutannya:

1. Sinkronkan wilayah dulu (`geography:sync-wilayah`) agar tarif ongkir mencakup kecamatan pelanggan. Tanpa wilayah, seeder membuat satu kecamatan cadangan (`31.71.01` Gambir) dan gudang `TRIAL-WH` di sana.
2. Di env Dokploy staging, set `ALLOW_TRIAL_SEED=true`, lalu buat ulang `api`: `dc up -d --no-deps --force-recreate api`.
3. Jalankan `dc exec api php artisan db:seed --class=TrialDataSeeder --force --no-interaction`.
4. Kembalikan `ALLOW_TRIAL_SEED=false` dan buat ulang `api`.

Seeder hanya menambah baris yang belum ada (berdasarkan kode, slug, atau SKU), jadi aman dijalankan ulang tanpa menimpa perubahan dari admin. Jalankan ulang setelah sinkron wilayah baru agar tarif ongkir ikut ditambah. Produk tidak punya foto; unggah lewat admin bila perlu. Tidak ada perintah hapus otomatis: arsipkan produk `TRIAL-*`, kampanye `trial-preorder`, kurir `TRIAL`, dan rekening `TRIAL-BCA` lewat admin. Lebih baik lagi, gunakan database terpisah untuk uji coba.

### Simulasi satu siklus operasional

Pilih ini **sebagai pengganti langkah 3** bila ingin mencoba menu admin, storefront dan dashboard dengan transaksi. Gunakan database, Redis/queue, dan bucket staging yang **tidak dibagi dengan produksi**. Hentikan akses pelanggan selama seed; pastikan ClamAV, storage, Horizon dan scheduler staging sehat. Gunakan SMTP sandbox untuk seluruh latihan (termasuk perubahan manual setelah seed). Jangan melakukan transfer, booking kurir, atau pengiriman nyata.

```sh
# Di staging saja; database sudah dimigrasi. Tidak perlu menyalakan flag untuk semua service.
dc exec -e ALLOW_TRIAL_SEED=true api php artisan db:seed --class=TrialOperationsSeeder --force --no-interaction
```

Dengan override satu proses di atas, lewati langkah 2 dan 4: env permanen tetap `false`. Pada instalasi dengan **config cache**, env override saja tidak cukup: ikuti langkah 2 dan 4 serta bangun ulang cache sesuai prosedur rilis. Seeder boleh menyusul seed katalog yang utuh; bila ada pesanan atau konflik SKU/identitas, seeder membatalkan transaksi. Setelah sukses, eksekusi berikutnya tidak mengubah data. Jangan menghapus audit marker untuk memaksakan seed ulang.

| Periksa sesudah seed | Hasil pada database trial baru |
|---|---|
| Storefront → Shop dan detail produk | 8 produk, gambar sampul, harga dan penawaran. Preorder `trial-preorder` tetap terbuka. |
| Admin → Katalog, Pelanggan, Master Data | 14 SKU, kategori/brand, koleksi/tag, atribut, media, pembeli, wilayah serta referensi. Halaman daftar hanya membaca resource yang diizinkan untuk staf. |
| Commerce → Pesanan, Kampanye Preorder, Request Order, Batch Pengadaan, Invoice | 4 pesanan siap kirim, 1 preorder (DP, pengadaan, pelunasan, ongkir, kirim), 1 request (penawaran, pengadaan, ongkir, kirim). Dua batch selesai. |
| Keuangan, Pengiriman dan Return | Contoh pembayaran terverifikasi dan rekonsiliasi terbuka, paket gagal, retur terbuka dan selesai, serta refund terbuka dan refund parsial selesai. |
| Dashboard dan Laporan Transaksi | Pilih rentang yang mencakup **tanggal seed (WIB)**. Ringkasan dan tren memakai capture hari itu; komposisi menampilkan tiga cara beli. Antrean menggunakan status saat ini, bukan rentang tanggal. |
| Inventori dan Konten | Stok menipis, mutasi dan reservasi; konten contoh masih draf. Akun trial dinonaktifkan, gunakan akun staf staging sendiri. |

Gambar dipindai sebelum dipakai. Sampul publik dan PDF invoice diterbitkan **setelah commit**, melalui outbox dan worker. Bila produk muncul tanpa gambar, cek `horizon:status`, backlog `outbox:relay`, dan akses HTTPS browser ke `S3_PUBLIC_URL` (prefix `published/`); jangan buka bucket privat. Event seed tidak membuat pesan email/inbox. Untuk mengulang dari awal, gunakan snapshot **staging** sebelum seed beserta bucket/queue yang cocok, atau buat lingkungan trial baru. Jangan menghapus transaksi satu per satu.

### Sesudah presentasi: siapkan database produksi dari master trial

Gunakan [skrip persiapan kandidat](../infrastructure/scripts/prepare-clean-trial.sh) di **host Docker**. Script ini **tidak membersihkan database aktif di tempat**. Ia membuat database lain di instance PostgreSQL yang sama; database demo beserta jurnal dan riwayatnya tetap utuh. Tidak ada deploy, perpindahan traffic, atau penghapusan bucket/volume. Untuk trial `snowego`:

```sh
PG=ecommerce-app-vm5ckv-postgres-1
SCRIPT=infrastructure/scripts/prepare-clean-trial.sh  # atau ./prepare-clean-trial.sh bila diunduh
docker exec -i "$PG" sh -s -- preview < "$SCRIPT"
```

| Disalin | Tidak disalin (tetap ada di database demo) |
|---|---|
| Wilayah, satuan, pajak, kode alasan, gudang, rekening, kurir, layanan, tarif dan mapping provider | Seluruh pesanan, pembayaran, refund, bukti, saldo/mutasi/reservasi stok, keranjang, preorder dan pengadaan |
| Produk, SKU, kategori, merek, koleksi, tag, atribut dan relasi katalog | Media produk dan objek storage, konten, promosi, kupon dan pemakaian |
| Pengaturan operasional, role, izin, grant per role, catatan migrasi | Akun staf/pelanggan, keanggotaan role, alamat, sesi, token, audit lama, notifikasi dan job |

Produk terbit kembali menjadi **draf** di kandidat. Rekening `TRIAL-BCA`, gudang `TRIAL-WH`, kurir `TRIAL` dan layanan/tarif demonya dinonaktifkan; gudang demo tidak lagi default. Master riil tetap harus diperiksa. Arsipkan jejak audit lama sesuai retensi, bukan menghapusnya. Jika harus membawa gambar, akun, transaksi atau data lain di luar daftar, **jangan cutover** dengan prosedur ini.

1. Cocokkan **setiap nomor pesanan** dan semua tabel terisi yang ditinggalkan dengan operator dan Finance. Label “akun seeder” hanya menunjukkan pemilik akun; bukan bukti transaksi simulasi. Jika ada pesanan/pembayaran riil atau belum teridentifikasi, berhenti dan rekonsiliasi. Token mengikat daftar pesanan yang ditampilkan, bukan persetujuan Finance.
2. Sesudah demo: hentikan akses tulis, Horizon, scheduler, job, migrasi dan akses admin ke sumber. Buat backup penuh terenkripsi di luar host (DB, objek dan konfigurasi yang diperlukan), uji restore di target terpisah, dan pastikan ada ruang untuk kandidat serta file sementara. Ulangi `preview` pada sumber yang sudah beku.
3. Salin token keluaran terakhir secara manual, lalu buat **nama database baru**:
   ```sh
   docker exec -i "$PG" sh -s -- prepare snowego_clean_01 TOKEN_DARI_PREVIEW < "$SCRIPT"
   ```
   Sumber dibaca read-only. Target yang sudah ada, marker seed yang hilang, atau token yang berubah ditolak. Skema, data master dan constraint dipulihkan dalam satu transaksi di target. Kegagalan dapat meninggalkan database kandidat kosong/tertolak: jangan arahkan aplikasi ke sana. Peringatan dependensi sirkular wilayah/kategori saat dump data normal; constraint divalidasi saat restore, bukan dinonaktifkan.
4. Uji kandidat tanpa traffic publik: gunakan **Redis/queue serta bucket publik/privat baru dan kosong**, jangan pakai job, cache, URL media atau sesi demo. Cocokkan konfigurasi enkripsi rekening (`APP_KEY`) secara aman; bila kunci demo terekspos, siapkan kunci produksi baru dan masukkan kembali rekening riil melalui jalur resmi, jangan mengaktifkan ciphertext/hash lama dengan kunci baru. Pertahankan `ALLOW_TRIAL_SEED=false`. Jalankan migrasi yang diperlukan, `PermissionSeeder`, lalu `staff:invite` dan daftarkan MFA untuk admin produksi.
5. Pastikan dashboard/transaksi dan stok awal kosong, jumlah master sesuai pratinjau, grant role tepat, gambar riil diunggah, gudang default/kurir/rekening riil aktif, pajak/harga benar. Catat stok awal **fisik**, lalu terbitkan produk yang disetujui. Lakukan smoke test terisolasi, bukan membuat penjualan simulasi pada DB produksi.
6. Saat [gate go-live](10-DEPLOYMENT.md#keputusan-go-live) selesai, alihkan seluruh service Dokploy secara terkoordinasi ke `DB_DATABASE` kandidat, Redis dan storage baru sebelum membuka trafik. Sebelum penulisan produksi pertama, rollback dapat mengembalikan konfigurasi lengkap ke lingkungan demo yang dibekukan. Setelah ada transaksi riil, **jangan** beralih balik tanpa rekonsiliasi. Penghapusan arsip demo adalah keputusan retensi terpisah.

## Akun staf

| Kebutuhan | Perintah / langkah |
|---|---|
| Super admin baru | `dc exec api php artisan staff:invite email@domain --role=super_admin` |
| Staf dengan role lain | `dc exec api php artisan staff:invite email@domain --role=finance` (nama role harus ada), atau **Administrasi → Pengguna → Undang** |
| Undangan kedaluwarsa (1 jam) | Jalankan ulang `staff:invite` dengan email yang sama. Undangan tertunda diterbitkan ulang tanpa mengubah role. |
| Email tidak sampai | `dc exec api php artisan notifications:status`, cek SMTP dan `horizon:status`. |
| Ganti role, nonaktifkan, cabut sesi | **Administrasi → Pengguna** oleh staf dengan izin `admin.staff.*` dan sesi MFA. |

`staff:invite` hanya untuk email yang belum menjadi akun aktif. Tidak ada perintah untuk mengatur password atau mematikan MFA dari CLI. Simpan kode pemulihan, dan pastikan selalu ada lebih dari satu super admin aktif.

## Queue, Horizon dan scheduler

| Situasi | Perintah |
|---|---|
| Cek status | `dc exec api php artisan horizon:status` · `dc exec api php artisan schedule:list` |
| Restart worker dengan aman (sesudah ganti env/kode) | `dc exec horizon php artisan horizon:terminate`. Container berhenti setelah job berjalan selesai lalu di-restart Docker. Alternatif: `dc restart horizon scheduler`. |
| Tahan pemrosesan sementara | `dc exec horizon php artisan horizon:pause`, lanjutkan dengan `horizon:continue` |
| Lihat job gagal | `dc exec api php artisan queue:failed` |
| Ulangi job gagal setelah penyebab diperbaiki | `dc exec api php artisan queue:retry <uuid>`. Hindari `queue:retry all` sebelum memeriksa job pembayaran/email. |
| Hapus satu job gagal yang sudah ditangani | `dc exec api php artisan queue:forget <uuid>` |
| Uji satu tugas terjadwal | `dc exec api php artisan schedule:test` lalu pilih tugas |

Scheduler hanya satu instance (`schedule:work`). Jangan menambah cron host yang memanggil `schedule:run`.

## Outbox, notifikasi, file dan invoice

Semua perintah ini juga dijalankan scheduler tiap menit. Panggil manual hanya untuk mempercepat setelah gangguan.

| Perintah | Fungsi |
|---|---|
| `outbox:relay` | Kirim event outbox yang sudah commit ke queue. |
| `outbox:reconcile` | Pulihkan delivery yang hilang dari Redis. |
| `notifications:dispatch` | Antrekan email notifikasi yang jatuh tempo. |
| `notifications:status [id]` | Jumlah per status, atau detail satu delivery tanpa alamat/isi. |
| `notifications:reconcile <id> sent\|retry` | Tutup delivery `AMBIGUOUS` setelah cek Message-ID di provider SMTP. |
| `files:dispatch-scans` | Antrekan scan ClamAV untuk file di quarantine. |
| `files:prune` | Hapus objek privat tak terpakai >24 jam (harian). |
| `invoices:dispatch-pdfs` | Antrekan render PDF invoice tertunda. |

Cek backlog outbox: `dc exec postgres sh -c 'psql -U "$POSTGRES_USER" -d "$POSTGRES_DB" -c "SELECT count(*), min(occurred_at) FROM outbox_events WHERE published_at IS NULL"'`. Jangan mengubah status file ke `READY` secara manual.

## Siklus pesanan dan stok

Dijalankan otomatis tiap menit. Panggil manual bila scheduler sempat mati.

| Perintah | Fungsi |
|---|---|
| `inventory:expire-holds` | Lepas hold stok RTS yang kedaluwarsa. |
| `preorders:advance-windows` | Buka/tutup jendela kampanye preorder sesuai jadwal. |
| `preorders:expire-holds` | Kedaluwarsakan pesanan preorder yang belum dibayar. |
| `quotations:expire` | Kedaluwarsakan penawaran Request Order. |
| `coupons:reconcile` | Rekonsiliasi hold kupon dari baris order yang benar-benar mendapat diskon. Aman diulang setelah scheduler pulih; bukan penghapusan semua hold yang melewati TTL. |
| `orders:reconcile-expired-stock` | Satu kali sesudah upgrade lama: tutup checkout yang stoknya kedaluwarsa sebelum lifecycle order ada. |

## Sinkronisasi data master

| Data | Perintah |
|---|---|
| Wilayah (provinsi → kab/kota → kecamatan) | `geography:sync-wilayah --parent=ID`, lalu `--parent=<kode provinsi>` dan `--parent=<kode kab/kota>` |
| Wilayah seluruh Indonesia | `dc cp ./v2 api:/tmp/wilayah-v2` lalu `geography:sync-wilayah --snapshot=/tmp/wilayah-v2` |
| Kurir API.co.id (perlu `API_CO_ID_KEY`) | `shipping:sync-master couriers` |
| Master wilayah API.co.id | `shipping:sync-master provinces` · `shipping:sync-master cities <kode provinsi>` · `shipping:sync-master districts <kode kota>` |
| Nama provider berbeda dari wilayah lokal | `shipping:sync-master districts 3174 --bind=317405:31.74.05` hanya setelah memastikan identitas wilayah |

Semua sinkronisasi idempoten, tidak menghapus data lokal dan tidak mengubah flag aktif. Detail: [wilayah](10-DEPLOYMENT.md#sinkronisasi-wilayah-indonesia) · [ongkir](10-DEPLOYMENT.md#mengaktifkan-ongkir-apicoid).

## Diagnosis cepat

| Gejala | Perintah pertama |
|---|---|
| Halaman 502/5xx | `dc ps -a` · `dc logs --tail=100 api api-nginx edge` |
| Readiness 503 | `dc exec api-nginx wget -qO- http://127.0.0.1:8000/api/v1/internal/readiness` lalu cek DB, Redis, S3 `.readiness` |
| Fitur baru 403 untuk semua staf | Jalankan `PermissionSeeder`, `permission:cache-reset`, lalu beri izin baru lewat Role & Izin |
| Error setelah ganti env | `dc exec api php artisan optimize:clear` lalu buat ulang `api horizon scheduler` |
| Migrasi belum diterapkan | `dc exec api php artisan migrate:status` |

## Jangan dijalankan di produksi

`migrate:fresh`, `migrate:rollback`, `db:wipe`, `db:seed` tanpa `--class`, `make fresh`/`make seed`, `down -v`, `queue:flush`, `horizon:clear`, serta `php artisan down` sebagai pengganti maintenance di ingress (mode maintenance tidak dibagi antar container).
