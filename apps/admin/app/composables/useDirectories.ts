import type { paths } from '@snowego/api-types'

type Resource = 'products' | 'variants' | 'categories' | 'brands' | 'collections' | 'tags' | 'attributes' | 'attribute-values' | 'product-media' | 'customers' | 'regions' | 'units' | 'tax-classes' | 'reason-codes' | 'preorder-campaigns' | 'promotions' | 'coupons' | 'orders' | 'warehouses' | 'couriers' | 'courier-services' | 'shipping-rates' | 'stock-levels'
type Page<R extends Resource> = paths[`/admin/${R}`]['get']['responses'][200]['content']['application/json']
export type DirectoryPage = Page<Resource>

function source<R extends Resource>(endpoint: R, title: string, permission: string, fields: Partial<Record<keyof Page<R>['data'][number], string>>) {
  return { endpoint, title, permission, columns: Object.entries(fields).map(([accessorKey, header]) => ({ accessorKey, header: String(header) })) }
}

export const directories = {
  promotions: [
    source('promotions', 'Promosi', 'promotions.promotion.view', { id: 'ID', name: 'Promosi', fixed_amount: 'Diskon (Rp)', percent_bps: 'Diskon (bps)', priority: 'Prioritas', active: 'Aktif' }),
    source('coupons', 'Kupon', 'promotions.coupon.view', { code: 'Kode kupon', promotion_id: 'ID promosi', quota: 'Kuota', per_user_limit: 'Batas per pelanggan', held_qty: 'Ditahan', used_qty: 'Terpakai', active: 'Aktif' })
  ]
}

export type DirectoryKey = keyof typeof directories
export type DirectorySource = (typeof directories)[DirectoryKey][number]

export function directoryLink(key: DirectoryKey) {
  return { to: `/directory/${key}`, permission: directories[key].map(r => r.permission) }
}

export function directorySources(key: unknown): DirectorySource[] {
  return typeof key === 'string' && Object.hasOwn(directories, key) ? directories[key as DirectoryKey] : []
}
