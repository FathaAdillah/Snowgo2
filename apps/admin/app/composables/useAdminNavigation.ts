import { directoryLink } from './useDirectories'

export interface NavChild {
  permission?: string | readonly string[]
  label: string
  icon: string
  to?: string
  mode?: { area: 'payment' | 'shipping', hideWhen: string }
}

export interface ProviderModeValues {
  payment: string
  shipping: string
}

export interface NavLink {
  permission: string
  type: 'link'
  label: string
  icon: string
  to: string
}

export interface NavGroup {
  type: 'group'
  label: string
  icon: string
  children: NavChild[]
}

export type NavEntry = NavLink | NavGroup

export const warehouseAccess = ['inventory.warehouse.view', 'inventory.warehouse.create'] as const
export const operationAccess = ['inventory.receipt.create', 'inventory.adjustment.create', 'inventory.adjustment.view'] as const

export function hasPageAccess(permission: unknown, can: (grant: string) => boolean): boolean {
  if (typeof permission === 'string') return can(permission)
  return Array.isArray(permission) && permission.every(p => typeof p === 'string') && permission.some(can)
}

export function filterNavigationByModes(entries: NavEntry[], modes?: ProviderModeValues | null): NavEntry[] {
  return entries.reduce<NavEntry[]>((filtered, entry) => {
    if (entry.type === 'link') {
      filtered.push(entry)
      return filtered
    }
    const children = entry.children.filter(child => !child.mode || !modes || modes[child.mode.area] !== child.mode.hideWhen)
    if (children.length) filtered.push({ ...entry, children })
    return filtered
  }, [])
}

// Menu groups follow docs/07-ADMIN-MENU-MATRIX.md; entries without `to` are not built yet.
export const adminNavigation: NavEntry[] = [
  { type: 'link', label: 'Dashboard', icon: 'i-lucide-layout-grid', to: '/', permission: 'reporting.dashboard.view' },
  {
    type: 'group',
    label: 'Commerce',
    icon: 'i-lucide-shopping-bag',
    children: [
      { label: 'Pesanan & RTS', icon: 'i-lucide-package', to: '/orders', permission: 'orders.order.view' },
      { label: 'Kampanye Preorder', icon: 'i-lucide-calendar-clock', to: '/preorders', permission: 'preorders.campaign.view' },
      { label: 'Batch Pengadaan', icon: 'i-lucide-boxes', to: '/procurement', permission: 'procurement.batch.view' },
      { label: 'Vendor', icon: 'i-lucide-factory', to: '/procurement/vendors', permission: 'procurement.supplier.view' },
      { label: 'Rekap Resi Vendor', icon: 'i-lucide-scan-barcode', to: '/procurement/shipments', permission: 'procurement.batch.view' },
      { label: 'Request Order', icon: 'i-lucide-message-square-quote', to: '/request-orders', permission: 'request_orders.request.view' },
      { label: 'Invoice', icon: 'i-lucide-file-text', to: '/invoices', permission: 'invoicing.invoice.view' },
      { label: 'Return', icon: 'i-lucide-undo-2', to: '/returns', permission: 'returns.return.view' }
    ]
  },
  {
    type: 'group',
    label: 'Keuangan',
    icon: 'i-lucide-wallet',
    children: [
      { label: 'Dashboard Keuangan', icon: 'i-lucide-chart-line', to: '/finance/dashboard', permission: 'reporting.finance.view' },
      { label: 'Pembayaran', icon: 'i-lucide-credit-card', to: '/finance/payments', permission: 'payments.payment.view' },
      { label: 'Rekonsiliasi', icon: 'i-lucide-clipboard-check', to: '/finance/reconciliations', permission: 'payments.reconciliation.view' },
      { label: 'Refund', icon: 'i-lucide-hand-coins', to: '/finance/refunds', permission: 'refunds.refund.view' },
      { label: 'Rekening Tujuan', icon: 'i-lucide-landmark', to: '/finance/banks', permission: 'payments.bank.view', mode: { area: 'payment', hideWhen: 'rajaongkir' } },
      { label: 'Laporan Transaksi', icon: 'i-lucide-chart-column', to: '/finance/transactions', permission: 'reporting.transaction.view' }
    ]
  },
  {
    type: 'group',
    label: 'Pengiriman',
    icon: 'i-lucide-truck',
    children: [
      { label: 'Paket & Dispatch', icon: 'i-lucide-package-check', to: '/shipping/packages', permission: 'shipping.shipment.view' },
      { label: 'Tracking', icon: 'i-lucide-map-pin', to: '/shipping/tracking', permission: 'shipping.shipment.view' },
      { label: 'Kurir', icon: 'i-lucide-route', to: '/shipping/couriers', permission: 'shipping.courier.view', mode: { area: 'shipping', hideWhen: 'rajaongkir' } },
      { label: 'Layanan Kurir', icon: 'i-lucide-route', to: '/shipping/courier-services', permission: 'shipping.service.view', mode: { area: 'shipping', hideWhen: 'rajaongkir' } },
      { label: 'Tarif Kirim', icon: 'i-lucide-route', to: '/shipping/shipping-rates', permission: 'shipping.rate.view', mode: { area: 'shipping', hideWhen: 'rajaongkir' } },
      { label: 'Wilayah & Pemetaan', icon: 'i-lucide-map', to: '/shipping/regions', permission: 'geography.region.view' }
    ]
  },
  {
    type: 'group',
    label: 'Katalog',
    icon: 'i-lucide-tags',
    children: [
      { label: 'Produk', icon: 'i-lucide-shirt', to: '/catalog/products', permission: 'catalog.product.view' },
      { label: 'Varian & SKU', icon: 'i-lucide-layers', to: '/catalog/variants', permission: 'catalog.variant.view' },
      { label: 'Kategori & Brand', icon: 'i-lucide-folder-tree', to: '/catalog/taxonomy', permission: ['catalog.category.view', 'catalog.brand.view'] },
      { label: 'Koleksi & Tag', icon: 'i-lucide-bookmark', to: '/catalog/collections', permission: ['catalog.collection.view', 'catalog.tag.view'] },
      { label: 'Atribut', icon: 'i-lucide-sliders-horizontal', to: '/catalog/attributes', permission: 'catalog.attribute.view' }
    ]
  },
  {
    type: 'group',
    label: 'Inventori',
    icon: 'i-lucide-warehouse',
    children: [
      { label: 'Gudang', icon: 'i-lucide-building-2', to: '/inventory/warehouses', permission: warehouseAccess },
      { label: 'Saldo Stok', icon: 'i-lucide-package-search', to: '/inventory/stock', permission: 'inventory.stock.view' },
      { label: 'Mutasi', icon: 'i-lucide-arrow-left-right', to: '/inventory/movements', permission: 'inventory.movement.view' },
      { label: 'Reservasi', icon: 'i-lucide-lock', to: '/inventory/reservations', permission: 'inventory.reservation.view' },
      { label: 'Penerimaan & Koreksi', icon: 'i-lucide-clipboard-pen', to: '/inventory/operations', permission: operationAccess }
    ]
  },
  {
    type: 'group',
    label: 'Pelanggan',
    icon: 'i-lucide-users',
    children: [{ label: 'Daftar Pelanggan', icon: 'i-lucide-contact-round', to: '/customers', permission: 'customers.customer.view' }]
  },
  {
    type: 'group',
    label: 'Konten & Promo',
    icon: 'i-lucide-megaphone',
    children: [
      { label: 'Konten Storefront', icon: 'i-lucide-panels-top-left', to: '/content', permission: 'content.entry.view' },
      { label: 'Promo & Kupon', icon: 'i-lucide-ticket-percent', ...directoryLink('promotions') }
    ]
  },
  {
    type: 'group',
    label: 'Administrasi',
    icon: 'i-lucide-shield-check',
    children: [
      { label: 'Pengguna', icon: 'i-lucide-user-cog', to: '/staff', permission: 'admin.staff.view' },
      { label: 'Role & Izin', icon: 'i-lucide-key-round', to: '/roles', permission: 'admin.roles.view' },
      { label: 'Audit Log', icon: 'i-lucide-scroll-text', to: '/audit', permission: 'admin.audit.view' },
      { label: 'Pengaturan Toko', icon: 'i-lucide-settings', to: '/shop-settings', permission: 'admin.setting.view' },
      { label: 'Integrasi', icon: 'i-lucide-plug' }
    ]
  }
]

function matches(path: string, to?: string) {
  if (!to) {
    return false
  }
  return to === '/' ? path === '/' : path === to || path.startsWith(`${to}/`)
}

export function useAdminNavigation() {
  const route = useRoute()

  const active = computed(() => {
    if (matches(route.path, '/settings')) return { label: 'Setting' }
    for (const entry of adminNavigation) {
      if (entry.type === 'link' && matches(route.path, entry.to)) {
        return { label: entry.label }
      }
      if (entry.type === 'group') {
        const child = entry.children.find(item => matches(route.path, item.to))
        if (child) {
          return { group: entry.label, label: child.label }
        }
      }
    }
    return { label: 'Dashboard' }
  })

  const isGroupActive = (group: NavGroup) => group.children.some(child => matches(route.path, child.to))

  return { active, isGroupActive }
}
