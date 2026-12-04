const groups = {
  success: { RTS: 'Siap kirim', READY_TO_SHIP: 'Siap kirim', ACCEPTED: 'Diterima', APPROVED: 'Disetujui', CONFIRMED: 'Dikonfirmasi', COMPLETED: 'Selesai', DELIVERED: 'Terkirim', PAID: 'Lunas', READY: 'Siap', RECEIVED: 'Diterima', REFUNDED: 'Dana dikembalikan', RESOLVED: 'Selesai', CONVERTED_TO_ORDER: 'Pesanan dibuat', VERIFIED: 'Terverifikasi', SETTLED: 'Selesai' },
  pink: { PO: 'Preorder', PREORDER: 'Preorder' },
  purple: { REQUEST_ORDER: 'Request Order' },
  pending: { REQUESTED: 'Diajukan', SUBMITTED: 'Diajukan', PROPOSED: 'Menunggu persetujuan', PENDING: 'Menunggu', UNPAID: 'Belum dibayar', PENDING_PAYMENT: 'Menunggu pembayaran', WAITING_CONFIRMATION: 'Menunggu konfirmasi', PARTIALLY_PAID: 'Dibayar sebagian', UNDER_REVIEW: 'Sedang ditinjau', NEED_INFORMATION: 'Perlu informasi', REVISION_REQUESTED: 'Perlu revisi', AWAITING_SHIPMENT: 'Menunggu pengiriman', AWAITING_STOCK: 'Menunggu ketersediaan barang', READY_TO_PACK: 'Siap dikemas', UNFULFILLED: 'Belum dipenuhi', PENDING_SCAN: 'Menunggu pemeriksaan', ISSUED: 'Perlu dibayar' },
  info: { READY_FOR_DISPATCH: 'Siap dikirim', PACKED: 'Dikemas', PACKING: 'Sedang dikemas', PROCESSING: 'Diproses', FULFILLING: 'Sedang dipenuhi', IN_PROGRESS: 'Dalam proses', PICKED_UP: 'Dijemput kurir', IN_TRANSIT: 'Dalam perjalanan', OUT_FOR_DELIVERY: 'Diantar ke penerima', SHIPPED: 'Dikirim', QUOTED: 'Penawaran tersedia', SENT: 'Dikirim', INSPECTING: 'Sedang diperiksa', RENDERING: 'Sedang dibuat', PARTIALLY_FULFILLED: 'Dipenuhi sebagian', PARTIALLY_REFUNDED: 'Dana dikembalikan sebagian', SCANNING: 'Sedang diperiksa', OPEN: 'Dibuka', SCHEDULED: 'Terjadwal', DRAFT: 'Draf' },
  danger: { VOID: 'Dibatalkan', FAILED: 'Gagal', REJECTED: 'Ditolak', EXPIRED: 'Kedaluwarsa', CANCELLED: 'Dibatalkan', RETURNED: 'Dikembalikan', INSPECTION_FAILED: 'Tidak lolos pemeriksaan', DECLINED: 'Ditolak' },
  neutral: { SOLD_OUT: 'Habis', CLOSED: 'Ditutup' }
} as const

const states = new Map(Object.entries(groups).flatMap(([tone, entries]) => Object.entries(entries).map(([code, label]) => [code, { label, tone }] as const)))
export const customerState = (value?: string | null) => states.get(value ?? '') ?? { label: 'Status belum tersedia', tone: 'neutral' }
