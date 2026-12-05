import assert from 'node:assert/strict'
import { after, test } from 'node:test'
import { fileURLToPath } from 'node:url'
import vue from '@vitejs/plugin-vue'
import { createServer } from 'vite'
import { computed, createSSRApp, h, onMounted, onUnmounted, reactive, ref, useTemplateRef, watch } from 'vue'
import { renderToString } from 'vue/server-renderer'

const server = await createServer({
  configFile: false, plugins: [vue()], resolve: { alias: { '~': fileURLToPath(new URL('../app', import.meta.url)) } },
  server: { middlewareMode: true, hmr: false, ws: false }, appType: 'custom'
})
after(() => server.close())
const load = async path => (await server.ssrLoadModule(`/app/${path}`)).default
const inventory = await server.ssrLoadModule('/app/composables/useInventory.ts')
const listFilters = await server.ssrLoadModule('/app/composables/useListFilters.ts')
const routeTab = await server.ssrLoadModule('/app/composables/useRouteTab.ts')
const procurement = await server.ssrLoadModule('/app/composables/useProcurement.ts')
const requestOrders = await server.ssrLoadModule('/app/composables/useRequestOrders.ts')
const { adminNavigation, hasPageAccess } = await server.ssrLoadModule('/app/composables/useAdminNavigation.ts')
const { directorySources } = await server.ssrLoadModule('/app/composables/useDirectories.ts')
const caseActions = await server.ssrLoadModule('/app/composables/useCaseAction.ts')
const { statusMeta } = await server.ssrLoadModule('/app/utils/status.ts')
const format = await server.ssrLoadModule('/app/utils/format.ts')
const components = {}
components.ShippingBalanceCard = await load('components/ShippingBalanceCard.vue')
components.ShippingPackagePlanner = await load('components/ShippingPackagePlanner.vue')
components.AdminCursorPagination = await load('components/AdminCursorPagination.vue')
for (const name of ['AdminFormModal', 'AdminPage', 'AdminRowAction', 'CatalogResourceManager', 'CouponManager', 'DetailList', 'DirectoryTable', 'InventoryListTable', 'InventoryWarehouseList', 'InventoryAdjustmentList', 'InventoryStockForm', 'InventoryWarehouseForm', 'InventoryWarehousePicker', 'RemoteSelect', 'ReasonSelect', 'ShippingPackageList', 'StatusBadge', 'StatusSelect']) {
  components[name] = await load(`components/${name}.vue`)
}
const wh = { id: 9, code: 'BDG', name: 'Bandung', active: true, is_default: false, district_code: '11.01.01', address: 'Jalan A' }

test('directory links accept the individual view permissions of their resources', () => {
  const links = adminNavigation.flatMap(entry => entry.children ?? []).filter(row => row.to?.startsWith('/directory/'))
  assert.equal(links.length, 1)
  for (const link of links) {
    const sources = directorySources(link.to.split('/').pop())
    assert.ok(sources.length)
    assert.equal(hasPageAccess(link.permission, () => false), false)
    for (const resource of sources) {
      const can = grant => grant === resource.permission
      assert.equal(hasPageAccess(link.permission, can), true)
      assert.deepEqual(sources.filter(s => can(s.permission)), [resource])
    }
  }
  assert.deepEqual(directorySources('constructor'), [])
})

test('region mapping remains available to authorized staff in any shipping mode', async () => {
  const region = { id: 12, code: 'BDG', name: 'Bandung', kind: 'DISTRICT', parent_code: '32', active: true, komerce_destination_id: null, komerce_destination_label: null }
  const page = await render('pages/shipping/regions', ['geography.region.view', 'shipping.region.map'], { rows: [region] })

  assert.equal(page.meta.permission, 'geography.region.view')
  assert.ok(page.buttons['Petakan Bandung'])
  page.buttons['Petakan Bandung'].onClick({ detail: 0 })
  assert.equal(page.state.selectedRegion.value.name, 'Bandung')
  assert.deepEqual(page.requests.map(page.requestUrl), ['/api/v1/admin/regions', '/api/v1/admin/regions'])
})

test('shipping balance refresh distinguishes zero, failures, pending requests and permissions', async () => {
  const originalFetch = globalThis.$fetch
  const originalError = globalThis.authErrorMessage
  let calls = 0, resolveBalance
  const balance = { balance: 0, currency: 'IDR', status: 'active', environment: 'sandbox',
    checked_at: '2026-12-03T00:00:00Z', updated_at: '2026-12-02T23:59:00Z' }
  try {
    globalThis.authErrorMessage = error => error.message
    globalThis.$fetch = (url) => {
      assert.equal(url, '/api/v1/admin/shipping-balance')
      calls++
      return new Promise((resolve) => {
        resolveBalance = resolve
      })
    }
    const grants = ['shipping.shipment.view', 'shipping.awb.create']
    const page = await render('components/ShippingBalanceCard', grants)
    assert.match(page.html, /Belum diperiksa/)
    assert.ok(page.buttons['Perbarui saldo'])
    assert.equal(calls, 0)
    const pending = page.state.refreshBalance()
    await page.state.refreshBalance()
    assert.equal(page.state.loading.value, true)
    assert.equal(calls, 1)
    resolveBalance({ data: balance })
    await pending
    assert.equal(page.state.wallet.value.balance, 0)
    assert.equal(page.state.loading.value, false)
    globalThis.$fetch = async () => {
      throw new Error('Provider tidak tersedia')
    }
    await page.state.refreshBalance()
    assert.equal(page.state.wallet.value.balance, 0)
    assert.equal(page.state.problem.value, 'Provider tidak tersedia')
    const stale = await render('components/ShippingBalanceCard', grants, { prepare(state) {
      state.wallet.value = balance
      state.problem.value = 'Provider tidak tersedia'
    } })
    assert.match(stale.html, /Sandbox · akun uji/)
    assert.match(stale.html, /Rp\s*0/)
    assert.match(stale.html, /hasil pemeriksaan terakhir dan belum diperbarui/)
    globalThis.$fetch = async () => ({ data: { ...balance, balance: 250000 } })
    await page.state.refreshBalance()
    assert.equal(page.state.wallet.value.balance, 250000)
    assert.equal(page.state.problem.value, '')
    const denied = await render('components/ShippingBalanceCard', ['shipping.shipment.view'])
    assert.equal(denied.buttons['Perbarui saldo'], undefined)
    await denied.state.refreshBalance()
    assert.equal(denied.state.wallet.value, undefined)
  } finally {
    if (originalFetch === undefined) delete globalThis.$fetch
    else globalThis.$fetch = originalFetch
    if (originalError === undefined) delete globalThis.authErrorMessage
    else globalThis.authErrorMessage = originalError
  }
})

test('uncertain Komerce shipments stay operable and require a confirmed acknowledged retry', async () => {
  const shipment = {
    number: 'SHP-1',
    order_number: 'ORD-1',
    method: 'READY_TO_SHIP',
    status: 'PENDING',
    packing_status: 'READY_FOR_DISPATCH',
    carrier_label: 'Komerce',
    service_code: 'REG',
    tracking_number: null,
    provider: 'KOMERCE',
    provider_order_no: null,
    provider_order_state: 'UNCERTAIN',
    items: [],
    tracking: []
  }
  const page = await render('components/ShippingPackageList', ['shipping.awb.create'], { rows: [shipment], selected: shipment })

  assert.match(page.html, /Status order Komerce belum pasti/)
  assert.ok(page.buttons['Coba ulang setelah pemeriksaan'])
  assert.deepEqual(page.requests.map(request => request.url), [`${inventory.inventoryApi}/shipments`])

  const originalWindow = globalThis.window
  let confirmations = 0
  globalThis.window = {
    confirm: () => {
      confirmations++
      return true
    }
  }
  try {
    page.buttons['Coba ulang setelah pemeriksaan'].onClick()
  } finally {
    if (originalWindow === undefined) delete globalThis.window
    else globalThis.window = originalWindow
  }

  assert.equal(confirmations, 1)
  assert.deepEqual(page.state.action.value.body, { acknowledge_uncertain: true })
  assert.match(page.state.action.value.url, /shipments\/SHP-1\/komerce-orders$/)
})

test('package actions follow packing, order, pickup, label and physical handover stages', async () => {
  const base = { number: 'SHP-1', order_number: 'ORD-1', method: 'READY_TO_SHIP', status: 'PENDING',
    packing_status: 'PENDING', carrier_label: 'Komerce', service_code: 'REG', provider: 'KOMERCE',
    provider_order_no: null, provider_awb: null, provider_order_state: 'NONE', items: [], tracking: [] }
  const grants = ['shipping.awb.create', 'shipping.pickup.create', 'shipping.label.print', 'shipping.shipment.manage', 'shipping.shipment.dispatch', 'orders.packing.manage']
  const workflowActions = ['Buat order pengiriman', 'Jadwalkan pickup', 'Cetak label', 'Konfirmasi serah terima']
  const stages = [
    [{}, []],
    [{ packing_status: 'READY_FOR_DISPATCH' }, ['Buat order pengiriman']],
    [{ packing_status: 'READY_FOR_DISPATCH', provider_order_no: 'KOM-1', provider_order_state: 'CREATED' }, ['Jadwalkan pickup']],
    [{ packing_status: 'READY_FOR_DISPATCH', provider_order_no: 'KOM-1', provider_order_state: 'AWB_ISSUED', provider_awb: 'AWB-1' }, ['Cetak label', 'Konfirmasi serah terima']]
  ]
  for (const [overrides, expected] of stages) {
    const shipment = { ...base, ...overrides }
    const page = await render('components/ShippingPackageList', grants, { rows: [shipment], selected: shipment })
    assert.deepEqual(workflowActions.filter(label => page.buttons[label]), expected)
    if (expected.includes('Jadwalkan pickup')) {
      page.buttons['Jadwalkan pickup'].onClick()
      assert.deepEqual(page.state.pickupSelection.value, ['SHP-1'])
      assert.equal(page.state.selected.value, undefined)
    }
  }
  for (const [overrides, expected] of [
    [{ status: 'PICKED_UP' }, ['Cetak label']],
    [{ status: 'CANCELLED' }, []],
    [{ status: 'PICKED_UP', provider_sandbox: true }, ['Cetak label']],
    [{ status: 'PICKED_UP', provider_sandbox: true, provider_awb: null }, []]
  ]) {
    const shipment = { ...base, ...stages[3][0], ...overrides }
    const page = await render('components/ShippingPackageList', grants, { rows: [shipment], selected: shipment })
    assert.deepEqual(workflowActions.filter(label => page.buttons[label]), expected)
  }
  const scheduled = { ...base, ...stages[3][0] }
  const reader = await render('components/ShippingPackageList', ['shipping.shipment.view'], { rows: [scheduled], selected: scheduled })
  assert.deepEqual(workflowActions.filter(label => reader.buttons[label]), [])
})

test('partial pickup results retain only unsuccessful packages for follow-up', async () => {
  const page = await render('components/ShippingPackageList', ['shipping.pickup.create'], { rows: [], prepare(state) {
    state.action.value = { url: '/api/v1/admin/komerce-pickups', method: 'POST', label: 'Jadwalkan pickup' }
  } })
  page.state.pickupSelection.value = ['SHP-1', 'SHP-2']
  assert.equal(page.confirmations[0]['success-message'] ?? page.confirmations[0].successMessage, false)
  await page.confirmations[0].onSaved({ data: [{ shipment_number: 'SHP-1', status: 'SCHEDULED' }, { shipment_number: 'SHP-2', status: 'FAILED' }] })
  assert.deepEqual(page.state.pickupSelection.value, ['SHP-2'])
  assert.equal(page.state.pickupResults.value[1].status, 'FAILED')
  assert.equal(page.toasts.length, 1)
  assert.equal(page.toasts[0].color, 'warning')
  assert.match(page.toasts[0].title, /1 paket terjadwal; 1 pengajuan ditolak/)
})

test('pickup confirmation suppresses the generic success toast while normal actions retain it', async () => {
  const originalFetch = globalThis.$fetch
  globalThis.$fetch = async () => ({ data: [{ shipment_number: 'SHP-1', status: 'FAILED' }] })
  const action = { url: '/api/v1/admin/komerce-pickups', method: 'POST', label: 'Jadwalkan pickup' }
  try {
    const pickup = await render('components/ConfirmAdminAction', [], {}, { action, successMessage: false })
    await pickup.state.submit()
    assert.deepEqual(pickup.toasts, [])
    const normal = await render('components/ConfirmAdminAction', [], {}, { action: { ...action, url: '/api/v1/admin/another-action' } })
    await normal.state.submit()
    assert.equal(normal.toasts[0].title, 'Perubahan tersimpan')
  } finally {
    if (originalFetch === undefined) delete globalThis.$fetch
    else globalThis.$fetch = originalFetch
  }
})

test('bulk pickup selects only ready packages from one warehouse and explains vehicle limits', async () => {
  const ready = { number: 'SHP-1', status: 'PENDING', packing_status: 'READY_FOR_DISPATCH', provider: 'KOMERCE',
    provider_order_state: 'CREATED', warehouse_id: 1, warehouse_name: 'Gudang utama', weight_g: 6000, items: [], tracking: [] }
  const rows = [ready, { ...ready, number: 'SHP-2', weight_g: 4000 },
    { ...ready, number: 'SHP-3', warehouse_id: 2 }, { ...ready, number: 'SHP-4', provider_order_state: 'AWB_ISSUED' },
    { ...ready, number: 'SHP-5', status: 'CANCELLED' }]
  const page = await render('components/ShippingPackageList', ['shipping.pickup.create'], { rows })
  page.state.choosePickup(ready, true)
  assert.match(page.state.vehicleProblem.value, /maksimal 5 kg/)
  page.buttons['Pilih paket siap pickup'].onClick()
  assert.deepEqual(page.state.pickupSelection.value, ['SHP-1', 'SHP-2'])
  assert.equal(page.state.pickupWeight.value, 10000)
  page.state.pickupVehicle.value = 'Mobil'
  assert.match(page.state.vehicleProblem.value, /memerlukan Truk/)
  page.state.pickupVehicle.value = 'Truk'
  assert.equal(page.state.vehicleProblem.value, '')
})

test('package planning totals SKU weights for selected quantities and sends only selected items', async () => {
  const previous = globalThis.$fetch
  const rate = { service_id: 1, service_code: 'REG', carrier_label: 'Kurir', rate_key: 'rate-1', amount: 10000 }
  const requestedWeights = []
  globalThis.$fetch = async (_url, options) => {
    requestedWeights.push(options.query.measured_weight_g)
    return { data: [rate] }
  }
  try {
    const page = await render('components/ShippingPackagePlanner', ['shipping.rate.view', 'shipping.quote.create'], { prepare(state) {
      state.order.value = { value: 'ORD-1', label: 'ORD-1' }
      state.orderRows.value = { status: 'CONFIRMED', method: 'PREORDER', items: [] }
      state.warehouse.value = { value: 1, label: 'Gudang' }
      state.lines.value = [
        { id: 'item-a', sku: 'SKU-A', name: 'Album', variant: 'Blue', qty: 2, max: 3, weight_g: 250 },
        { id: 'item-b', sku: 'SKU-B', name: 'Buku', variant: null, qty: 1, max: 1, weight_g: 500 }
      ]
    } })
    assert.equal(page.state.weight.value, 1000)
    assert.match(page.html, /SKU-A/)
    assert.match(page.html, /1\.000 g/)
    assert.equal(page.state.unitCount.value, 3)
    page.state.lines.value[1].qty = 0
    assert.equal(page.state.weight.value, 500)
    await page.state.lookupRates()
    page.state.chosenRate.value = rate
    assert.equal(page.state.planValid.value, true)
    page.state.plan()
    assert.equal(page.state.action.value.body.measured_weight_g, 500)
    assert.deepEqual(page.state.action.value.body.items, [{ order_item_id: 'item-a', qty: 2 }])
    page.state.lines.value[0].qty = 3
    assert.equal(page.state.weight.value, 750)
    assert.equal(page.state.planValid.value, false, 'quantity changes invalidate the previous quote')
    page.state.lines.value[0].qty = 4
    assert.equal(page.state.weight.value, undefined, 'cannot exceed remaining unallocated quantities')
    page.state.lines.value[0].qty = 1.5
    assert.equal(page.state.weight.value, undefined, 'fractional item quantities are invalid')
    page.state.lines.value[0].qty = 1
    page.state.lines.value[0].weight_g = null
    assert.equal(page.state.weight.value, undefined, 'missing SKU weight must not become zero freight')
    page.state.measured.value = true
    page.state.measuredWeight.value = 800
    assert.equal(page.state.weight.value, 800)
    await page.state.lookupRates()
    assert.deepEqual(requestedWeights, [500, 800])
    page.state.measuredWeight.value = 0
    assert.equal(page.state.weight.value, undefined)
  } finally {
    if (previous === undefined) delete globalThis.$fetch
    else globalThis.$fetch = previous
  }
})

test('package planning discards a tariff response when the selection changes during lookup', async () => {
  const previous = globalThis.$fetch
  let resolveRate
  globalThis.$fetch = () => new Promise((resolve) => {
    resolveRate = resolve
  })
  try {
    const page = await render('components/ShippingPackagePlanner', [], { prepare(state) {
      state.order.value = { value: 'ORD-1', label: 'ORD-1' }
      state.orderRows.value = { status: 'CONFIRMED', method: 'PREORDER' }
      state.warehouse.value = { value: 1, label: 'Gudang' }
      state.lines.value = [{ id: 'item-a', sku: 'SKU-A', name: 'Album', qty: 1, max: 2, weight_g: 250 }]
    } })
    const pending = page.state.lookupRates()
    page.state.lines.value[0].qty = 2
    resolveRate({ data: [{ rate_key: 'old-weight', amount: 10000 }] })
    await pending
    assert.deepEqual(page.state.rates.value, [])
    assert.equal(page.state.planValid.value, false)
  } finally {
    if (previous === undefined) delete globalThis.$fetch
    else globalThis.$fetch = previous
  }
})

test('a taxonomy reader fetches and renders brands without requesting categories', async () => {
  const fixture = { rows: [{ id: 1, name: 'Aurora Records', slug: 'aurora-records' }] }
  const { html, requests, meta, requestUrl } = await render('pages/catalog/taxonomy', ['catalog.brand.view'], fixture)
  assert.deepEqual(requests.map(requestUrl), ['/api/v1/admin/brands'])
  assert.match(html, /Aurora Records/)
  assert.deepEqual(meta.permission, ['catalog.category.view', 'catalog.brand.view'])
})

test('the variants index lists SKU across products and links into the product variant tab', async () => {
  const row = { id: 3, product_id: 7, sku: 'PIN-1', name: 'Pin merah', product_name: 'Kopi Pin', rts_enabled: true, rts_price_amount: 25000, active: true, thumbnail_url: null }
  const { html, requests, meta, buttons, requestUrl } = await render('pages/catalog/variants', ['catalog.variant.view', 'catalog.variant.update'], { rows: [row], total: 30 })
  assert.equal(meta.permission, 'catalog.variant.view')
  assert.deepEqual(requests.map(requestUrl), ['/api/v1/admin/variants'])
  assert.match(html, /Kopi Pin|PIN-1|25\.000/)
  assert.equal(buttons['Kelola varian Pin merah'].to, '/catalog/products/7?tab=variants')
})

test('coupon readers see quota counters without fetching promotion rules', async () => {
  const fixture = { params: { group: 'promotions' }, rows: [{ id: 1, code: 'HEMAT', quota: 8, held_qty: 2, used_qty: 1 }] }
  const { html, requests } = await render('pages/directory/[group]', ['promotions.coupon.view'], fixture)
  assert.deepEqual(requests.map(r => r.url()), ['/api/v1/admin/coupons'])
  assert.match(html, /HEMAT/)
  assert.doesNotMatch(html, />Promosi</)
})

test('promotion actions require manage plus the action grant and send only edited fields', async () => {
  const row = { id: 4, name: 'Hemat', kind: 'PERCENT', percent_bps: 300, starts_at: '2026-12-01T17:00:00.123456Z', ends_at: '2026-12-02T17:00:00Z', active: true }
  const show = (...actions) => render('components/PromotionManager', actions.map(a => `promotions.promotion.${a}`), { rows: [row] })
  assert.deepEqual((await show('view', 'update')).buttons, {})
  const editor = await show('view', 'manage', 'update')
  assert.deepEqual(Object.keys(editor.buttons), ['Edit promosi Hemat'])
  editor.buttons['Edit promosi Hemat'].onClick()
  assert.equal(editor.state.form.value.start, '2026-12-02T00:00:00')
  editor.state.form.value.name = 'Hemat Mingguan'
  editor.state.save()
  assert.deepEqual(editor.state.action.value.body, { name: 'Hemat Mingguan' })
  const admin = await show('view', 'manage', 'create', 'update', 'archive')
  admin.buttons['Arsipkan promosi Hemat'].onClick()
  assert.deepEqual(admin.state.action.value.body, { active: false })
  assert.ok(admin.buttons['Tambah promosi'])
})

test('preorder campaign transitions follow status and require manage plus the action grant', async () => {
  const variant = { sku: 'A', product: 'Album', variant: null, unit_amount: 100, deposit_unit_amount: null, quota: 10, available_qty: 10, min_qty: 1, max_qty: 5, reserved_qty: 0, confirmed_qty: 0 }
  const row = { number: 'PO-1', slug: 'po-1', name: 'Album', payment_scheme: 'FULL_ONLY', transport_mode: 'AIR', origin: 'KR', terms: 'T',
    starts_at: '2027-01-01T00:00:00Z', ends_at: '2027-01-08T00:00:00Z', ready_eta_from: '2027-02-01', ready_eta_to: '2027-02-05', ship_eta_from: '2027-02-10', ship_eta_to: '2027-02-15',
    status: 'OPEN', variants: [variant] }
  const show = (r = row, ...actions) => render('pages/preorders/[number]', actions.map(a => `preorders.campaign.${a}`), { rows: r, params: { number: r.number } })
  assert.equal((await show(row, 'view', 'close')).buttons['Tutup kampanye'], undefined)
  const staff = await show(row, 'view', 'manage', 'close', 'start_procurement', 'cancel')
  assert.deepEqual(Object.keys(staff.buttons).filter(b => b.endsWith('kampanye')), ['Tutup kampanye', 'Batalkan kampanye'])
  staff.buttons['Tutup kampanye'].onClick()
  staff.state.confirm()
  assert.equal(staff.state.action.value.url, '/api/v1/admin/preorder-campaigns/PO-1/actions/CLOSE')
  assert.equal(staff.state.action.value.method, 'POST')
  row.status = 'CLOSED'
  assert.equal((await show(row, 'view', 'manage', 'start_procurement')).buttons['Mulai pengadaan kampanye'], undefined)
  variant.confirmed_qty = 2
  assert.deepEqual(Object.keys((await show(row, 'view', 'manage', 'close', 'start_procurement', 'cancel')).buttons).filter(b => b.endsWith('kampanye')), ['Mulai pengadaan kampanye'])
  variant.reserved_qty = 1
  assert.equal((await show(row, 'view', 'manage', 'start_procurement')).buttons['Mulai pengadaan kampanye'], undefined)
  row.status = 'FULFILLING'
  row.has_open_allocations = true
  assert.equal((await show(row, 'view', 'manage', 'complete')).buttons['Selesaikan kampanye'], undefined)
  row.has_open_allocations = false
  variant.reserved_qty = 0
  assert.deepEqual(Object.keys((await show(row, 'view', 'manage', 'complete')).buttons).filter(b => b.endsWith('kampanye')), ['Selesaikan kampanye'])
})

test('scoped targeting is separate from rule editing, and an empty selection cannot become a global promotion', async () => {
  const grants = ['promotions.promotion.manage', 'promotions.promotion.view', 'promotions.promotion.update', 'promotions.promotion.target', 'catalog.product.view', 'catalog.category.view']
  const row = { id: 4, name: 'Promo', active: false }
  const manager = () => render('components/PromotionManager', grants, { rows: [row] })
  assert.equal((await manager()).buttons['Atur target promosi Promo'], undefined)
  grants.push('customers.customer.view')
  assert.ok((await manager()).buttons['Atur target promosi Promo'])
  const { state } = await render('components/PromotionTargets', grants, { rows: { revision: 'rv1', rule: { version: 1, customer_ids: [11] } } }, row)
  state.save()
  assert.deepEqual(state.action.value.body, { revision: 'rv1', audience: 'SELECTED', rule: { version: 1, customer_ids: [11] } })
  state.action.value = undefined
  state.draft.value.customer_ids = ''
  state.save()
  assert.equal(state.action.value, undefined)
  assert.match(state.problem.value, /Pilih sedikitnya satu target/)
  state.draft.value.product_ids = '3, 3'
  state.save()
  assert.equal(state.action.value, undefined)
  state.draft.value.all = true
  state.save()
  assert.deepEqual(state.action.value.body, { revision: 'rv1', audience: 'ALL', rule: null })
})

test('coupon editors create drafts and patch only changed limits; archival is separate', async () => {
  const row = { id: 4, code: 'HEMAT', promotion_id: 2, quota: 10, per_user_limit: 3, held_qty: 2, used_qty: 0, active: true }
  const show = (...actions) => render('components/CouponManager', actions.map(a => `promotions.coupon.${a}`), { rows: [row] })
  assert.deepEqual((await show('view', 'update')).buttons, {})
  const editor = await show('view', 'manage', 'update')
  assert.deepEqual(Object.keys(editor.buttons), ['Edit kupon HEMAT'])
  editor.buttons['Edit kupon HEMAT'].onClick()
  editor.state.form.value.quota = 5
  editor.state.save()
  assert.deepEqual(editor.state.action.value.body, { quota: 5 })
  const admin = await show('view', 'manage', 'update', 'create', 'archive')
  admin.buttons['Arsipkan kupon HEMAT'].onClick()
  assert.deepEqual(admin.state.action.value.body, { active: false })
  admin.buttons['Tambah kupon'].onClick()
  Object.assign(admin.state.form.value, { promotion_id: '2', code: 'BARU' })
  admin.state.save()
  assert.deepEqual(admin.state.action.value.body, { promotion_id: 2, code: 'BARU', quota: 1, per_user_limit: 1 })
})

test('shipping master actions have no visible text and keep tooltip, target, permissions and confirmation', async () => {
  const show = (active, ...actions) => render('components/ShippingMasterTable', actions.map(a => `shipping.courier.${a}`),
    { rows: [{ id: 9, name: 'JNE', active }] }, { title: 'Kurir', resource: 'couriers', grant: 'shipping.courier', fields: { name: 'Nama' } })
  const reader = await show(true, 'view')
  assert.deepEqual(reader.buttons, {})
  const editor = await show(true, 'manage', 'update')
  assert.deepEqual(Object.keys(editor.buttons), ['Edit Kurir JNE'])
  const archiver = await show(true, 'manage', 'update', 'archive')
  const label = 'Arsipkan Kurir JNE'
  const button = archiver.buttons[label]
  assert.match(archiver.html, /data-tooltip="Arsipkan Kurir JNE"><button aria-label="Arsipkan Kurir JNE"[^>]*><\/button>/)
  assert.equal(button.icon, 'i-lucide-archive')
  assert.equal(button.variant, 'outline')
  assert.ok(Object.hasOwn(button, 'square'))
  button.onClick({ detail: 0 })
  assert.deepEqual(archiver.state.action.value.body, { active: false })
  const restorer = await show(false, 'manage', 'update')
  restorer.buttons['Aktifkan Kurir JNE'].onClick({ detail: 0 })
  assert.deepEqual(restorer.state.action.value.body, { active: true })
})

test('a disabled row action keeps its accessible hint but cannot navigate or emit a click', async () => {
  let clicks = 0
  const { buttons } = await render('components/AdminRowAction', [], {}, {
    label: 'Dipilih', icon: 'i-lucide-check', disabled: true, to: '/example', onClick: () => clicks++
  })
  assert.equal(buttons.Dipilih['aria-disabled'], true)
  assert.equal(buttons.Dipilih.to, undefined)
  buttons.Dipilih.onClick()
  assert.equal(clicks, 0)
})

test('touch previews before activation, including links; keyboard and mouse activate immediately', async () => {
  let clicks = 0
  const { buttons, state } = await render('components/AdminRowAction', [], {}, {
    label: 'Lihat pesanan', icon: 'i-lucide-eye', to: '/orders/1', onClick: () => clicks++
  })
  const button = buttons['Lihat pesanan']
  const tap = () => {
    button.onPointerdown({ pointerType: 'touch' })
    const event = Object.assign(new Event('click', { cancelable: true }), { detail: 1 })
    button.onClick(event)
    return event.defaultPrevented
  }
  state.onTooltipChange(true) // Hovering with a trackpad is not a first tap.
  assert.equal(tap(), true)
  state.onTooltipChange(false) // Dismissing a touch preview disarms the action.
  assert.equal(tap(), true)
  assert.equal(clicks, 0)
  assert.equal(tap(), false)
  assert.equal(clicks, 1)
  button.onKeydown()
  button.onClick({ detail: 0 })
  button.onPointerdown({ pointerType: 'mouse' })
  button.onClick({ detail: 1 })
  assert.equal(clicks, 3)
})

test('couriers no longer offers a provider sync action', async () => {
  const page = await render('pages/shipping/couriers', ['shipping.courier.view', 'shipping.provider.sync', 'geography.region.import'])
  assert.doesNotMatch(page.html, /Sinkronkan master/)
})

test('quotation controls follow per-action grants and cannot edit a frozen version', async () => {
  const quote = { number: 'QUO-1', version: 1, revision: 3, term: 'FULL', total_amount: 100, valid_until: '2027-01-01T00:00:00Z', items: [], terms: 'Goods only' }
  const show = (status, ...actions) => render('components/RequestQuotations', actions.map(a => `request_orders.quotation.${a}`), {},
    { record: { number: 'REQ-1', status: 'QUOTED', items: [], quotations: [{ ...quote, status }] } })
  assert.doesNotMatch((await show('DRAFT', 'view')).html, /Edit draf|Tarik penawaran|Kirim penawaran/)
  assert.doesNotMatch((await show('DRAFT', 'dispatch')).html, /Kirim penawaran/)
  const dispatcher = await show('DRAFT', 'manage', 'dispatch')
  dispatcher.buttons['Kirim penawaran QUO-1'].onClick()
  assert.equal(dispatcher.state.action.value.url, '/api/v1/admin/request-orders/REQ-1/quotations/QUO-1/dispatches')
  assert.deepEqual(dispatcher.state.action.value.body, { revision: 3 })
  const sent = await show('SENT', 'manage', 'update', 'withdraw', 'create')
  assert.match(sent.html, /Tarik penawaran/)
  assert.match(sent.html, /Buat penawaran/)
  assert.doesNotMatch(sent.html, /Edit draf|Kirim penawaran/)
})

test('saving a reopened draft preserves cleared options instead of restoring the requested ones', async () => {
  const item = { id: 'item-1', name: 'Box', options: 'Green', qty: 1 }
  const draft = { number: 'QUO-1', version: 1, revision: 2, status: 'DRAFT', term: 'FULL', terms: 'Original', total_amount: 100, valid_until: '2027-01-01T00:00:00Z',
    items: [{ request_item_id: item.id, label: item.name, options: null, qty: 1, unit_amount: 100 }] }
  const editor = await render('components/RequestQuotations', ['request_orders.quotation.manage', 'request_orders.quotation.update'], {},
    { record: { number: 'REQ-1', status: 'UNDER_REVIEW', items: [item], quotations: [draft] } })
  editor.buttons['Edit draf QUO-1'].onClick()
  editor.state.terms.value = 'Changed'
  editor.state.save()
  const { body } = editor.state.action.value
  assert.equal(body.terms, 'Changed')
  assert.equal(body.revision, draft.revision)
  assert.equal(Object.hasOwn(body.items[0], 'options'), false)
})

async function render(path, grants, fixture = {}, props = {}) {
  const requests = []
  const buttons = {}
  const selectItems = []
  const confirmations = []
  const toasts = []
  let pager, retry, state, meta
  Object.assign(globalThis, inventory, procurement, requestOrders, caseActions, format, listFilters, routeTab, {
    computed, reactive, ref, watch, onMounted, onUnmounted, useTemplateRef, useHead() {}, definePageMeta(value) { meta = value },
    useRoute: () => ({ query: fixture.route ?? {}, params: fixture.params ?? {} }), useRouter: () => ({ replace() {} }),
    useToast: () => ({ add: toast => toasts.push(toast) }), useAdminAuth: () => ({ can: grant => grants.includes(grant), csrf: async () => 'test-csrf' }),
    useFetch(url, options) {
      if (options.immediate !== false) requests.push({ url, query: options.query })
      return {
        data: ref({ data: fixture.rows ?? [wh], meta: { page: 1, per_page: 20, total: fixture.total ?? 1, next_cursor: fixture.cursor } }),
        status: ref(fixture.status ?? 'success'), refresh: () => requests.push({ url })
      }
    }
  })
  const requestUrl = r => typeof r.url === 'function' ? r.url() : (r.url?.value ?? r.url)
  const component = await load(`${path}.vue`)
  const app = createSSRApp({
    ...component,
    setup: (p, ctx) => {
      state = component.setup(p, ctx)
      if (fixture.selected && state.selected) state.selected.value = fixture.selected
      if (fixture.prepare) fixture.prepare(state)

      return state
    }
  }, props)
  for (const [name, value] of Object.entries(components)) app.component(name, value)
  app.component('DashboardDateRangePicker', () => h('span'))
  app.component('DashboardFinanceTrend', () => h('svg'))
  app.component('UTooltip', (_, { attrs, slots }) => h('span', { 'data-tooltip': attrs.text }, slots.default()))
  app.component('ConfirmAdminAction', (_, { attrs }) => {
    confirmations.push(attrs)
    return h('div')
  })
  for (const name of ['UCard', 'UFormField', 'UBadge', 'UInput', 'USelectMenu', 'UCheckbox', 'UTextarea', 'ShippingMasterTable', 'ProcurementCreate', 'CaseEvidence', 'CaseCreate']) {
    app.component(name, (_, { attrs, slots }) => h('div', [attrs.label, slots.header?.(), slots.default?.()]))
  }
  for (const name of ['UModal', 'USlideover']) {
    app.component(name, (_, { attrs, slots }) => h('div', [attrs.title, attrs.description, slots.header?.(), slots.default?.(), slots.body?.(), slots.content?.(), slots.footer?.()]))
  }
  app.component('UTabs', (_, { slots }) => h('div', Object.values(slots).map(slot => slot())))
  app.component('UUser', (_, { attrs }) => h('div', [attrs.name, attrs.description]))
  app.component('UTimeline', (_, { attrs }) => h('ol', (attrs.items ?? []).map(item => h('li', [item.title, item.description, item.date]))))
  app.component('USkeleton', () => h('div'))
  app.component('UIcon', () => h('i'))
  app.component('USelect', (_, { attrs, slots }) => {
    const items = Array.isArray(attrs.items) ? attrs.items : []
    selectItems.push(items)
    const modelValue = attrs.modelValue ?? attrs['model-value']
    const item = items.find(option => option.value === modelValue)
    return h('div', [slots.default?.({ item }), ...(slots['item-label'] ? items.map(item => slots['item-label']({ item })) : [])])
  })
  app.component('UAlert', (_, { attrs }) => {
    retry = attrs.actions?.[0].onClick
    return h('aside', attrs.title)
  })
  app.component('UButton', (_, { attrs }) => {
    const label = attrs.label ?? attrs['aria-label']
    buttons[label] = attrs
    return h('button', { 'aria-label': attrs['aria-label'] }, attrs.label)
  })
  app.component('UPagination', (_, { attrs }) => {
    pager = attrs
    return h('nav')
  })
  app.component('UTable', (_, { attrs, slots }) => {
    if (attrs.loading) return h('div', slots.loading())
    if (!attrs.data.length) return h('div', attrs.empty)
    return h('table', attrs.data.map(original => h('tr', attrs.columns.map(({ accessorKey, id }) =>
      h('td', slots[`${id ?? accessorKey}-cell`]?.({ row: { original } }) ?? original[accessorKey])))))
  })
  const html = await renderToString(app)
  return { html, buttons, requests, state, pager, retry, meta, selectItems, requestUrl, confirmations, toasts }
}

test('report presets use the new WIB day at the UTC month boundary', async (t) => {
  const { defaultRange } = await server.ssrLoadModule('/app/composables/useDashboard.ts')
  t.mock.timers.enable({ apis: ['Date'], now: Date.parse('2026-11-30T17:00:00Z') })
  assert.deepEqual(defaultRange(7), { from: '2026-11-25', to: '2026-12-01' })
})

test('finance page and menu require the same dedicated grant; filters and cash/aging totals stay distinct', async () => {
  const url = '/finance/dashboard'
  const permission = 'reporting.finance.view'
  const link = adminNavigation.flatMap(e => e.children ?? []).find(e => e.to === url)
  assert.equal(link.permission, permission)
  assert.equal(hasPageAccess(link.permission, p => p === 'reporting.dashboard.view'), false)
  const row = { paid_amount: 15000, refund_amount: 5000, net_amount: 10000 }
  const { html, state, requests, meta } = await render(`pages${url}`, [permission], { rows: { ...row,
    trend: [{ period: '2026-11-01', ...row }], by_method: [{ method: 'preorder', ...row }],
    receivables: { as_of: '2026-11-30T01:00:00Z', upcoming_amount: 8000, overdue_amount: 6000 } } })
  assert.equal(meta.permission, permission)
  assert.equal(requests[0].url, '/api/v1/admin/finance-dashboard')
  assert.equal(requests[0].query.value.method, undefined)
  state.method.value = 'preorder'
  state.interval.value = 'month'
  assert.equal(requests[0].query.value.method, 'preorder')
  assert.equal(requests[0].query.value.interval, 'month')
  for (const expected of ['15.000', '5.000', '10.000', '8.000', '6.000', 'Preorder', '1 Nov 2026', 'bukan laba']) assert.ok(html.includes(expected))
})

test('inventory navigation matches page permissions and only offers implemented destinations', async () => {
  const entries = adminNavigation.find(entry => entry.label === 'Inventori').children
  for (const [grant, visible] of [
    ['inventory.warehouse.view', 'warehouses'], ['inventory.warehouse.create', 'warehouses'], ['inventory.stock.view', 'stock'],
    ['inventory.movement.view', 'movements'], ['inventory.receipt.create', 'operations'],
    ['inventory.adjustment.create', 'operations'], ['inventory.adjustment.view', 'operations'], ['inventory.reservation.view', 'reservations'], ['inventory.transfer.manage', null]
  ]) {
    const allowed = entries.filter(item => hasPageAccess(item.permission, p => p === grant))
    assert.deepEqual(allowed.map(item => item.to), visible ? [`/inventory/${visible}`] : [])
    if (visible) assert.deepEqual((await render(`pages/inventory/${visible}`, [grant])).meta.permission, allowed[0].permission)
  }
  assert.equal(entries.filter(entry => hasPageAccess(entry.permission, () => true)).length, 5)
})

test('invoice readers cannot void, retry or download with only generic file permissions', async () => {
  const number = 'INV-ABC'
  const record = { number, order_number: 'ORD-1', order_status: 'PENDING_PAYMENT', status: 'ISSUED', purpose: 'FULL_PAYMENT', pdf_ready: true, pdf_status: 'READY',
    items: [], issued_at: '2026-11-01T01:00:00Z', due_at: '2026-11-02T01:00:00Z', subtotal_amount: 90, discount_amount: 0, shipping_amount: 10, tax_amount: 0, total_amount: 100 }
  const grants = ['invoicing.invoice.view', 'foundation.file.view', 'foundation.file.download']
  const show = (permissions, row) => render('pages/invoices/[number]', permissions, { rows: row, params: { number } })
  const reader = await show(grants, record)
  assert.equal(reader.meta.permission, 'invoicing.invoice.view')
  assert.doesNotMatch(reader.html, /Batalkan invoice|Unduh PDF privat|Ulangi pembuatan PDF/)
  const finance = await show([...grants, 'invoicing.invoice.download', 'invoicing.invoice.manage', 'invoicing.invoice.void'], record)
  assert.match(finance.html, /Unduh PDF privat/)
  assert.match(finance.html, /Batalkan invoice/)
  assert.doesNotMatch(finance.html, /Revisi jatuh tempo/)
  const failed = await show([...grants, 'invoicing.invoice.manage', 'invoicing.invoice.retry_pdf'], { ...record, pdf_status: 'FAILED', pdf_ready: false })
  failed.buttons['Ulangi pembuatan PDF'].onClick()
  assert.equal(failed.state.action.value.url, `/api/v1/admin/invoices/${number}/pdf-requests`)
})

test('finance payment actions require their own grant and a claim belonging to the reviewer', async () => {
  const number = 'PAY-1'
  const rows = { number, amount: 10000, status: 'UNDER_REVIEW', invoice_numbers: ['INV-1'], proof_ids: ['file-1'], expires_at: '2027-01-01T00:00:00Z', claimed_by_me: true }
  const show = (row, ...grants) => render('pages/finance/payments/[number]', ['payments.payment.view', ...grants], { rows: row, params: { number } })
  assert.doesNotMatch((await show(rows)).html, /Unduh bukti|Lepas review|Tolak/)
  assert.doesNotMatch((await show({ ...rows, claimed_by_me: false }, 'payments.payment.verify')).html, /Tolak/)
  assert.match((await show(rows, 'payments.payment.verify')).html, /Tolak/)
})

test('Komerce reconciliation actions require an expired payment without a live case and recovery access', async () => {
  const number = 'PAY-KOMERCE'
  const base = { number, amount: 10000, status: 'EXPIRED', provider: 'KOMERCE', invoice_numbers: ['INV-1'], proof_ids: [], expires_at: '2027-01-01T00:00:00Z', latest_reconciliation_status: null }
  const show = (row, ...grants) => render('pages/finance/payments/[number]', ['payments.payment.view', ...grants], { rows: row, params: { number } })

  const first = await show(base, 'payments.payment.recover')
  assert.ok(first.buttons['Buka rekonsiliasi'])
  assert.match(first.html, /Kode alasan rekonsiliasi/)
  first.state.reason.value = 'AMOUNT_MISMATCH'
  first.buttons['Buka rekonsiliasi'].onClick()
  assert.equal(first.state.action.value.url, `/api/v1/admin/payments/${number}/reconciliations`)
  assert.deepEqual(first.state.action.value.body, { reason_code: 'AMOUNT_MISMATCH' })

  const rejected = await show({ ...base, status: 'CANCELLED', latest_reconciliation_status: 'REJECTED' }, 'payments.payment.recover')
  assert.ok(rejected.buttons['Buka ulang rekonsiliasi'])
  assert.match(rejected.html, /Kode alasan rekonsiliasi/)

  const open = await show({ ...base, latest_reconciliation_status: 'OPEN' }, 'payments.payment.recover')
  assert.equal(open.buttons['Buka rekonsiliasi'], undefined)
  assert.doesNotMatch(open.html, /Kode alasan rekonsiliasi/)

  const noPermission = await show(base)
  assert.equal(noPermission.buttons['Buka rekonsiliasi'], undefined)
  assert.doesNotMatch(noPermission.html, /Kode alasan rekonsiliasi/)
})

test('generic reconciliation offers a permitted Komerce gateway reopen action', async () => {
  const payment = 'PAY-KOMERCE/1'
  const text = 'Pembayaran gateway Komerce dibuka dari halaman detail pembayaran.'
  const show = (...grants) => render('pages/finance/reconciliations', grants, {
    rows: [],
    prepare: (state) => {
      state.payment.value = payment
      state.reason.value = 'AMOUNT_MISMATCH'
      state.action.value = { url: `/api/v1/admin/payments/${encodeURIComponent(payment)}/reconciliations`, method: 'POST', body: { bank_tx_ref: 'MANUAL-REFERENCE' }, label: 'Buka kasus' }
      state.actionFailed({ data: { errors: { bank_tx_ref: ['The bank tx ref field is prohibited.'] } } })
    }
  })
  const page = await show('payments.reconciliation.view', 'payments.payment.recover')
  assert.equal(page.buttons[text], undefined)
  assert.ok(page.buttons['Buka rekonsiliasi gateway'])
  page.buttons['Buka rekonsiliasi gateway'].onClick()
  assert.equal(page.state.action.value.url, `/api/v1/admin/payments/${encodeURIComponent(payment)}/reconciliations`)
  assert.deepEqual(page.state.action.value.body, { reason_code: 'AMOUNT_MISMATCH' })

  const detail = await show('payments.reconciliation.view', 'payments.payment.recover', 'payments.payment.view')
  assert.ok(detail.buttons[text])
  assert.equal(detail.buttons[text].to, `/finance/payments/${encodeURIComponent(payment)}`)
  assert.deepEqual(page.requests.map(request => request.url), ['/api/v1/admin/payment-reconciliations'])
})

test('warehouse screen separates create-only, view, update and archive', async () => {
  const show = (...permissions) => render('pages/inventory/warehouses', permissions.map(p => `inventory.warehouse.${p}`))
  const createOnly = await show('create')
  assert.match(createOnly.html, /Tambah Gudang/)
  assert.deepEqual(createOnly.requests, [])
  const reader = await show('view')
  assert.match(reader.html, /Bandung/)
  assert.doesNotMatch(reader.html, /Tambah Gudang|Edit gudang|Arsipkan gudang/)
  assert.doesNotMatch((await show('view', 'update')).html, /Arsipkan gudang/)
  const editor = await show('view', 'update', 'archive')
  assert.match(editor.html, /Edit gudang BDG/)
  assert.match(editor.html, /Arsipkan gudang BDG/)
  const list = await render('components/InventoryWarehouseList', ['inventory.warehouse.update', 'inventory.warehouse.archive'])
  list.buttons['Arsipkan gudang BDG'].onClick()
  assert.deepEqual(list.state.action.value.body, { active: false })
  assert.equal(list.state.action.value.url, '/api/v1/admin/warehouses/9')
})

test('Commerce exposes a usable procurement page only with read permission', async () => {
  const link = adminNavigation.find(e => e.label === 'Commerce').children.find(e => e.label === 'Batch Pengadaan')
  assert.equal(link.to, '/procurement')
  assert.equal(hasPageAccess(link.permission, p => p === 'procurement.batch.manage'), false)
  assert.equal(hasPageAccess(link.permission, p => p === 'procurement.batch.view'), true)
  const show = (...grants) => render('pages/procurement/index', grants.map(g => `procurement.batch.${g}`), { rows: [{ number: 'BAT-1', status: 'OPEN' }] })
  const read = await show('view')
  assert.equal(read.meta.permission, link.permission)
  assert.equal(read.buttons['Lihat batch BAT-1'].to, '/procurement/BAT-1')
  assert.doesNotMatch(read.html, /Tambah Batch/)
  assert.doesNotMatch((await show('view', 'manage')).html, /Tambah Batch/)
  assert.match((await show('view', 'manage', 'create')).html, /Tambah Batch/)
})

test('procurement actions require individual grants and a valid lifecycle state', async () => {
  const batch = { number: 'BAT-1', status: 'IN_PROGRESS', stage: 'PURCHASED', next_stages: ['SELLER_SHIPPED', 'FAILED'], closure_target: null,
    items: [{ order_item_id: 'I1', order_number: 'O1', sku: 'A', received_qty: 1, failed_qty: 0, qty: 3 }] }
  const show = (b, ...grants) => render('components/ProcurementActions', ['view', 'manage', ...grants].map(g => `procurement.batch.${g}`), {}, { batch: b })
  assert.deepEqual((await show(batch)).buttons, {})
  assert.deepEqual(Object.keys((await show(batch, 'stage')).buttons), ['Catat tahap'])
  assert.deepEqual(Object.keys((await show({ ...batch, stage: 'FAILED', next_stages: [], closure_target: 'CANCELLED' }, 'receipt', 'stage', 'close')).buttons), ['Batalkan batch'])
  for (const stage of ['PURCHASED', 'SELLER_SHIPPED', 'AT_ORIGIN_WAREHOUSE', 'INTERNATIONAL_TRANSIT']) {
    assert.deepEqual((await show({ ...batch, stage }, 'receipt')).buttons, {})
  }
  const receive = await show({ ...batch, stage: 'AT_DESTINATION_WAREHOUSE' }, 'receipt')
  receive.buttons['Catat penerimaan atau kekurangan'].onClick()
  receive.state.received.value = 1
  receive.state.failed.value = 1
  receive.state.submit()
  assert.equal(receive.state.action.value, undefined)
  receive.state.reason.value = 'SHORT'
  receive.state.submit()
  assert.deepEqual(receive.state.action.value.body, { reason_code: 'SHORT', items: [{ order_item_id: 'I1', received_qty: 1, failed_qty: 1 }] })
  assert.match(receive.state.action.value.url, /BAT-1\/receipts$/)
  const five = await show({ ...batch, stage: 'AT_DESTINATION_WAREHOUSE', items: [{ ...batch.items[0], qty: 6 }] }, 'receipt')
  five.buttons['Catat penerimaan atau kekurangan'].onClick()
  five.state.reason.value = 'SHORT'
  five.state.received.value = 5
  five.state.failed.value = 1
  five.state.submit()
  assert.match(five.state.receiptError.value, /Hanya 5 unit/)
  assert.equal(five.state.action.value, undefined)
  five.state.received.value = 4
  five.state.submit()
  assert.deepEqual(five.state.action.value.body.items, [{ order_item_id: 'I1', received_qty: 4, failed_qty: 1 }])
})

test('request queue menu and detail link require the case read permission', async () => {
  const link = adminNavigation.find(e => e.label === 'Commerce').children.find(e => e.label === 'Request Order')
  assert.equal(link.to, '/request-orders')
  assert.equal(hasPageAccess(link.permission, p => p === 'request_orders.request.review'), false)
  const list = await render('pages/request-orders/index', ['request_orders.request.view'], { rows: [{ number: 'REQ-1', status: 'SUBMITTED', title: 'Album' }] })
  assert.equal(list.meta.permission, link.permission)
  assert.equal(list.buttons['Lihat request REQ-1'].to, '/request-orders/REQ-1')
  assert.equal(list.requests[0].url, '/api/v1/admin/request-orders')
})

test('separates internal drafts, customer replies and state-dependent review actions', async () => {
  const record = { number: 'REQ-1', can_message: true, review_actions: ['START', 'REJECT'] }
  const show = (...grants) => render('components/RequestCaseActions', ['view', ...grants].map(g => `request_orders.request.${g}`), {}, { record })
  assert.deepEqual((await show()).buttons, {})
  assert.deepEqual((await show('review', 'note')).buttons['Balas pelanggan'], undefined)
  const edit = await show('review', 'reply', 'note', 'start')
  assert.deepEqual(Object.keys(edit.buttons), ['Mulai review', 'Balas pelanggan', 'Catatan internal'])
  edit.buttons['Catatan internal'].onClick()
  edit.state.text.value = 'Rahasia'
  edit.state.submit()
  assert.deepEqual(edit.state.action.value.body, { visibility: 'STAFF', body: 'Rahasia' })
  edit.buttons['Balas pelanggan'].onClick()
  assert.equal(edit.state.text.value, '')
  assert.equal(edit.state.action.value, undefined)
  edit.state.text.value = 'Bisa dipesan.'
  edit.state.submit()
  assert.deepEqual(edit.state.action.value.body, { visibility: 'CUSTOMER', body: 'Bisa dipesan.' })
  edit.buttons['Mulai review'].onClick()
  edit.state.submit()
  assert.deepEqual(edit.state.action.value.body, { decision: 'START' })
  assert.match(edit.state.action.value.url, /REQ-1\/reviews$/)
  Object.assign(record, { can_message: false, review_actions: [] })
  assert.deepEqual((await show('review', 'reply', 'note', 'start')).buttons, {})
})

test('reservation table shows partial dispatch without offering stock commands', async () => {
  const row = { id: 17, order_number: 'RTS-42', sku: 'ALB', status: 'COMMITTED', qty: 7, shipped_qty: 3, released_qty: 1,
    expires_at: '2026-11-24T12:00:00Z', product_name: 'Album', variant_name: 'Hitam', warehouse_name: 'Utama' }
  const list = await render('pages/inventory/reservations', ['inventory.reservation.view'], { rows: [row], total: 21 })
  assert.match(list.html, /RTS-42/)
  assert.match(list.html, /Album/)
  assert.match(list.html, /Dialokasikan/)
  assert.deepEqual(Object.keys(list.buttons), ['RTS-42', 'Lihat reservasi pesanan RTS-42'])
  assert.equal(list.requests[0].url, '/api/v1/admin/stock-reservations')
  list.buttons['Lihat reservasi pesanan RTS-42'].onClick({ detail: 0 })
  assert.deepEqual(list.requests.map(request => request.url.value ?? request.url), ['/api/v1/admin/stock-reservations', '/api/v1/admin/stock-reservations/17'])
  list.pager['onUpdate:page'](2)
  assert.equal(list.requests[0].query.value.page, 2)
})

test('warehouse forms send create payloads and only modified fields on edit', async () => {
  const fields = { code: wh.code, name: wh.name, address: wh.address, district_code: wh.district_code }
  const create = (await render('components/InventoryWarehouseForm', ['inventory.warehouse.create'])).state
  Object.assign(create.form, fields)
  create.submit()
  assert.deepEqual(create.action.value.body, { ...fields, sender_phone: null, sender_email: null, latitude: null, longitude: null, active: true, is_default: false })
  const edit = (await render('components/InventoryWarehouseForm', ['inventory.warehouse.update'], {}, { warehouse: wh })).state
  edit.form.name = 'Bandung Baru'
  edit.promote.value = true
  edit.submit()
  assert.deepEqual(edit.action.value.body, { name: 'Bandung Baru', is_default: true })
})

test('preorder campaign converts a DP percentage to rounded rupiah amounts per SKU', async () => {
  const { state } = await render('components/PreorderCampaignForm', [], {
    prepare(form) {
      Object.assign(form.form.value, {
        starts_at: '2026-12-08T10:00',
        ends_at: '2026-12-09T10:00',
        payment_scheme: 'DEPOSIT_ONLY'
      })
      form.lines.value = [
        { sku: 'A', unit_amount: 120000, deposit_unit_amount: 30000, quota: 10, min_qty: 1, max_qty: 2 },
        { sku: 'B', unit_amount: 90001, deposit_unit_amount: 20000, quota: 10, min_qty: 1, max_qty: 2 }
      ]
    }
  })
  state.depositPercent.value = 50
  state.submit()
  assert.deepEqual(state.action.value.body.variants.map(line => line.deposit_unit_amount), [60000, 45001])
  state.depositPercent.value = undefined
  state.submit()
  assert.deepEqual(state.action.value.body.variants.map(line => line.deposit_unit_amount), [30000, 20000])
  state.form.value.payment_scheme = 'FULL_ONLY'
  state.submit()
  assert.deepEqual(state.action.value.body.variants.map(line => line.deposit_unit_amount), [null, null])
})

test('stock pagination and list states stay distinct; retries reuse the endpoint', async () => {
  const show = fixture => render('pages/inventory/stock', ['inventory.stock.view'], fixture)
  for (const total of [1, 45]) {
    const list = await show({ total })
    assert.equal(list.pager.total, total)
    assert.ok(Object.hasOwn(list.pager, 'show-controls'))
    assert.doesNotMatch(list.html, /Koreksi stok|Lihat riwayat stok/)
    if (total > 20) {
      list.pager['onUpdate:page'](2)
      assert.equal(list.requests[0].query.value.page, 2)
    }
  }
  assert.match((await show({ rows: [], total: 0 })).html, /Tidak ada data/)
  assert.match((await show({ status: 'pending', rows: [] })).html, /Memuat data/)
  const failure = await show({ status: 'error' })
  assert.match(failure.html, /tidak dapat dimuat/)
  assert.equal(failure.pager, undefined)
  failure.retry()
  assert.deepEqual(failure.requests.map(request => request.url), Array(2).fill('/api/v1/admin/stock-levels'))
})

test('movement cursor round-trip and WIB date filters use server-side query values', async () => {
  const { requests, buttons, state } = await render('pages/inventory/movements', ['inventory.movement.view'], { route: { level: '9' }, cursor: 'MTA=' })
  const query = requests[0].query
  assert.equal(query.value.level_id, 9)
  buttons.Berikutnya.onClick()
  assert.equal(query.value.cursor, 'MTA=')
  buttons.Sebelumnya.onClick()
  assert.equal(query.value.cursor, undefined)
  buttons.Berikutnya.onClick()
  state.from.value = state.to.value = '2026-11-24'
  state.type.value = 'PURCHASE'
  state.search.value = 'ALB'
  state.apply()
  assert.deepEqual(query.value, { level_id: 9, q: 'ALB', type: 'PURCHASE', cursor: undefined, from: '2026-11-24T00:00:00+07:00', to: '2026-11-24T23:59:59.999999+07:00' })
  assert.match(inventory.inventoryTime('2026-11-23 17:15:00.123456+00'), /24 Nov 2026.*00.15 WIB/)
})

test('operations permission gates protect history requests and transaction buttons independently', async () => {
  const show = grant => render('pages/inventory/operations', [`inventory.${grant}`])
  const read = await show('adjustment.view')
  assert.match(read.html, /Riwayat koreksi/)
  assert.deepEqual(read.buttons, {})
  assert.equal(read.requests[0].url, '/api/v1/admin/stock-adjustments')
  for (const [grant, label] of [['receipt.create', 'Terima Stok'], ['adjustment.create', 'Koreksi Stok']]) {
    const write = await show(grant)
    assert.deepEqual(Object.keys(write.buttons), [label])
    assert.deepEqual(write.requests, [])
  }
})

test('unscoped sidebar navigation remounts the ledger and correction form without the previous level', async () => {
  for (const page of ['movements', 'operations']) {
    const path = `pages/inventory/${page}`
    const grants = ['inventory.movement.view', 'inventory.adjustment.create']
    const scoped = await render(path, grants, { route: { level: '9' } })
    const base = `/inventory/${page}`
    assert.notEqual(scoped.meta.key({ fullPath: `${base}?level=9` }), scoped.meta.key({ fullPath: base }))
    const unscoped = await render(path, grants)
    if (page === 'movements') {
      assert.equal(scoped.requests[0].query.value.level_id, 9)
      assert.equal(unscoped.requests[0].query.value.level_id, undefined)
    } else {
      assert.equal(scoped.state.mode.value, 'adjustment')
      assert.equal(unscoped.state.mode.value, undefined)
      assert.equal(unscoped.state.initialLevel, undefined)
    }
  }
})

test('receipt and correction pick records by name and confirm signed quantities against their own endpoints', async () => {
  const receipt = await render('components/InventoryStockForm', ['inventory.receipt.create', 'inventory.warehouse.view'], {}, { mode: 'receipt' })
  assert.deepEqual(receipt.requests.map(receipt.requestUrl), ['/api/v1/admin/warehouses', '/api/v1/admin/variants'])
  const form = receipt.state
  form.reason.value = ' COUNT '
  form.selectedWarehouse.value = { value: 9, label: 'JKT — Utama' }
  form.selectedSku.value = { value: 'SKU-1' }
  form.quantity.value = -2
  form.submit()
  assert.equal(form.action.value, undefined)
  form.quantity.value = 2
  form.submit()
  assert.equal(form.action.value.url, '/api/v1/admin/stock-receipts')
  assert.deepEqual(form.action.value.body, { reason_code: 'COUNT', note: null, sku: 'SKU-1', warehouse_id: 9, qty: 2, type: 'PURCHASE' })
  assert.match(form.action.value.label, /JKT — Utama/)
  const correction = (await render('components/InventoryStockForm', ['inventory.adjustment.create'], {
    rows: { id: 7, sku: 'SKU-1', warehouse_name: 'Utama', product_name: 'Album', variant_name: 'Hitam' }
  }, { mode: 'adjustment', initialLevel: 7 })).state
  correction.reason.value = 'COUNT'
  correction.quantity.value = 0
  correction.submit()
  assert.equal(correction.action.value, undefined)
  correction.quantity.value = -3
  correction.note.value = 'Selisih fisik'
  correction.submit()
  assert.equal(correction.action.value.url, '/api/v1/admin/stock-adjustments')
  assert.deepEqual(correction.action.value.body, { reason_code: 'COUNT', note: 'Selisih fisik', level_id: 7, delta: -3 })
})

test('shipping readers see packages but cannot plan without action grants', async () => {
  const show = grants => render('pages/shipping/packages', grants, { rows: [], total: 0 })
  const reader = await show(['shipping.shipment.view'])
  assert.equal(reader.meta.permission, 'shipping.shipment.view')
  assert.equal(reader.meta.alias, undefined)
  assert.equal(reader.requests.find(r => r.url.endsWith('/shipments')).query.value.status, undefined)
  const tracker = await render('pages/shipping/tracking', ['shipping.shipment.view'], { rows: [] })
  assert.equal(tracker.meta.permission, 'shipping.shipment.view')
  assert.equal(tracker.requests.find(r => r.url.endsWith('/shipments')).query.value.status, 'FAILED')
  assert.match(tracker.html, /Tracking pengiriman/)
  assert.equal(reader.buttons['Rencanakan paket'], undefined)
  const planner = await show(['shipping.shipment.view', 'shipping.shipment.manage', 'shipping.shipment.create'])
  assert.ok(planner.buttons['Rencanakan paket'])
  const links = adminNavigation.find(e => e.label === 'Pengiriman').children
  assert.deepEqual(links.filter(l => hasPageAccess(l.permission, p => p === 'shipping.rate.view')).map(l => l.to), [])
})

test('refund approvals and transfers respect both the action grant and the acting staff member', async () => {
  const show = (status, flags, ...grants) => render('pages/finance/refunds/[number]', grants.map(a => 'refunds.refund.' + a),
    { rows: { number: 'RFD-1', requested_amount: 100, items: [], evidence: [], status, ...flags }, params: { number: 'RFD-1' } })
  assert.doesNotMatch((await show('UNDER_REVIEW', {}, 'view')).html, /Setujui|Tolak refund|Batalkan refund/)
  assert.doesNotMatch((await show('UNDER_REVIEW', { requested_by_me: true }, 'review')).html, /Setujui|Tolak refund/)
  const reviewer = await show('UNDER_REVIEW', {}, 'review')
  reviewer.state.note.value = 'Approved'
  reviewer.buttons.Setujui.onClick()
  assert.equal(reviewer.state.action.value.url, '/api/v1/admin/refunds/RFD-1/reviews')
  assert.doesNotMatch((await show('APPROVED', { reviewed_by_me: true }, 'execute')).html, /Mulai proses transfer/)
  assert.match((await show('PROCESSING', { executor_is_me: true }, 'execute')).html, /Konfirmasi transfer/)
})

test('warehouse can inspect a received return and cannot authorize its resolution', async () => {
  const show = (status, ...grants) => render('pages/returns/[number]', grants.map(a => 'returns.return.' + a),
    { rows: { number: 'RTN-1', items: [], evidence: [], status }, params: { number: 'RTN-1' } })
  assert.doesNotMatch((await show('RECEIVED', 'view')).html, /Simpan inspeksi/)
  assert.match((await show('RECEIVED', 'inspect')).html, /Simpan inspeksi/)
  assert.doesNotMatch((await show('ACCEPTED', 'inspect')).html, /Catat hasil resolusi/)
  assert.match((await show('ACCEPTED', 'review', 'resolve')).html, /Catat hasil resolusi/)
})

test('status metadata uses Indonesian labels, semantic colors and readable fallbacks', () => {
  assert.deepEqual(statusMeta('UNDER_REVIEW'), { label: 'Sedang ditinjau', color: 'warning' })
  assert.deepEqual(statusMeta('CONVERTED_TO_ORDER'), { label: 'Menjadi pesanan', color: 'success' })
  assert.deepEqual(statusMeta('PAID'), { label: 'Lunas', color: 'success' })
  assert.notEqual(statusMeta('RECEIVED').label, statusMeta('ACCEPTED').label)
  assert.deepEqual(statusMeta('SOME_NEW_VALUE'), { label: 'Some new value', color: 'neutral' })
  assert.deepEqual(statusMeta(true), { label: 'Aktif', color: 'success' })
  assert.deepEqual(statusMeta(false), { label: 'Tidak aktif', color: 'neutral' })
  assert.deepEqual(statusMeta('true'), statusMeta(true))
  assert.deepEqual(statusMeta('false'), statusMeta(false))
  assert.deepEqual(statusMeta(null), { label: '—', color: 'neutral' })
  assert.deepEqual(statusMeta(''), { label: '—', color: 'neutral' })
})

test('InventoryListTable renders a localized status capsule instead of the enum text', async () => {
  const { html } = await render('components/InventoryListTable', [], {}, {
    title: 'Retur', status: 'success', rows: [{ id: 1, status: 'UNDER_REVIEW' }],
    columns: [{ accessorKey: 'status', header: 'Status' }]
  })
  assert.match(html, /Sedang ditinjau/)
  assert.doesNotMatch(html, />UNDER_REVIEW</)
})

test('returns status filter items use localized labels rather than raw enums', async () => {
  const { html, selectItems } = await render('pages/returns/index', ['returns.return.view'], { rows: [] })
  const statuses = selectItems.find(items => items.some(item => item.value === 'UNDER_REVIEW'))
  assert.ok(statuses)
  assert.equal(statuses.find(item => item.value === 'UNDER_REVIEW').label, 'Sedang ditinjau')
  assert.equal(statuses.find(item => item.value === 'CONVERTED_TO_ORDER'), undefined)
  assert.ok(statuses.every(item => item.label === 'Semua status' || item.label !== item.value))
  assert.match(html, /Sedang ditinjau/)
  assert.doesNotMatch(html, />UNDER_REVIEW</)
})
