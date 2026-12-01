import type { paths } from '@snowego/api-types'
import { statusLabelsFor } from '~/utils/status'

export type InvoicePage = paths['/admin/invoices']['get']['responses'][200]['content']['application/json']
export type InvoiceDetail = paths['/admin/invoices/{number}']['get']['responses'][200]['content']['application/json']
export const invoicesApi = '/api/v1/admin/invoices'
export const invoiceStatus = statusLabelsFor(['ISSUED', 'VOID', 'PAID'])
export const invoicePurpose = { FULL_PAYMENT: 'Pembayaran penuh', DEPOSIT: 'Uang muka', BALANCE: 'Pelunasan', ADDITIONAL_CHARGE: 'Biaya tambahan' }
export const invoicePdfStatus = statusLabelsFor(['PENDING', 'RENDERING', 'FAILED', 'READY'])
export const invoiceMoney = (value: number) => `Rp ${value.toLocaleString('id-ID')}`
