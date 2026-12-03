# Tasklist notifikasi pelanggan dan serah-terima pekerjaan staf

Status: rencana implementasi, belum dinyatakan selesai. `[ ]` belum, `[~]` sebagian, `[x]` terverifikasi.
Bagian dari audit menyeluruh di [tasklist admin](12-ADMIN-UX-AUDIT-TASKLIST.md).

## Tujuan dan aturan bisnis

Notifikasi menjelaskan **apa yang berubah, siapa yang perlu bertindak, tindakan berikutnya,
dan tautan langsung ke pekerjaan tersebut**. Data yang sama mengikuti siklus pelanggan,
CS/order, finance, procurement, gudang, pengiriman, dan purnajual.

- Pisahkan **informasi**, **perlu tindakan**, dan **mendesak/terlambat**.
- Dibaca tidak berarti pekerjaan selesai. Tugas selesai mengikuti transaksi domain yang berhasil.
- Satu pekerjaan tim memiliki status dan penanggung jawab bersama; status baca tetap per pengguna.
- Notifikasi tidak mengonfirmasi pembayaran, menerbitkan tagihan, membatalkan pesanan,
  atau mengirim barang dengan sendirinya.
- Penerimaan DP PO/RO membuka pekerjaan pengadaan. Bukan instruksi dispatch.
- Notifikasi siap kirim hanya muncul setelah jumlah barang, penerimaan/alokasi, pembayaran
  yang wajib untuk unit tersebut, persetujuan biaya, alamat dan persyaratan paket terpenuhi.
- PO/RO: barang, pelunasan, impor dan ongkir dapat memiliki invoice berbeda.
  RTS: barang dan ongkir berada dalam invoice checkout yang sama.
- Lewat jatuh tempo PO/RO menghasilkan antrean keputusan staf, bukan pembatalan otomatis.
  Alur pembatalan, refund sebagian/tanpa refund dan pengembalian barang ke RTS harus
  memakai proses domain dengan alasan wajib serta audit.
- Jangan mengirim tahap internal, harga supplier, resi vendor, catatan privat staf,
  bukti pembayaran atau data rekening sensitif dalam preview notifikasi pelanggan.

## Kondisi awal yang diperiksa

| Bagian | Bukti kode | Temuan |
|---|---|---|
| Penyimpanan dan pengiriman | `Notifications/Database/Migrations`, `RecordNotification`, `DispatchNotifications` | Inbox pelanggan, read receipt, email, deduplikasi per event/penerima/template dan pencatatan delivery sudah tersedia |
| Isi pesan | `NotificationTemplates` | Banyak lifecycle event tercakup; body masih umum, belum menjelaskan tindakan spesifik |
| Penerima | `NotificationRecipients` | Relasi pemilik transaksi tersedia; routing staf lintas modul belum lengkap |
| Staf | `RecordNotification` | Ada cabang email untuk request baru/respons penawaran; belum membuat inbox staf pada cabang tersebut |
| API inbox | `Notifications/Routes/api.php` | Endpoint yang diperiksa hanya untuk customer |
| Bell admin | `apps/admin/app/layouts/default.vue` | Popover masih menampilkan empty state statis |
| Inbox storefront | `apps/storefront/app/pages/akun/notifikasi.vue` | Halaman sudah ada; perlu audit tindakan, label dan pembaruan status |

Evaluasi izin penerima staf saat ini menggunakan `$staff->can(...)` di handler.
Perlu verifikasi khusus dalam konteks worker tanpa sesi: pemeriksaan penerima tidak
boleh bergantung pada sesi HTTP staf yang sedang aktif.

## Matriks notifikasi dan tujuan tindakan

Semua baris berikut adalah cakupan target, bukan klaim sudah diimplementasikan.
Setiap baris harus dipetakan ke event domain yang benar; nama status saja tidak cukup.

| ID | Pemicu setelah transaksi berhasil | Penerima | Isi/tindakan dan tujuan |
|---|---|---|---|
| N01 | Request Order dikirim pelanggan | CS/order yang berwenang | Tinjau permintaan → detail request |
| N02 | Admin meminta informasi tambahan atau membalas | Pemilik request | Lengkapi informasi/balas → percakapan request |
| N03 | Request ditolak/ditutup dengan alasan | Pemilik request | Keputusan dan alasan yang boleh dilihat pelanggan |
| N04 | Admin menerbitkan penawaran | Pemilik request | Penawaran siap ditinjau, nominal, skema DP/penuh dan masa berlaku → penawaran |
| N05 | Pelanggan menerima penawaran | CS/order; pelanggan | Staf melihat hasil konversi; pelanggan membuka invoice awal. Pengadaan menunggu syarat pembayaran awal |
| N06 | Pelanggan meminta revisi/menolak penawaran | Penanggung jawab CS/order | Revisi atau tindak lanjuti alasan → request yang sama |
| N07 | Invoice awal diterbitkan | Pelanggan | Bayar sesuai skema, nominal dan jatuh tempo → invoice |
| N08 | Bukti pembayaran dikirim | Finance dengan izin verifikasi | Periksa pembayaran → detail pembayaran dan invoice terkait |
| N09 | Bukti ditolak | Pelanggan | Alasan yang dapat diperbaiki dan unggah ulang → pembayaran |
| N10 | Pembayaran dikonfirmasi manual atau gateway terverifikasi | Pelanggan; tim berikutnya sesuai kesiapan | Konfirmasi pelanggan; evaluasi pengadaan/packing/biaya tersisa pada pesanan terkait, bukan broadcast “dispatch” |
| N11 | RTS memenuhi syarat packing | Gudang/pengiriman berwenang | Siapkan paket, jumlah dan gudang asal → pesanan/paket |
| N12 | DP/pembayaran awal PO/RO memenuhi syarat pengadaan | Procurement/order | Unit siap dipesan → kampanye atau request privat; PO menunggu penutupan/tahap pengadaan jika diwajibkan |
| N13 | PO ditutup dan siap masuk pengadaan | Procurement/penanggung jawab kampanye | Rekap unit terkonfirmasi dan buat batch dari kampanye |
| N14 | Vendor mengirim / barang tiba di gudang asal atau Indonesia | Tim penanggung jawab tahap selanjutnya | Tindak lanjut perjalanan → batch/resi vendor; pelanggan hanya milestone yang relevan |
| N15 | Barang tiba di gudang tujuan dan perlu diperiksa | Checker/gudang penerima | Periksa jumlah dan kondisi → penerimaan batch |
| N16 | Pemeriksaan menemukan kekurangan/kerusakan final | Procurement, CS, finance sesuai tugas | Tindak lanjut vendor, beri keputusan pelanggan, nilai refund → batch/pesanan terdampak |
| N17 | Penerimaan valid dan pelunasan perlu diterbitkan | Finance/order | Terbitkan tagihan untuk jumlah eligible; bila domain telah menerbitkan otomatis jangan buat tugas duplikat |
| N18 | Invoice pelunasan benar-benar terbit | Pelanggan | Bayar sisa barang yang diterima → invoice pelunasan |
| N19 | Proposal ongkir/impor diterbitkan | Pelanggan | Setujui/tolak biaya terpisah → persetujuan biaya |
| N20 | Proposal biaya diterima/ditolak | Finance/order/pengiriman sesuai jenis biaya | Tagihan yang benar atau revisi biaya → proposal/paket terkait |
| N21 | Semua syarat kirim PO/RO terpenuhi | Gudang/pengiriman | Siapkan unit siap kirim; jangan menunggu atau mengirim unit yang belum eligible |
| N22 | Packing selesai, paket siap dispatch | Petugas dispatch | Buat/periksa AWB dan serahkan ke kurir → detail paket |
| N23 | AWB/pickup gagal atau hasil provider belum pasti | Pengiriman/operator berwenang | Periksa status sebelum mengulang; hindari order kurir ganda |
| N24 | Paket benar-benar diserahkan/dikirim | Pelanggan | Nomor resi dan tautan tracking → pengiriman |
| N25 | Pengiriman gagal/retur kurir | CS dan pengiriman; pelanggan bila perlu tindakan | Perbaiki alamat/koordinasi pengiriman; alasan publik yang sesuai |
| N26 | Paket diterima / pesanan selesai | Pelanggan | Konfirmasi penerimaan sesuai aturan; ajak ulasan hanya setelah pesanan COMPLETED |
| N27 | Ulasan diajukan | Moderator yang berwenang | Tinjau ulasan → antrean moderasi; publik hanya sesudah disetujui |
| N28 | Retur diajukan atau bukti tambahan diterima | CS/purnajual | Tinjau klaim → detail retur |
| N29 | Retur disetujui/ditolak | Pelanggan | Instruksi pengembalian atau alasan keputusan |
| N30 | Barang retur tiba / inspeksi selesai | Gudang, lalu purnajual/finance | Periksa; lanjut restock, penggantian atau refund sesuai keputusan |
| N31 | Refund diminta / disetujui | Pemeriksa, lalu pelaksana finance | Pisahkan pemberi persetujuan dan pelaksana sesuai aturan maker-checker |
| N32 | Refund berhasil/ditolak/gagal transfer | Pelanggan untuk hasil; finance untuk kegagalan | Nominal dan keputusan; bukti sensitif hanya melalui halaman berizin |
| N33 | Jatuh tempo mendekat atau lewat | Pelanggan untuk pengingat; staf untuk keputusan | Lihat tagihan dan antrean keterlambatan; hentikan pengingat setelah lunas/void/cancel |
| N34 | Jadwal PO berubah | Pelanggan yang terdampak dan CS | Jadwal terbaru serta langkah yang tersedia; deduplikasi perubahan identik |
| N35 | Tugas belum diambil/ditangani melewati SLA | Penanggung jawab tim/supervisor | Eskalasi tugas asli; bukan notifikasi baru berulang tanpa batas |
| N36 | Pelunasan selesai untuk pesanan ambil sendiri | Gudang/petugas pickup; pelanggan setelah ditandai siap | Siapkan → siap diambil → serah terima; aktif hanya setelah fitur pickup tersedia |
| N37 | Stok menipis atau koreksi stok memengaruhi pemenuhan | Inventory dan procurement/order terkait | Tinjau stok dan pesanan terdampak → saldo/mutasi; gabungkan alert selama kondisi sama |

“Request disetujui” harus dibedakan antara lolos review admin dan penawaran resmi
yang siap diterima pelanggan. Jangan menyatakan pesanan terkonfirmasi sebelum
konversi dan syarat pembayaran benar-benar terpenuhi.

## P0 — fondasi dan alur utama

- [ ] NOT-01: Petakan seluruh baris matriks ke event, transaksi sumber, kondisi kesiapan,
  permission, gudang/assignment, recipient scope, template, channel dan deep link.
  Tandai event yang belum tersedia beserta dependensi domainnya.
- [ ] NOT-02: Gunakan outbox yang ada setelah commit; retry/replay tidak menggandakan inbox
  atau pekerjaan. Deduplikasi juga lintas event berbeda yang menyatakan kesiapan sama.
- [ ] NOT-03: Buat resolver staf berdasarkan izin efektif dan cakupan pekerjaan, independen
  dari sesi HTTP. Keluarkan customer, akun disabled dan staf tanpa izin; fallback ke
  antrean tim jika belum ditugaskan. Jika tidak ada penerima valid, catat sebagai
  masalah routing untuk supervisor, jangan kirim ke seluruh akun.
- [ ] NOT-04: Tambahkan API inbox staf, unread count, pagination, read receipt individual
  dan tandai semua dibaca. Pisahkan surface staf/customer dan periksa ownership.
- [ ] NOT-05: Sambungkan bell admin ke data nyata; badge belum dibaca, preview terbaru,
  “Lihat semua”, loading/kosong/gagal, refresh saat tab aktif dan sesudah mutasi.
  Target awal pemberitahuan in-app ≤60 detik saat layanan sehat; polling tidak overlap
  dan berhenti saat tab tersembunyi. SSE hanya jika kebutuhan terukur.
- [ ] NOT-06: Bangun daftar “Perlu tindakan” dengan filter modul, prioritas, belum dibaca,
  penanggung jawab dan status pekerjaan. Gunakan pagination standar admin.
- [ ] NOT-07: Implementasikan handoff N01–N13: request → penawaran → invoice →
  verifikasi finance → pengadaan atau packing berdasarkan kondisi.
- [ ] NOT-08: Evaluator kesiapan dijalankan ulang setelah pembayaran, penerimaan,
  persetujuan biaya, perubahan alamat, packing dan pembatalan. Jika belum siap,
  tampilkan alasan penghambat; jika tugas sudah tidak relevan, tandai selesai/dibatalkan.
- [ ] NOT-09: Terapkan domain guard yang sama pada CTA. Klik notifikasi membuka detail;
  tindakan finansial/dispatch tetap memakai validasi dan konfirmasi yang berlaku.
- [ ] NOT-10: Tulis pesan spesifik: nomor referensi manusiawi, ringkasan perubahan,
  langkah berikutnya, waktu WIB, tenggat jika ada; satu CTA utama.

## P1 — siklus penuh dan kolaborasi

- [ ] NOT-11: Implementasikan N14–N25 untuk pengadaan, checker, pelunasan,
  persetujuan biaya, packing, dispatch dan kendala kurir.
- [ ] NOT-12: Implementasikan N26–N32 untuk penerimaan, ulasan, retur dan refund.
- [ ] NOT-13: Kelola penanggung jawab/claim tugas tim secara atomik; cegah dua staf
  menganggap dirinya pemilik eksklusif. Pelepasan dan pengalihan tugas diaudit.
- [ ] NOT-14: Dibaca oleh staf A tidak menghilangkan unread staf B; pekerjaan selesai
  oleh A memperbarui status tugas bagi semua penerima. Jangan pakai read_at sebagai completion.
- [ ] NOT-15: Sinkronkan inbox storefront dengan pesan lifecycle yang actionable.
  Kelompokkan per pesanan/request; satu event yang menyangkut beberapa order tidak boleh
  kehilangan tautan order lainnya (review penggunaan `min(o.number)` pada resolver).
- [ ] NOT-16: Tambahkan pengingat dan eskalasi N33–N37 dengan konfigurasi SLA,
  zona WIB, jam kirim dan batas frekuensi. Tidak ada auto-cancel PO/RO dari scheduler notifikasi.
- [ ] NOT-17: Tangani perubahan permission/assignment setelah notifikasi dibuat:
  payload yang tidak lagi boleh dilihat disembunyikan; deep link diperiksa ulang di API.
- [ ] NOT-18: Tautan lama setelah record berubah/selesai/akses dicabut memberi pesan
  yang jelas. Payload eksternal minimal, tanpa token sesi atau tautan tindakan berbahaya.

## P2 — channel, pengaturan dan observabilitas

- [ ] NOT-19: In-app menjadi pusat informasi dan tugas. Email untuk pesan penting;
  hindari satu email untuk setiap perubahan tahap internal.
- [ ] NOT-20: Sambungkan WhatsApp ke pengaturan perangkat/template/izin yang direncanakan
  di tasklist utama. Pengaturan perangkat/MFA berbeda dengan izin kirim pengingat.
  Terapkan preferensi penerima dan pencatatan hasil kirim per channel.
- [ ] NOT-21: Pengaturan kategori/channel, jam tenang dan ringkasan terjadwal;
  pengaturan tidak menghapus pekerjaan tim yang wajib ditangani.
- [ ] NOT-22: Layar log delivery dan routing: pending, sent, failed, ambiguous,
  upaya terakhir, retry/backoff; ulang kirim hanya bagi staf berizin.
- [ ] NOT-23: Monitor lag outbox/queue, notifikasi gagal, event tanpa penerima,
  tugas terlambat dan pengiriman duplikat. Pisahkan “terkirim” dari “dibaca”.
- [ ] NOT-24: Tentukan retensi/arsip inbox dan delivery log; audit finansial tetap mengikuti
  kebijakan audit. Retry kanal yang gagal tidak mengulang kanal yang sudah berhasil.

## Uji penerimaan lintas siklus

- [ ] QA-01: Pembeli kirim RO → staf melihat bell → penawaran terbit → pembeli menerima →
  bayar DP → finance konfirmasi → procurement mendapat tugas → checker menerima →
  invoice pelunasan/biaya → pembeli bayar → gudang packing → dispatch → tracking pelanggan.
- [ ] QA-02: RTS lunas manual → gudang mendapat “Siapkan paket”, tanpa notifikasi DP/
  pengadaan atau invoice ongkir terpisah; tombol dispatch baru aktif ketika prasyarat lengkap.
- [ ] QA-03: PO DP saja tidak menghasilkan “Siap kirim”; pelunasan barang saja masih
  memperhatikan kewajiban biaya/kuantitas terkait. Partial receipt/shipment diarahkan
  pada unit dan paket yang benar.
- [ ] QA-04: Dua staf satu tim: baca, claim, alihkan, selesaikan; pekerjaan tidak
  digandakan dan histori siapa melakukan apa tetap tercatat.
- [ ] QA-05: Request privat hanya terlihat oleh pemilik dan staf berizin; staf gudang
  yang tidak berhak tidak mendapat nominal finansial/preview sensitif.
- [ ] QA-06: Pengguna offline tetap mendapat inbox; worker tanpa sesi memilih penerima
  dengan benar. Restart worker, retry webhook, event replay dan callback berulang
  tidak menggandakan pekerjaan atau mengirim pesan siap kirim dua kali.
- [ ] QA-07: Pembayaran baru lunas ketika reminder sedang diproses → tidak ada pengingat
  basi; tugas batal atau selesai tidak bisa dieksekusi ulang dari notifikasi lama.
- [ ] QA-08: Retur → inspeksi → restock/penggantian/refund → pelanggan menerima hasil;
  maker-checker tetap berlaku dan tiap penanggung jawab mendapat tugas yang sesuai.
- [ ] QA-09: Uji akses langsung API, perubahan izin, pagination, badge unread, keyboard,
  layar ponsel/desktop, loading/error dan teks Indonesia yang mudah dipahami.
- [ ] QA-10: Perbarui seeder perjalanan terhubung agar menghasilkan inbox dan tugas
  nyata yang dapat diteruskan. Seeder yang sekarang menghapus handler notifikasi
  jangan dipakai sebagai bukti fitur notifikasi. Gunakan Mailpit/channel simulasi,
  tanpa broadcast eksternal. Tes database harus memverifikasi koneksi aktual ke
  database test terisolasi sebelum persiapan fixture.

## Definition of done

Setiap baris matriks punya implementasi terverifikasi atau dependensi terbuka yang jelas.
Alur utama RO, PO dan RTS dapat dilanjutkan lintas akun dari notifikasi sampai tindakan
berikutnya tanpa mencari record secara manual. Inbox, status tugas, domain state dan
hasil pengiriman konsisten; tidak ada nominal fiktif, CTA mati, kebocoran lintas pemilik,
duplikasi pekerjaan, atau perubahan status transaksi hanya karena notifikasi dibaca.
Perubahan API disertai regenerasi kontrak serta uji penerimaan terarah.
