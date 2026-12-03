import assert from 'node:assert/strict'
import { after, test } from 'node:test'
import vue from '@vitejs/plugin-vue'
import { createServer } from 'vite'
import { computed, createSSRApp, h, onBeforeUnmount, onMounted, ref, useId, watch } from 'vue'
import { renderToString } from 'vue/server-renderer'

const server = await createServer({
  configFile: false, plugins: [vue()], server: { middlewareMode: true, hmr: false, ws: false }, appType: 'custom'
})
after(() => server.close())

async function render(name, props, content, globals = {}) {
  const { default: component } = await server.ssrLoadModule('/app/components/' + name + '.vue')
  const app = createSSRApp({ render: () => h(component, props, () => content) })
  Object.assign(app.config.globalProperties, globals)
  for (const name of ['StoreProductCard', 'BaseButton', 'BaseSkeleton', 'BaseAlert', 'BaseQuantityStepper']) {
    app.component(name, (await server.ssrLoadModule(`/app/components/${name}.vue`)).default)
  }
  app.component('FavoriteButton', () => null)
  app.component('NuxtLink', { props: ['to'], setup: (props, { slots }) => () => h('a', { href: props.to }, slots.default()) })
  app.component('SnowIcon', () => null)
  return renderToString(app)
}

test('an empty catalog keeps the reference copy and package icon, filtered results offer a way back', async () => {
  const catalog = await render('StoreEmpty', {})
  assert.match(catalog, /Produk belum tersedia/)
  assert.match(catalog, /Produk aktif akan muncul di halaman ini\./)
  assert.match(catalog, /class="empty-icon"/)
  assert.doesNotMatch(catalog, /href="\/shop"/)
  const filtered = await render('StoreEmpty', { filtered: true })
  assert.match(filtered, /Produk tidak ditemukan/)
  assert.match(filtered, /href="\/shop"/)
})

test('a published catalog card renders its cover, product link and available offer', async () => {
  const html = await render('ProductGrid', { products: [{
    name: 'Tote Bag Snowgo', slug: 'tote-bag-snowgo', cover_url: '/catalog/trial.png', category_slugs: ['merchandise'],
    offers: [{ method: 'RTS', from_amount: 95000, available: true }]
  }] }, undefined, { rupiah: amount => `Rp ${amount}` })
  for (const text of ['Tote Bag Snowgo', 'href="/produk/tote-bag-snowgo"', 'src="/catalog/trial.png"', 'Siap kirim', 'Rp 95000']) assert.ok(html.includes(text), text)
})

test('a slow or failed read cannot render the successful empty state', async () => {
  const props = { empty: true, emptyLabel: 'Belum ada pesanan.' }
  assert.match(await render('StoreResult', { ...props, status: 'pending' }), /Memuat/)
  const failed = await render('StoreResult', { ...props, status: 'error' })
  assert.match(failed, /Coba lagi/)
  assert.doesNotMatch(failed, /Belum ada pesanan/)
  assert.match(await render('StoreResult', { ...props, status: 'success' }), /Belum ada pesanan/)
  assert.match(await render('StoreResult', { empty: false, status: 'success' }, 'Pesanan siap'), /Pesanan siap/)
})

test('one product with RTS and PO keeps one detail link and displays the PO deadline', async () => {
  const html = await render('ProductGrid', { products: [{ slug: 'album', name: 'Album', category_slugs: [], offers: [
    { method: 'RTS', available: true, from_amount: 100 }, { method: 'PO', available: true, from_amount: 90, ends_at: '2026-12-03T11:24:00Z', origin: 'Tiongkok' }
  ] }] }, undefined, { rupiah: String, preorderDeadline: () => '3 Des 2026, 18.24 WIB' })
  assert.equal(html.split('href="/produk/album"').length - 1, 1)
  assert.match(html, /PO tutup 3 Des 2026, 18.24 WIB/)
  assert.ok(!html.includes('href="/drops'))
})

test('order and invoice breakdowns show stored amounts, not a recalculated order balance', async () => {
  const globals = { rupiah: n => `Rp ${n}` }
  const display = (totalLabel, amounts) => render('PriceBreakdown', { totalLabel, amounts }, undefined, globals)
  const order = await display('Total pesanan', { subtotal_amount: 100000, discount_amount: 20000, tax_amount: 8000, shipping_amount: 0, total_amount: 88000 })
  for (const row of ['Subtotal</dt><dd>Rp 100000', 'Diskon</dt><dd>Rp -20000', 'Pajak</dt><dd>Rp 8000', 'Ongkir</dt><dd>Rp 0', 'Total pesanan', 'Rp 88000'])
    assert.ok(order.replaceAll(/ data-v-[a-f0-9]+/g, '').includes(row), row)
  const deposit = await display('Total tagihan', { subtotal_amount: 30000, discount_amount: 0, tax_amount: 3000, shipping_amount: 0, total_amount: 33000 })
  assert.match(deposit, /Total tagihan/)
  assert.match(deposit, /Rp 33000/)
  assert.doesNotMatch(deposit, /Rp -0/)
  const summary = await display('Total pesanan', { total_amount: 40000 })
  assert.doesNotMatch(summary, /Diskon|Pajak|Ongkir|Subtotal/)
  assert.match(summary, /Rp 40000/)
})

test('checkout address selection explains an empty result and associates field errors', async (t) => {
  const { default: AddressSelect } = await server.ssrLoadModule('/app/components/AddressSelect.vue')
  const { default: StoreResult } = await server.ssrLoadModule('/app/components/StoreResult.vue')
  const data = ref({ data: [], meta: { last_page: 1 } })
  const globals = { ref, useId, watch, useFetch: () => ({ data, status: ref('success'), refresh: () => {} }) }
  Object.assign(globalThis, globals)
  t.after(() => {
    for (const key of Object.keys(globals)) delete globalThis[key]
  })
  async function renderAddress(error) {
    const app = createSSRApp({ render: () => h(AddressSelect, { modelValue: 'address', error }) })
    app.component('StoreResult', StoreResult)
    for (const name of ['BaseSkeleton', 'BaseAlert', 'BaseButton']) {
      app.component(name, (await server.ssrLoadModule(`/app/components/${name}.vue`)).default)
    }
    app.component('NuxtLink', { props: ['to'], setup: (props, { slots }) => () => h('a', { href: props.to }, slots.default()) })
    return renderToString(app)
  }
  const empty = await renderAddress()
  assert.match(empty, /Tambahkan alamat pengiriman untuk melanjutkan/)
  assert.match(empty, /href="\/akun\/alamat"/)
  assert.doesNotMatch(empty, /<select/)

  data.value.data = [{ id: 'address', recipient: 'Penerima', line1: 'Alamat', postal_code: '12345' }]
  const invalid = await renderAddress('Periksa alamat pengiriman.')
  const errorId = invalid.match(/aria-describedby="([^"]+)"/)?.[1]
  assert.ok(errorId)
  assert.match(invalid, /<select[^>]*aria-invalid="true"/)
  assert.match(invalid, new RegExp(`id="${errorId}"[^>]*>Periksa alamat pengiriman\\.`))
})

test('customer actions keep validation messages by field and clear them on retry', async (t) => {
  const { useCustomerAction } = await server.ssrLoadModule('/app/composables/useCustomerAction.ts')
  globalThis.ref = ref
  t.after(() => {
    delete globalThis.ref
  })
  const action = useCustomerAction()
  await action.run(() => Promise.reject({ data: { errors: { notes: ['Periksa catatan.'] } } }))
  assert.equal(action.problem.value, 'Periksa catatan.')
  assert.deepEqual(action.fieldErrors.value, { notes: ['Periksa catatan.'] })
  await action.run(() => Promise.resolve())
  assert.equal(action.problem.value, '')
  assert.deepEqual(action.fieldErrors.value, {})
})

test('checkout validation focuses the first invalid control or summary without stealing focus', async (t) => {
  const { focusCheckoutError } = await server.ssrLoadModule('/app/composables/useCustomerAction.ts')
  const origin = { isConnected: true }
  const body = {}
  const activeLink = {}
  const document = { activeElement: origin, body }
  globalThis.document = document
  t.after(() => {
    delete globalThis.document
  })
  const field = { focus: () => (document.activeElement = field) }
  const summary = { focus: () => (document.activeElement = summary) }
  const panel = { querySelector: selector => selector === '[aria-invalid="true"]' ? field : null }
  focusCheckoutError(origin, panel, summary)
  assert.equal(document.activeElement, field)
  document.activeElement = activeLink
  focusCheckoutError(origin, panel, summary)
  assert.equal(document.activeElement, activeLink)
  origin.isConnected = false
  document.activeElement = body
  focusCheckoutError(origin, null, summary)
  assert.equal(document.activeElement, summary)
})

test('the account inbox shows the notification link and only offers a receipt for unread entries', async (t) => {
  const { default: Inbox } = await server.ssrLoadModule('/app/pages/akun/notifikasi.vue')
  const { default: CustomerLinks } = await server.ssrLoadModule('/app/components/CustomerLinks.vue')
  const sample = { body: 'Lihat detail di Snowego.', created_at: '2026-11-27T00:00:00Z' }
  const data = ref({ data: [
    { ...sample, id: '1', title: 'Pesanan dibuat', link: '/pesanan/ORD-1', read_at: null },
    { ...sample, id: '2', title: 'Pembayaran disetujui', link: '/pembayaran/PAY-1', read_at: sample.created_at }
  ], meta: { next_cursor: null } })
  const globals = {
    computed,
    definePageMeta: () => {},
    ref,
    useTemplateRef: () => ref(null),
    useFetch: () => ({ data, status: ref('success'), error: ref(null), refresh: () => {} }),
    useCustomerAction: () => ({ busy: ref(false), problem: ref(''), notice: ref('') })
  }
  Object.assign(globalThis, globals)
  t.after(() => {
    for (const key of Object.keys(globals)) delete globalThis[key]
  })
  const app = createSSRApp(Inbox)
  app.component('StoreHeading', (await server.ssrLoadModule('/app/components/StoreHeading.vue')).default)
  app.component('CustomerLinks', CustomerLinks)
  app.component('NuxtLink', { props: ['to'], setup: (props, { slots }) => () => h('a', { href: props.to }, slots.default()) })
  const html = await renderToString(app)
  assert.match(html, /href="\/akun\/notifikasi"/)
  assert.match(html, /href="\/pesanan\/ORD-1"/)
  assert.match(html, /Sudah dibaca/)
  assert.match(html, /aria-label="Buka detail: Pesanan dibuat"/)
  assert.match(html, /aria-label="Tandai sudah dibaca: Pesanan dibuat"/)
  assert.doesNotMatch(html, /aria-label="Tandai sudah dibaca: Pembayaran disetujui"/)
})

test('variant summary shows the range before selection and never treats a sold-out SKU as purchasable', async (t) => {
  const { default: Picker } = await server.ssrLoadModule('/app/components/VariantPicker.vue')
  const { default: Cart } = await server.ssrLoadModule('/app/components/AddToCart.vue')
  const globals = { computed, ref, watch, rupiah: n => `Rp ${n}`, useCustomerAction: () => ({}), useRoute: () => ({}) }
  Object.assign(globalThis, globals)
  t.after(() => {
    for (const k of Object.keys(globals)) delete globalThis[k]
  })
  const variants = [100, 160].map((unit_amount, i) => ({
    name: `Size ${i}`, sku: `SKU${i}`, offers: [{ method: 'RTS', unit_amount, available_qty: i ? 0 : 3, available: !i }]
  }))
  async function picker(modelValue) {
    const app = createSSRApp(Picker, { modelValue, product: { variants, media: [], offers: [{ method: 'RTS' }] } })
    app.component('AddToCart', Cart)
    app.component('BaseQuantityStepper', (await server.ssrLoadModule('/app/components/BaseQuantityStepper.vue')).default)
    app.component('PreOrderPeriodCard', () => null)
    app.component('NuxtLink', () => null)
    app.component('SnowIcon', () => null)
    return renderToString(app)
  }
  assert.match(await picker(''), /Rp 100 – Rp 160/)
  const available = await picker('SKU0')
  assert.match(available, /3 tersedia/)
  assert.doesNotMatch(available, /class="basket-button" disabled/)
  const sold = await picker('SKU1')
  assert.match(sold, /0 tersedia/)
  assert.match(sold, /class="basket-button" disabled/)
})

test('add to cart defaults to full payment and respects deposit-only preorder terms', async (t) => {
  Object.assign(globalThis, { ref, useCustomerAction: () => ({}), useRoute: () => ({}) })
  t.after(() => {
    delete globalThis.ref
    delete globalThis.useCustomerAction
    delete globalThis.useRoute
  })

  const offer = { sku: 'A1', campaign: 'spring' }
  assert.match(await render('AddToCart', offer), /value="FULL" selected/)
  assert.match(await render('AddToCart', { ...offer, deposit: true }), /value="FULL" selected/)

  const depositOnly = await render('AddToCart', { ...offer, full: false, deposit: true })
  assert.match(depositOnly, /value="DEPOSIT" selected/)
  assert.doesNotMatch(depositOnly, /value="FULL"/)
})

test('retrying an ambiguous checkout reuses its key and forwards the same CSRF-protected body', async () => {
  const { useRetryableCustomerWrite } = await server.ssrLoadModule('/app/composables/useCustomerAction.ts')
  const calls = []
  const write = useRetryableCustomerWrite()
  globalThis.document = { cookie: 'XSRF-TOKEN=test%2Ftoken' }
  globalThis.$fetch = async (path, options) => {
    if (path === '/sanctum/csrf-cookie') return
    calls.push({ path, ...options })
    if (calls.length === 1) throw new Error('Response lost')
    return { data: { order_numbers: ['test-order'] } }
  }
  try {
    const body = { cart_version: 4, address_id: 'address', quote_hash: 'confirmed-preview' }
    await assert.rejects(write('/checkout', body))
    assert.deepEqual(await write('/checkout', body), { data: { order_numbers: ['test-order'] } })
    await write('/checkout', { ...body, cart_version: 5 })
    assert.equal(calls[0].path, '/api/v1/checkout')
    assert.equal(calls[0].headers['X-XSRF-TOKEN'], 'test/token')
    assert.equal(calls[1].credentials, 'same-origin')
    assert.equal(calls[0].headers['Idempotency-Key'], calls[1].headers['Idempotency-Key'])
    assert.notEqual(calls[1].headers['Idempotency-Key'], calls[2].headers['Idempotency-Key'])
  } finally {
    delete globalThis.document
    delete globalThis.$fetch
  }
})

test('retrying after a Komerce provider failure starts a fresh payment attempt', async () => {
  const { useRetryableCustomerWrite } = await server.ssrLoadModule('/app/composables/useCustomerAction.ts')
  const calls = []
  const write = useRetryableCustomerWrite()
  globalThis.document = { cookie: 'XSRF-TOKEN=test%2Ftoken' }
  globalThis.$fetch = async (path, options) => {
    if (path === '/sanctum/csrf-cookie') return
    calls.push(options)
    let failure = null
    if (calls.length === 1) failure = 'PAYMENT_PROVIDER_UNAVAILABLE'
    else if (calls.length === 3) failure = 'PAYMENT_PROVIDER_FAILED'
    if (failure) throw { status: 502, data: { code: failure } }
    return { data: { number: 'PAY-TEST' } }
  }
  try {
    const body = { invoice_numbers: ['INV-TEST'], payment_type: 'va', channel_code: 'BCA' }
    await assert.rejects(write('/payments', body))
    await write('/payments', body)
    const nextBody = { ...body, invoice_numbers: ['INV-SECOND'] }
    await assert.rejects(write('/payments', nextBody))
    await write('/payments', nextBody)
    assert.notEqual(calls[0].headers['Idempotency-Key'], calls[1].headers['Idempotency-Key'])
    assert.notEqual(calls[2].headers['Idempotency-Key'], calls[3].headers['Idempotency-Key'])
  } finally {
    delete globalThis.document
    delete globalThis.$fetch
  }
})

test('payment instructions and proof UI follow the saved payment provider', async (t) => {
  const { default: PaymentPage } = await server.ssrLoadModule('/app/pages/pembayaran/[number].vue')
  const show = async (payment, mode) => {
    const globals = {
      computed,
      definePageMeta: () => {},
      onBeforeUnmount,
      onMounted,
      ref,
      rupiah: amount => `Rp ${amount}`,
      useCustomerAction: () => ({ busy: ref(false), notice: ref(''), problem: ref(''), run: async action => action() }),
      useFetch: async url => url.endsWith('/provider-modes')
        ? { data: ref({ data: { payment: mode, shipping: 'manual' } }) }
        : { data: ref({ data: payment }), status: ref('success'), refresh: () => {} },
      useRoute: () => ({ params: { number: payment.number } }),
      watch
    }
    Object.assign(globalThis, globals)
    const app = createSSRApp(PaymentPage)
    app.component('StoreHeading', (await server.ssrLoadModule('/app/components/StoreHeading.vue')).default)
    app.config.globalProperties.rupiah = globals.rupiah
    app.component('StoreResult', { setup: (_, { slots }) => () => h('div', slots.default?.()) })
    app.component('PrivateEvidence', { setup: () => () => h('div', 'Unggah bukti transfer') })
    app.component('BaseAlert', (await server.ssrLoadModule('/app/components/BaseAlert.vue')).default)
    app.component('OrderStatusBadge', (await server.ssrLoadModule('/app/components/OrderStatusBadge.vue')).default)
    app.component('NuxtLink', { props: ['to'], setup: (props, { slots }) => () => h('a', { href: props.to }, slots.default?.()) })

    return renderToString(app)
  }
  t.after(() => {
    for (const key of ['computed', 'definePageMeta', 'onBeforeUnmount', 'onMounted', 'ref', 'rupiah', 'useCustomerAction', 'useFetch', 'useRoute', 'watch'])
      delete globalThis[key]
  })

  const manual = await show({
    number: 'PAY-MANUAL', provider: 'MANUAL', status: 'UNPAID', amount: 15000, expires_at: null,
    invoice_numbers: [], account_number: '123456789', bank_code: 'BANK', holder_name: 'Shop'
  }, 'rajaongkir')
  assert.match(manual, /Rekening tujuan/)
  assert.match(manual, /Unggah bukti transfer/)
  assert.doesNotMatch(manual, /sedang disiapkan/)

  const gateway = await show({
    number: 'PAY-GATEWAY', provider: 'KOMERCE', status: 'UNPAID', amount: 15000, expires_at: null,
    invoice_numbers: [], account_number: '987654321'
  }, 'rajaongkir')
  assert.match(gateway, /Nomor Virtual Account/)
  assert.doesNotMatch(gateway, /sedang disiapkan/)

  const unavailable = await show({
    number: 'PAY-PENDING', provider: 'KOMERCE', status: 'CANCELLED', amount: 15000, expires_at: null,
    invoice_numbers: []
  }, 'rajaongkir')
  assert.match(unavailable, /Pembayaran online \(VA\/QRIS\) sedang disiapkan/)
})
