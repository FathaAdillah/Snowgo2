import assert from 'node:assert/strict'
import { after, test } from 'node:test'
import vue from '@vitejs/plugin-vue'
import { createServer } from 'vite'
import { computed, createSSRApp, h, ref } from 'vue'
import { renderToString } from 'vue/server-renderer'

const server = await createServer({
  configFile: false, plugins: [vue()], server: { middlewareMode: true, hmr: false, ws: false }, appType: 'custom'
})
after(() => server.close())

async function render(name, props, content) {
  const { default: component } = await server.ssrLoadModule('/app/components/' + name + '.vue')
  const app = createSSRApp({ render: () => h(component, props, () => content) })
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

test('a slow or failed read cannot render the successful empty state', async () => {
  const props = { empty: true, emptyLabel: 'Belum ada pesanan.' }
  assert.match(await render('StoreResult', { ...props, status: 'pending' }), /Memuat/)
  const failed = await render('StoreResult', { ...props, status: 'error' })
  assert.match(failed, /Coba lagi/)
  assert.doesNotMatch(failed, /Belum ada pesanan/)
  assert.match(await render('StoreResult', { ...props, status: 'success' }), /Belum ada pesanan/)
  assert.match(await render('StoreResult', { empty: false, status: 'success' }, 'Pesanan siap'), /Pesanan siap/)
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

test('Drops shows the illustrated panel only after a successful empty read', async (t) => {
  const { default: Drops } = await server.ssrLoadModule('/app/pages/drops/index.vue')
  const { default: StoreResult } = await server.ssrLoadModule('/app/components/StoreResult.vue')
  const status = ref('success')
  const data = ref({ data: [], meta: { last_page: 1 } })
  t.after(() => {
    delete globalThis.ref
    delete globalThis.useFetch
    delete globalThis.useStoreSeo
  })
  Object.assign(globalThis, { ref, useStoreSeo: () => {}, useFetch: () => ({ data, status, refresh: () => {} }) })
  function renderDrops() {
    const app = createSSRApp(Drops)
    app.component('StoreResult', StoreResult)
    app.component('NuxtLink', { props: ['to'], setup: (props, { slots }) => () => h('a', { href: props.to }, slots.default()) })
    return renderToString(app)
  }

  const empty = await renderDrops()
  assert.match(empty, /Belum ada drop/)
  assert.match(empty, /Drop aktif akan muncul di halaman ini\./)
  assert.match(empty, /src="\/brand\/drop-cat\.webp"/)
  for (const [state, message] of [['pending', /Memuat/], ['error', /Coba lagi/]]) {
    status.value = state
    const result = await renderDrops()
    assert.match(result, message)
    assert.doesNotMatch(result, /drop-cat|Belum ada drop/)
  }
  status.value = 'success'
  data.value.data = [{ slug: 'spring', name: 'Spring', starts_at: '2026-03-01', ends_at: '2026-03-31', status: 'OPEN' }]
  const populated = await renderDrops()
  assert.match(populated, /href="\/drops\/spring"/)
  assert.doesNotMatch(populated, /drop-cat|Belum ada drop/)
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
