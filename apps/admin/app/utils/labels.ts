// Human-readable Indonesian labels for system codes. Codes stay the API contract; staff read labels.
import { statusMeta } from './status'

/** Seeded reason codes per domain. `/admin/reason-codes` overrides these when the reader may list them. */
export const reasonDefaults: Record<string, Record<string, string>> = {
  orders: { CUSTOMER_REQUEST: 'Permintaan pelanggan', OUT_OF_STOCK: 'Stok tidak tersedia', PAYMENT_ISSUE: 'Masalah pembayaran', CAMPAIGN_CHANGE: 'Perubahan jadwal kampanye' },
  request_orders: { UNAVAILABLE: 'Barang tidak tersedia', PRICE_CHANGED: 'Harga berubah', CUSTOMER_DECLINED: 'Pelanggan menolak' },
  returns: { DAMAGED_ON_ARRIVAL: 'Rusak saat diterima', WRONG_ITEM: 'Barang tidak sesuai', MISSING_PART: 'Kelengkapan kurang', NOT_AS_DESCRIBED: 'Tidak sesuai deskripsi' },
  inventory: { INITIAL: 'Stok awal', PURCHASE: 'Pembelian dari supplier', STOCK_COUNT: 'Koreksi stock opname', DAMAGED: 'Barang rusak', LOST: 'Barang hilang', RETURN_RESTOCK: 'Retur layak jual' },
  refunds: { CUSTOMER_CANCEL: 'Pembatalan pelanggan', OUT_OF_STOCK: 'Stok tidak tersedia', RETURN_APPROVED: 'Retur disetujui', OVERPAYMENT: 'Kelebihan bayar' },
  shipping: { ADDRESS_ISSUE: 'Alamat bermasalah', LOST_IN_TRANSIT: 'Hilang dalam pengiriman', DAMAGED_IN_TRANSIT: 'Rusak dalam pengiriman', COURIER_DELAY: 'Kurir terlambat' },
  payments: { AMOUNT_MISMATCH: 'Nominal tidak sesuai', PROOF_UNREADABLE: 'Bukti tidak terbaca', DUPLICATE_PROOF: 'Bukti ganda', NOT_RECEIVED: 'Dana belum masuk' },
  invoicing: { PRICE_CORRECTION: 'Koreksi harga', SHIPPING_ADJUSTMENT: 'Penyesuaian ongkir', CUSTOMER_REQUEST: 'Permintaan pelanggan' },
  procurement: { SUPPLIER_SHORTAGE: 'Kekurangan dari supplier', SUPPLIER_DELAY: 'Keterlambatan supplier', QUALITY_ISSUE: 'Masalah kualitas' }
}

const allReasons: Record<string, string> = Object.assign({}, ...Object.values(reasonDefaults))

/** Label for a reason code; unknown codes fall back to a readable sentence, never the raw enum. */
export function reasonLabel(code: string | null | undefined, domain?: string) {
  if (!code) return '—'
  return (domain && reasonDefaults[domain]?.[code]) ?? allReasons[code] ?? statusMeta(code).label
}

export const chargeTypeLabels: Record<string, string> = {
  IMPORT_TAX: 'Pajak impor',
  INTERNATIONAL_SHIPPING: 'Ongkir internasional',
  SERVICE_FEE: 'Biaya layanan',
  DOMESTIC_SHIPPING: 'Ongkir domestik',
  ITEM: 'Barang',
  SHIPPING: 'Ongkos kirim',
  DISCOUNT: 'Diskon',
  TAX: 'Pajak'
}

export const authenticityLabels: Record<string, string> = { OFFICIAL: 'Resmi', UNOFFICIAL: 'Tidak resmi', UNKNOWN: 'Belum diketahui' }
export const regionKindLabels: Record<string, string> = { COUNTRY: 'Negara', PROVINCE: 'Provinsi', CITY: 'Kota/Kabupaten', DISTRICT: 'Kecamatan' }
export const historyDimensionLabels: Record<string, string> = { ORDER: 'Pesanan', PAYMENT: 'Pembayaran', FULFILLMENT: 'Pengiriman', order: 'Pesanan', payment: 'Pembayaran', fulfillment: 'Pengiriman' }
export const providerLabels: Record<string, string> = { MANUAL: 'Transfer manual', KOMERCE: 'Komerce', API_CO_ID: 'Penyedia terdahulu', manual: 'Transfer manual', komerce: 'Komerce', rajaongkir: 'RajaOngkir' }

export function labelOf(map: Record<string, string>, value: string | null | undefined) {
  if (!value) return '—'
  return map[value] ?? statusMeta(value).label
}

export function selectItems(map: Record<string, string>) {
  return Object.entries(map).map(([value, label]) => ({ value, label }))
}

export interface RemoteChoice { value: string | number, label: string, description?: string }

/** URL slug: lower-case letters, digits and single hyphens. */
export function slugify(value: string) {
  return value.normalize('NFKD').replace(/[\u0300-\u036f]/g, '').toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '')
}
