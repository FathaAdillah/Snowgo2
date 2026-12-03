import type { paths } from '@snowego/api-types'

type Json200<Operation> = Operation extends { responses: { 200: { content: { 'application/json': infer Result } } } } ? Result : never
export type StoreRead<P extends keyof paths> = Json200<paths[P]['get']>
export type ProductCard = StoreRead<'/products'>['data'][number]
export const preorderDeadline = (iso: string) => new Intl.DateTimeFormat('id-ID', { timeZone: 'Asia/Jakarta', day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }).format(new Date(iso)) + ' WIB'
export const invoicePurpose = { FULL_PAYMENT: 'Pembayaran penuh', DEPOSIT: 'Uang muka', BALANCE: 'Pelunasan', ADDITIONAL_CHARGE: 'Biaya tambahan' }
export function customerInvoiceTitle(bill: StoreRead<'/invoices'>['data'][number]) {
  if (bill.items.some(item => item.type === 'DOMESTIC_SHIPPING')) {
    if (bill.purpose === 'ADDITIONAL_CHARGE') return 'Ongkir lokal'
    if (bill.purpose === 'FULL_PAYMENT') return 'Pembayaran barang & ongkir'
  }
  return invoicePurpose[bill.purpose]
}
export const invoiceState = { ISSUED: 'Perlu dibayar', PAID: 'Lunas', VOID: 'Dibatalkan' }
export function customerDate(value: string | null) {
  if (!value) return 'Belum ditetapkan'
  const date = new Date(value)
  return Number.isNaN(date.getTime()) ? 'Belum ditetapkan' : new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'short', year: 'numeric', timeZone: 'Asia/Jakarta' }).format(date)
}
export const rupiah = (amount: number) => new Intl.NumberFormat('id-ID', { style: 'currency', currency: 'IDR', maximumFractionDigits: 0 }).format(amount)

export function useStoreSeo(title: () => string, description: () => string, canonicalPath: () => string) {
  const config = useRuntimeConfig()
  const canonical = computed(() => new URL(canonicalPath(), config.public.siteUrl).href)
  useSeoMeta({ title, description, ogTitle: title, ogDescription: description, ogUrl: canonical })
  useHead(() => ({ link: [{ rel: 'canonical', href: canonical.value }] }))
}
