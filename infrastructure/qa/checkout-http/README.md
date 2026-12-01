# TASK-037 · 100 checkout melalui HTTP

Tujuan: ukur antrean Nginx, PHP-FPM, sesi, idempotensi dan PostgreSQL pada ledakan konfirmasi checkout. Ini melengkapi, bukan menggantikan, tes contention di level transaksi. Jalankan di **host QA khusus** yang setara staging, **bukan** di VPS live atau di host trial yang sedang dipakai orang lain.

## Menjalankan

Butuh Docker Compose v2, OpenSSL, akses baca ke image API rilis dan kapasitas menjalankan PostgreSQL, Redis, Nginx serta PHP-FPM. Dari root repo:

```sh
export QA_API_IMAGE='ghcr.io/fathaadillah/snowgo2/api:<sha-merge-atau-digest>'
# Untuk digest: ghcr.io/fathaadillah/snowgo2/api@sha256:<digest>
docker pull "$QA_API_IMAGE"
sh infrastructure/qa/checkout-http/run.sh
```

Untuk image lokal, build target `prod` dari `infrastructure/docker/api/Dockerfile`, isi `QA_API_IMAGE` dengan tag lokal, dan lewati pull. Tidak perlu mengatur `ALLOW_TRIAL_SEED` atau menyalin `.env`.

Setiap pemanggilan membuat proyek Compose bernama acak, network internal tanpa port host, database baru di volume tersendiri, dan kunci sementara. Tidak ada URL target yang dapat diatur, worker, scheduler, payment provider, atau pengiriman email. Runner menolak database yang sudah berisi tabel. Saat keluar (termasuk gagal), wrapper hanya menghapus stack dan volume proyek QA tersebut. Jika host mati mendadak, periksa nama proyek `snowgo-checkout-…` sebelum membersihkannya.

## Membaca hasil

1. Siapkan katalog trial, satu SKU dengan 12 unit, dan 100 akun sintetis terverifikasi. Setiap akun login lewat HTTP dengan cookie jar sendiri dan CSRF, membuat alamat dan keranjang, lalu mendapatkan quote. Ini **di luar** waktu pengukuran.
2. Kirim satu burst tetap berisi 100 `POST /api/v1/checkout`, masing-masing qty 1. p95 dihitung dari awal burst sampai respons lengkap (nearest rank), **termasuk** waktu mengantre di client dan FPM. Tidak mencakup peramban, CDN, TLS, atau jaringan internet.
3. Harus ada 12 respons `201` dan 88 `409 OUT_OF_STOCK`. Cocokkan ID checkout dengan respons, jumlah order dan invoice, reservasi aktif, saldo/ledger stok dan event outbox. Ulangi satu request sukses dan satu konflik dengan key yang sama, tanpa efek ganda.

4. Baris `outcome=…` memisahkan p50/p95/maks untuk `201` dan `409:OUT_OF_STOCK`; `http_p50_ms`, `http_p95_ms` dan `http_max_ms` mencakup seluruh burst. Gate memakai `http_p95_ms`.

| Exit | Arti |
|---:|---|
| 0 | Integritas dan p95 ≤ 1.500 ms lulus. |
| 2 dari benchmark, dengan `integrity=pass replay=pass` | Integritas lulus, tetapi p95 melampaui target. |
| Nonzero lainnya atau tanpa baris integritas | Setup, HTTP, replay, atau rekonsiliasi gagal; bukan bukti lulus. |

Simpan ringkasan output (ID image, CPU/RAM Docker, hasil HTTP, p95 dan integritas), konfigurasi pool FPM, tipe storage, latar beban dan waktu uji. Bandingkan beberapa run baru secara berurutan; jangan pilih hanya angka terbaik. Sebuah baseline lokal tidak menutup gate kapasitas staging.
