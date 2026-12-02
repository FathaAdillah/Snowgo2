export type StatusColor = 'success' | 'warning' | 'error' | 'info' | 'primary' | 'neutral'

const labels: Record<string, string> = {
  ACTIVE: 'Aktif',
  ACCEPTED: 'Diterima',
  APPLIED: 'Diterapkan',
  APPROVED: 'Disetujui',
  ARCHIVED: 'Diarsipkan',
  AT_DESTINATION_WAREHOUSE: 'Tiba di gudang tujuan',
  AT_ORIGIN_WAREHOUSE: 'Tiba di gudang asal',
  AWAITING_SHIPMENT: 'Menunggu pengiriman',
  CANCELLED: 'Dibatalkan',
  CITY: 'Kota',
  CLOSED: 'Ditutup',
  COMMITTED: 'Dialokasikan',
  COMPLETED: 'Selesai',
  CONFIRMED: 'Dikonfirmasi',
  CONSUMED: 'Terpakai',
  CONVERTED_TO_ORDER: 'Menjadi pesanan',
  COUNTRY: 'Negara',
  DELIVERED: 'Terkirim',
  DEPOSIT_ONLY: 'Hanya DP',
  DISTRICT: 'Kecamatan',
  DISABLED: 'Nonaktif',
  DRAFT: 'Draf',
  EXPIRED: 'Kedaluwarsa',
  FAILED: 'Gagal',
  FEATURED: 'Unggulan',
  FIXED: 'Nominal tetap',
  FULFILLING: 'Sedang dipenuhi',
  FULL: 'Penuh',
  FULL_ONLY: 'Hanya lunas',
  FULL_OR_DEPOSIT: 'Lunas atau DP',
  IN_PROGRESS: 'Sedang berlangsung',
  IN_PROCUREMENT: 'Dalam pengadaan',
  IN_TRANSIT: 'Dalam perjalanan',
  IMPORT_FEE_ASSESSMENT: 'Penilaian biaya impor',
  INSPECTING: 'Sedang diperiksa',
  INSPECTION_FAILED: 'Gagal inspeksi',
  INTERNATIONAL_TRANSIT: 'Transit internasional',
  INVITED: 'Diundang',
  ITEM: 'Per item',
  ISSUED: 'Diterbitkan',
  NEED_INFORMATION: 'Perlu informasi',
  OPEN: 'Terbuka',
  ORDER: 'Pesanan',
  ORDER_STATUS: 'Status pesanan',
  OUT_FOR_DELIVERY: 'Dalam pengantaran',
  PAID: 'Lunas',
  PARTIAL: 'Sebagian',
  PARTIALLY_REFUNDED: 'Refund sebagian',
  PENDING: 'Menunggu',
  PENDING_PAYMENT: 'Menunggu pembayaran',
  PENDING_PURCHASE: 'Menunggu pembelian',
  PACKING: 'Sedang dikemas',
  PACKED: 'Dikemas',
  PERCENT: 'Persentase',
  PICKED_UP: 'Telah dijemput',
  PO: 'Preorder',
  PREORDER: 'Preorder',
  PROVINCE: 'Provinsi',
  PUBLISHED: 'Diterbitkan',
  PURCHASED: 'Sudah dibeli',
  QUOTED: 'Ditawarkan',
  READY: 'Siap',
  READY_FOR_DISPATCH: 'Siap dikirim',
  READY_TO_SHIP: 'Ready Stock',
  RECEIVED: 'Barang diterima',
  REFUNDED: 'Refund penuh',
  REFUND: 'Pengembalian dana',
  REJECTED: 'Ditolak',
  RELEASED: 'Dilepas',
  REPAIR: 'Perbaikan',
  REPLACEMENT: 'Penggantian',
  REQUEST_ORDER: 'Request Order',
  REQUESTED: 'Diajukan',
  RESOLVED: 'Diselesaikan',
  REVISION_REQUESTED: 'Diminta revisi',
  RETURNED: 'Diretur',
  RTS: 'Ready Stock',
  SCHEDULED: 'Terjadwal',
  SELLER_SHIPPED: 'Dikirim pemasok',
  SHIP_MISSING_ITEM: 'Kirim barang yang kurang',
  SUBMITTED: 'Diajukan',
  SUPPORT_ACCESS: 'Akses dukungan',
  UNDER_REVIEW: 'Sedang ditinjau',
  UNPAID: 'Belum dibayar',
  VOID: 'Dibatalkan',
  WAITING_CONFIRMATION: 'Menunggu konfirmasi',
  1: 'Aktif',
  0: 'Diarsipkan',
  active: 'Aktif',
  disabled: 'Nonaktif',
  invited: 'Diundang',
  preorder: 'Preorder',
  ready_stock: 'Ready Stock',
  request_order: 'Request Order',
  SENT: 'Terkirim',
  PROCESSING: 'Sedang diproses',
  RENDERING: 'Sedang dibuat',
  DEFAULT: 'Utama',
  PAGE: 'Halaman',
  FAQ: 'FAQ',
  BANNER: 'Banner',
  ACCEPT: 'Terima',
  FAIL: 'Gagal',
  RESTOCK: 'Restok',
  DAMAGE: 'Rusak',
  NO_RECEIPT: 'Tidak diterima',
  DEPOSIT: 'Uang muka',
  SHIPPED: 'Dikirim vendor',
  ARRIVED_IN_INDONESIA: 'Tiba di Indonesia',
  AT_WAREHOUSE: 'Tiba di gudang',
  PROBLEM: 'Bermasalah'
}

const successValues = new Set([
  'ACTIVE', 'APPLIED', 'APPROVED', 'ACCEPTED', 'COMMITTED', 'COMPLETED', 'CONFIRMED',
  'CONSUMED', 'CONVERTED_TO_ORDER', 'DELIVERED', 'PAID', 'PUBLISHED',
  'READY', 'REFUNDED', 'RESOLVED', 'AT_WAREHOUSE', 'active', '1'
])
const warningValues = new Set([
  'AWAITING_SHIPMENT', 'INSPECTING', 'NEED_INFORMATION', 'PARTIALLY_REFUNDED', 'PENDING', 'PENDING_PAYMENT',
  'PENDING_PURCHASE', 'REQUESTED', 'REVISION_REQUESTED', 'SUBMITTED', 'UNDER_REVIEW', 'UNPAID',
  'WAITING_CONFIRMATION', 'invited'
])
const infoValues = new Set([
  'FULFILLING', 'RECEIVED', 'IN_PROGRESS', 'IN_PROCUREMENT', 'IN_TRANSIT', 'INTERNATIONAL_TRANSIT',
  'ISSUED', 'OPEN', 'OUT_FOR_DELIVERY', 'PICKED_UP', 'QUOTED', 'SCHEDULED', 'SELLER_SHIPPED',
  'PURCHASED', 'AT_ORIGIN_WAREHOUSE', 'AT_DESTINATION_WAREHOUSE', 'SENT', 'PROCESSING',
  'RENDERING', 'SHIPPED', 'ARRIVED_IN_INDONESIA'
])
const errorValues = new Set([
  'CANCELLED', 'DISABLED', 'EXPIRED', 'FAILED', 'INSPECTION_FAILED', 'REJECTED',
  'RETURNED', 'VOID', 'PROBLEM', 'disabled'
])
const primaryValues = new Set([
  'READY_TO_SHIP', 'PREORDER', 'REQUEST_ORDER', 'RTS', 'PO', 'ready_stock', 'preorder',
  'request_order', 'FULL', 'PARTIAL', 'ITEM', 'FIXED', 'PERCENT', 'ORDER', 'ORDER_STATUS',
  'SUPPORT_ACCESS'
])

export function statusMeta(value: string | boolean | null | undefined): { label: string, color: StatusColor } {
  if (value === true || value === 'true') return { label: 'Aktif', color: 'success' }
  if (value === false || value === 'false') return { label: 'Tidak aktif', color: 'neutral' }
  if (value == null || value === '') return { label: '—', color: 'neutral' }

  const fallback = value
    .split(/[_\s]+/)
    .filter(Boolean)
    .map((word, index) => {
      if (index === 0) return word.charAt(0).toUpperCase() + word.slice(1).toLowerCase()
      return word.toLowerCase()
    })
    .join(' ')

  const label = labels[value] ?? stockMovementLabels[value] ?? fallback
  let color: StatusColor = 'neutral'
  if (successValues.has(value)) color = 'success'
  else if (warningValues.has(value)) color = 'warning'
  else if (infoValues.has(value)) color = 'info'
  else if (errorValues.has(value)) color = 'error'
  else if (primaryValues.has(value)) color = 'primary'
  return { label, color }
}

export function statusLabelsFor<const Values extends readonly string[]>(values: Values): Record<Values[number], string> {
  return Object.fromEntries(values.map(value => [value, statusMeta(value).label])) as Record<Values[number], string>
}

export const requestOrderStatuses = statusLabelsFor([
  'SUBMITTED', 'UNDER_REVIEW', 'NEED_INFORMATION', 'QUOTED', 'REVISION_REQUESTED',
  'CONVERTED_TO_ORDER', 'EXPIRED', 'REJECTED', 'CANCELLED'
])

export const reviewActionLabels = {
  START: 'Mulai review',
  NEED_INFORMATION: 'Minta informasi',
  REJECT: 'Tolak request',
  REOPEN: 'Buka kembali'
}

export const procurementStatuses = statusLabelsFor(['OPEN', 'IN_PROGRESS', 'RECEIVED', 'CANCELLED', 'CLOSED'])
export const procurementStages = statusLabelsFor([
  'PENDING_PURCHASE', 'PURCHASED', 'SELLER_SHIPPED', 'AT_ORIGIN_WAREHOUSE',
  'INTERNATIONAL_TRANSIT', 'AT_DESTINATION_WAREHOUSE', 'IMPORT_FEE_ASSESSMENT',
  'RECEIVED', 'FAILED'
])

export const reservationStatuses = statusLabelsFor(['ACTIVE', 'COMMITTED', 'EXPIRED', 'RELEASED', 'CONSUMED'])

export const stockMovementLabels: Record<string, string> = {
  INITIAL: 'Saldo pembuka',
  PURCHASE: 'Penerimaan',
  ADJUSTMENT_IN: 'Koreksi masuk',
  ADJUSTMENT_OUT: 'Koreksi keluar',
  RESERVATION: 'Reservasi',
  RESERVATION_RELEASE: 'Pelepasan reservasi',
  COMMIT: 'Alokasi lunas',
  COMMIT_RELEASE: 'Pelepasan alokasi',
  SALE: 'Pengiriman',
  RETURN: 'Restok retur',
  REPLACEMENT: 'Pengiriman pengganti'
}

export const methodLabels: Record<string, { label: string, color: string }> = {
  ready_stock: { label: statusMeta('ready_stock').label, color: 'bg-primary' },
  preorder: { label: statusMeta('preorder').label, color: 'bg-secondary' },
  request_order: { label: statusMeta('request_order').label, color: 'bg-warning' }
}
