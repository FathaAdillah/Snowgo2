import type { paths } from '@snowego/api-types'

type Resource = 'products' | 'variants' | 'categories' | 'brands' | 'collections' | 'tags' | 'attributes' | 'attribute-values' | 'product-media' | 'customers' | 'regions' | 'units' | 'tax-classes' | 'reason-codes' | 'preorder-campaigns' | 'promotions' | 'coupons'
type Page<R extends Resource> = paths[`/admin/${R}`]['get']['responses'][200]['content']['application/json']
export type DirectoryPage = Page<Resource>

function source<R extends Resource>(endpoint: R, title: string, permission: string, fields: Partial<Record<keyof Page<R>['data'][number], string>>) {
  return { endpoint, title, permission, columns: Object.entries(fields).map(([accessorKey, header]) => ({ accessorKey, header: String(header) })) }
}

export const directories = {
  promotions: [
    source('promotions', 'Promosi', 'promotions.promotion.view', { id: 'ID', name: 'Promosi', fixed_amount: 'Diskon (Rp)', percent_bps: 'Diskon (bps)', priority: 'Prioritas', active: 'Aktif' }),
    source('coupons', 'Kupon', 'promotions.coupon.view', { code: 'Kode kupon', promotion_id: 'ID promosi', quota: 'Kuota', per_user_limit: 'Batas per pelanggan', held_qty: 'Ditahan', used_qty: 'Terpakai', active: 'Aktif' })
  ],
  products: [source('products', 'Produk', 'catalog.product.view', { id: 'ID produk', name: 'Produk', slug: 'Slug', status: 'Status' })],
  variants: [source('variants', 'Varian & SKU', 'catalog.variant.view', { sku: 'SKU', name: 'Varian', product_id: 'ID produk', rts_price_amount: 'Harga RTS (Rp)', weight_g: 'Berat (g)' })],
  taxonomy: [
    source('categories', 'Kategori', 'catalog.category.view', { id: 'ID kategori', name: 'Kategori', slug: 'Slug' }),
    source('brands', 'Brand', 'catalog.brand.view', { name: 'Brand', slug: 'Slug' })
  ],
  collections: [
    source('collections', 'Koleksi', 'catalog.collection.view', { name: 'Koleksi', slug: 'Slug' }),
    source('tags', 'Tag', 'catalog.tag.view', { name: 'Tag', slug: 'Slug' })
  ],
  attributes: [
    source('attributes', 'Atribut', 'catalog.attribute.view', { name: 'Atribut', code: 'Kode' }),
    source('attribute-values', 'Nilai atribut', 'catalog.attribute_value.view', { label: 'Nilai', code: 'Kode', attribute_id: 'ID atribut' })
  ],
  media: [source('product-media', 'Media', 'catalog.media.view', { alt: 'Teks alternatif', product_id: 'ID produk', position: 'Urutan' })],
  preorders: [source('preorder-campaigns', 'Kampanye Preorder', 'preorders.campaign.view', { number: 'Nomor', name: 'Kampanye', payment_scheme: 'Pembayaran', status: 'Status' })],
  customers: [source('customers', 'Daftar Pelanggan', 'customers.customer.view', { id: 'ID pelanggan', display_name: 'Pelanggan', email: 'Email', order_count: 'Pesanan' })],
  regions: [source('regions', 'Wilayah', 'geography.region.view', { code: 'Kode', name: 'Wilayah', kind: 'Tingkat', parent_code: 'Kode induk' })],
  references: [
    source('units', 'Satuan', 'geography.unit.view', { code: 'Kode', name: 'Satuan' }),
    source('tax-classes', 'Kelas pajak', 'geography.tax.view', { code: 'Kode', name: 'Pajak', rate_bps: 'Tarif (bps)' }),
    source('reason-codes', 'Kode alasan', 'geography.reason.view', { domain: 'Modul', code: 'Kode', label: 'Alasan' })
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
