# Latihan siklus terhubung di lokal

Jalankan `docker compose exec -T api php artisan db:seed --class=TrialJourneySeeder --no-interaction`.
Seeder hanya mengizinkan environment `local` dan database aktual `snowego`. Tidak menjalankan `migrate:fresh`.
Penanda audit mencegah duplikasi dan menjaga progres latihan ketika dijalankan ulang.

Masuk storefront sebagai `siklus@snowego.test`, password demo `snowego-demo-password`.
Staf memakai akun admin sendiri. Semua nominal, bukti, dan barang adalah simulasi.

| Perjalanan | Titik yang sudah disiapkan | Tindakan berikutnya |
|---|---|---|
| RTS photocard | Checkout, invoice barang + ongkir, pembayaran terverifikasi, reservasi terkomitmen | Staf merencanakan paket dengan layanan checkout REG lalu packing |
| RTS tote bag | Pembayaran, pengiriman, penerimaan dan pesanan selesai; refund dan retur diajukan pelanggan yang sama | Finance meninjau refund; staf purnajual memproses retur; pelanggan dapat mengajukan ulasan |
| PO album Aurora | Kampanye DP, pembayaran DP, pengadaan, tahap internasional, penerimaan gudang, invoice pelunasan | Pelanggan membuka tagihan, mengunggah bukti, dan menyetujui proposal pajak impor; finance memverifikasi; staf melanjutkan pengiriman |
| RO photobook privat | Permintaan pembeli dan penawaran DP untuk dua unit sudah dikirim | Pelanggan menyetujui/revisi/menolak; setelah diterima dan DP dibayar, staf membuat pengadaan privat |
| Checker | Batch latihan terpisah dari `TrialCheckerSeeder`, termasuk 5 unit belum diperiksa | Staf mencatat 4 diterima + 1 gagal; lanjutkan tindak lanjut kekurangan |

Skenario historis dari `TrialOperationsSeeder` tetap tersedia: pelunasan PO, RO selesai, pengiriman gagal, rekonsiliasi pembayaran, refund ditransfer, dan retur diselesaikan.

## Batas yang perlu diketahui

- Tarif dalam fixture adalah snapshot simulasi. Pemetaan tujuan sintetis dihapus sebelum transaksi seed selesai. Tidak ada pemesanan resi atau pickup nyata.
- Pembayaran manual dan proses gudang dapat dilanjutkan lewat UI. Tarif baru dan AWB memerlukan konfigurasi Komship yang valid; kunci Shipping Cost saja tidak cukup. Jangan mengirim fixture ke kurir nyata.
- Seeder belum mencakup seluruh kombinasi kegagalan gateway, batas waktu, promosi, partial shipment, dan penanganan keterlambatan. Ini bukan klaim cakupan lengkap seluruh state machine.
- Menjalankan ulang tidak mengembalikan status latihan ke awal dan tidak memperpanjang deadline yang telah lewat.
- Admin harus memiliki izin masing-masing proses; seeder tidak mengubah role, password, atau MFA staf.

## Paket dengan tarif provider dan PO lunas sampai ongkir

`docker compose exec -T api php artisan db:seed --class=TrialProviderShippingSeeder --no-interaction`

Seeder ini khusus database lokal `snowego`, Komerce sandbox dan Mailpit. Ia memakai
master gudang `TRIAL-WH` di Wiyung dengan kontak pengirim yang sudah diisi staf.
Alamat/kontak gudang tidak ditimpa oleh seeder. Pencarian API memilih Babatan,
Wiyung untuk asal dan Gambir, Jakarta Pusat untuk penerima simulasi. Pemetaan yang
berbeda dari pilihan staf menyebabkan seeder berhenti.

Masuk sebagai `pengiriman@snowego.test` dengan password demo `snowego-demo-password`.
Ini akun baru khusus perjalanan pengiriman; akun yang sudah ada tidak diambil alih.

- RTS: katalog → keranjang → tarif Shipping Delivery → checkout → invoice gabungan
  barang/ongkir → bukti pembayaran simulasi → verifikasi finance → paket belum dipacking.
- PO: kampanye satu produk → DP → pengadaan vendor → perjalanan internasional →
  checker menerima → pelunasan barang → persetujuan pajak impor → pembayaran pajak →
  cek tarif provider → paket → persetujuan ongkir → invoice ongkir dibayar.
- Setiap pembayaran menggunakan bukti bertanda simulasi dan alur pembayaran manual
  aplikasi. Tidak ada transfer atau pembayaran gateway nyata.
- Biaya impor Rp20.000 adalah fixture. Ongkir berasal dari respons API sandbox yang
  disimpan di `provider_freights`, bukan tarif manual. Nilai dapat berubah pada seed baru.
- Dua paket berhenti pada `packing_status=PENDING`. Staf dapat melanjutkan Mulai packing
  → Selesai packing → Siap dikirim → Buat order pengiriman → Jadwalkan pickup
  → Cetak dan tempel label → Konfirmasi serah terima saat kurir datang.
  Penjadwalan pickup menerbitkan AWB, tetapi paket tetap di gudang dan stok belum
  dikeluarkan. Label tidak memerlukan riwayat pemindaian/tracking.
  Saat merencanakan paket, pilih SKU dan jumlah barang: berat otomatis dihitung
  dari berat per unit pada pesanan × jumlah terpilih. Jika snapshot berat belum
  tersedia, sistem memakai berat master Varian & SKU. Barang yang sudah masuk
  paket aktif tidak bisa dipilih lagi. Untuk PO/RO, hasil timbangan seluruh paket
  termasuk kemasan dapat mengganti estimasi; cek tarif ulang setelah perubahan.
  Berat paket yang telah dibuat tetap tersimpan untuk pickup dan tidak berubah
  hanya karena master SKU kemudian diedit.
  Pickup dapat dipilih massal dari halaman Paket & Dispatch, maksimal 50 paket
  siap pickup dari satu gudang per pengajuan. Jadwal dan kendaraan berlaku untuk
  semua paket terpilih; hasil berhasil/gagal dipertahankan per paket.
  Pilihan kendaraan mengikuti API: Motor (setiap paket maksimal 5 kg), Mobil
  (paket sedang atau massal), Truk (total pengiriman 10 kg atau lebih).
  Jadwalkan minimal 90 menit dari waktu pengajuan; order provider sudah harus
  berhasil dibuat sebelum pengajuan. Jangan menganggap penjadwalan sebagai
  kedatangan kurir atau pemindaian pertama.
  Respons pickup diperiksa per paket: `meta.status=success` tidak berarti semua
  order berhasil. Baris `status=failed` dengan AWB kosong berarti provider menolak
  pengajuan. Jika provider tidak memberi alasan, aplikasi menyatakan keterbatasan
  itu dan tidak menebak penyebabnya. Respons tanpa hasil yang lengkap ditandai
  belum pasti, sehingga detail order provider perlu diperiksa sebelum mencoba
  ulang. Hasil per paket ditampilkan di halaman tanpa toast sukses umum.
  Seeder tidak memanggil order/store,
  pickup, atau dispatch provider. Penerima dan alamat pelanggan adalah simulasi.
- Jalankan ulang aman: marker audit mempertahankan progres dan mencegah pesanan ganda.
- Jangan beralih ke production untuk mengirim paket latihan. Paket historis yang masih
  memakai Kurir Uji Coba tidak boleh dikirim ke API AWB; gunakan paket dari seeder ini.
