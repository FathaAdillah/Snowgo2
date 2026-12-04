<script setup lang="ts">
import type { paths } from '@snowego/api-types'

definePageMeta({ middleware: 'customer' })
type Preview = paths['/checkout/previews']['post']['responses'][200]['content']['application/json']['data']
const { data, status, refresh } = await useFetch<StoreRead<'/cart'>>('/api/v1/cart', { server: false })
const { problem, fieldErrors, notice, busy, run } = useCustomerAction()
const write = useRetryableCustomerWrite()
const quantities = reactive<Record<string, number>>({})
const address = ref('')
const shipping = ref('')
const shippingOptions = ref<Preview['shipping_quotes']>([])
const preview = ref<Preview>()
const quotedShipping = ref<string>()
const activeQuote = computed(() => quotedShipping.value === shipping.value ? preview.value : undefined)
const result = ref<string[]>([])
const notes = ref('')
const confirmation = useTemplateRef<HTMLHeadingElement>('confirmation')
const checkoutPanel = useTemplateRef<HTMLDivElement>('checkoutPanel')
const errorSummary = useTemplateRef<HTMLParagraphElement>('errorSummary')
const initialQuoteButton = useTemplateRef<HTMLButtonElement>('initialQuoteButton')
const shippingSelect = useTemplateRef<HTMLSelectElement>('shippingSelect')
const version = computed(() => data.value?.data.version ?? 0)
watch([address, version], () => {
  shipping.value = ''
  shippingOptions.value = []
  preview.value = undefined
}, { flush: 'sync' })
watch(data, (v) => {
  for (const item of v?.data.items ?? []) quantities[item.id] = item.qty
}, { immediate: true })
async function change(id: string, remove: boolean) {
  await run(async () => {
    const path = '/cart/items/' + id
    try {
      if (remove) await customerWrite(path + '?cart_version=' + version.value, 'DELETE')
      else await customerWrite(path, 'PATCH', { qty: quantities[id], cart_version: version.value })
    } finally {
      await refresh()
    }
  })
}
function input() {
  return { cart_version: version.value, address_id: address.value, ...(shipping.value ? { shipping_quote_id: shipping.value } : {}) }
}
async function runCheckout(action: () => Promise<void>, message = '') {
  if (busy.value) return
  const origin = document.activeElement
  await run(action, message)
  if (!problem.value) return
  await nextTick()
  focusCheckoutError(origin, checkoutPanel.value, errorSummary.value)
}
async function quote() {
  if (!address.value) return
  const fromInitialButton = document.activeElement === initialQuoteButton.value
  await runCheckout(async () => {
    quotedShipping.value = undefined
    const requested = input()
    try {
      const response = await customerWrite<{ data: Preview }>('/checkout/previews', 'POST', requested)
      if (requested.address_id === address.value && requested.cart_version === version.value) {
        if (!requested.shipping_quote_id) shippingOptions.value = response.data.shipping_quotes
        preview.value = response.data
        quotedShipping.value = requested.shipping_quote_id ?? ''
      }
    } catch (err) {
      if ((err as { status?: number }).status === 409) {
        shipping.value = ''
        shippingOptions.value = []
        preview.value = undefined
        await refresh()
      }
      throw err
    }
  })
  if (fromInitialButton && !problem.value && shippingOptions.value.length) {
    await nextTick()
    shippingSelect.value?.focus()
  }
}
function chooseShipping(event: Event) {
  const select = event.target as HTMLSelectElement
  if (busy.value) {
    select.value = shipping.value
    return
  }
  shipping.value = select.value
  return quote()
}
async function checkout(event: MouseEvent) {
  if (!activeQuote.value?.quote_hash) return
  const trigger = event.currentTarget
  const body = { ...input(), quote_hash: activeQuote.value.quote_hash, ...(notes.value ? { notes: notes.value } : {}) }
  await runCheckout(async () => {
    try {
      const response = await write<{ data: { order_numbers: string[] } }>('/checkout', body)
      const hadFocus = document.activeElement === trigger
      result.value = response.data.order_numbers
      preview.value = undefined
      if (hadFocus) {
        await nextTick()
        if (document.activeElement === document.body || document.activeElement === trigger) confirmation.value?.focus()
      }
      await refresh()
    } catch (err) {
      if ((err as { status?: number, data?: { code?: string } }).status === 409 && (err as { data?: { code?: string } }).data?.code !== 'REQUEST_IN_PROGRESS') {
        shipping.value = ''
        shippingOptions.value = []
        preview.value = undefined
        await refresh()
      }
      throw err
    }
  }, 'Pesanan dibuat.')
}
</script>

<template>
  <section class="stack checkout-page">
    <header class="cart-header">
      <h1>Keranjang belanja</h1>
      <NuxtLink to="/shop">Lanjut belanja</NuxtLink>
    </header>
    <p
      ref="errorSummary"
      :class="{ 'sr-only': !problem }"
      role="alert"
      tabindex="-1"
    >
      {{ problem }}
    </p>
    <p
      class="sr-only"
      role="status"
    >
      {{ busy ? 'Memproses…' : notice }}
    </p>
    <div
      v-if="result.length"
      class="panel stack"
    >
      <h2
        ref="confirmation"
        tabindex="-1"
      >
        Pesanan dibuat
      </h2>
      <NuxtLink
        v-for="n in result"
        :key="n"
        :to="'/pesanan/' + n"
      >Lihat pesanan {{ n }} →</NuxtLink>
    </div>
    <StoreResult
      :status="status"
      :empty="!data?.data.items.length"
      empty-label="Keranjang masih kosong."
      @retry="refresh()"
    >
      <div
        v-if="data"
        class="checkout-layout"
      >
        <section class="panel cart-items">
          <h2>Produk pesanan</h2>
          <article
            v-for="item in data.data.items"
            :key="item.id"
            class="cart-item"
          >
            <div class="cart-product">
              <img
                v-if="item.image_url"
                :src="item.image_url"
                alt=""
                width="80"
                height="80"
                class="cart-photo"
                loading="lazy"
              >
              <div>
                <h3>{{ item.product_name || item.sku }}</h3>
                <p
                  v-if="item.variant_name"
                  class="variant"
                >
                  {{ item.variant_name }}
                </p>
                <small>{{ item.campaign_slug ? 'Preorder' : 'Siap kirim' }} · {{ item.term === 'DEPOSIT' ? 'DP' : 'Penuh' }}</small>
                <p class="unit-price">
                  {{ rupiah(item.display_unit_amount) }} <small>/ unit</small>
                </p>
                <p v-if="item.availability !== 'AVAILABLE'">
                  {{ item.availability === 'PRICE_CHANGED' ? 'Harga berubah. Periksa harga di pratinjau checkout.' : 'Penawaran tidak tersedia.' }}
                </p>
              </div>
            </div>
            <form
              class="item-actions"
              @submit.prevent="change(item.id, false)"
            >
              <label>Jumlah<input
                v-model.number="quantities[item.id]"
                :aria-label="'Jumlah untuk ' + (item.product_name || item.sku)"
                required
                type="number"
                min="1"
                max="10000"
              >
              </label>
              <button
                class="save-qty"
                :disabled="busy || quantities[item.id] === item.qty"
              >
                Simpan
              </button>
              <button
                type="button"
                class="subtle"
                :disabled="busy"
                @click="change(item.id, true)"
              >
                Hapus
              </button>
            </form>
          </article>
        </section>
        <div
          ref="checkoutPanel"
          class="panel stack checkout-summary"
        >
          <h2>Ringkasan pesanan</h2>
          <div class="amount-row">
            <span>Estimasi subtotal produk</span><strong>{{ rupiah(data.data.estimated_total_amount) }}</strong>
          </div>
          <AddressSelect
            v-model="address"
            :error="fieldErrors.address_id?.join(' ')"
          />
          <div v-if="!activeQuote?.quote_hash">
            <button
              ref="initialQuoteButton"
              class="quote-button"
              type="button"
              :aria-disabled="busy || !address"
              @click="quote()"
            >
              Hitung tagihan & ongkir
            </button>
          </div>
          <template v-if="preview">
            <label v-if="shippingOptions.length">Pilih pengiriman<select
              ref="shippingSelect"
              :value="shipping"
              :aria-disabled="busy"
              :aria-invalid="fieldErrors.shipping_quote_id ? true : undefined"
              :aria-describedby="fieldErrors.shipping_quote_id ? 'checkout-shipping-error' : undefined"
              @change="chooseShipping"
            >
              <option value="">Pilih layanan</option>
              <option
                v-for="o in shippingOptions"
                :key="o.id"
                :value="o.id"
              >{{ o.carrier_label }} · {{ o.service_code }} · {{ rupiah(o.amount) }} · {{ o.estimated_days_from }}–{{ o.estimated_days_to }} hari · RajaOngkir</option>
            </select>
            </label>
            <small
              v-if="fieldErrors.shipping_quote_id"
              id="checkout-shipping-error"
            >{{ fieldErrors.shipping_quote_id.join(' ') }}</small>
            <article
              v-for="g in preview.groups"
              :key="g.campaign_slug || g.method"
              class="quote-group"
            >
              <div>
                <h3>{{ g.campaign_slug ? 'Preorder' : 'Siap kirim' }}</h3>
                <dl class="charge-lines">
                  <div><dt>Produk</dt><dd>{{ rupiah(g.subtotal_amount) }}</dd></div>
                  <div v-if="g.discount_amount">
                    <dt>Diskon</dt><dd>-{{ rupiah(g.discount_amount) }}</dd>
                  </div>
                  <div v-if="g.tax_amount">
                    <dt>Pajak</dt><dd>{{ rupiah(g.tax_amount) }}</dd>
                  </div>
                </dl>
                <div class="amount-row">
                  <span>Ongkir domestik</span>
                  <strong>{{ activeQuote?.quote_hash ? rupiah(g.shipping_amount) : 'Pilih layanan pengiriman' }}</strong>
                </div>
              </div>
              <div class="amount-row">
                <span>{{ activeQuote?.quote_hash ? 'Total' : 'Subtotal sebelum ongkir' }}</span><strong>{{ rupiah(g.total_amount) }}</strong>
              </div>
              <div
                v-if="activeQuote?.quote_hash"
                class="amount-row due-now"
              >
                <span>Bayar sekarang</span><strong>{{ rupiah(g.due_now_amount) }}</strong>
              </div>
            </article>
            <template v-if="activeQuote?.quote_hash">
              <p>Penawaran berlaku sampai {{ new Intl.DateTimeFormat('id-ID', { dateStyle: 'medium', timeStyle: 'short', timeZone: 'Asia/Jakarta' }).format(new Date(activeQuote.expires_at)) }} WIB</p>
              <label>Catatan pesanan<textarea
                v-model="notes"
                :aria-invalid="fieldErrors.notes ? true : undefined"
                :aria-describedby="fieldErrors.notes ? 'checkout-notes-error' : undefined"
                maxlength="1000"
              />
              </label>
              <small
                v-if="fieldErrors.notes"
                id="checkout-notes-error"
              >{{ fieldErrors.notes.join(' ') }}</small>
              <button
                :aria-disabled="busy"
                @click="checkout"
              >
                Konfirmasi pesanan
              </button>
            </template>
          </template>
        </div>
      </div>
    </StoreResult>
  </section>
</template>

<style scoped>
.cart-header, .amount-row, .charge-lines div { display:flex; align-items:baseline; justify-content:space-between; gap:var(--s4); }
.cart-header { flex-wrap:wrap; }
.cart-header a { color:var(--action); }
.checkout-layout { display:grid; align-items:start; gap:var(--s5); }
.checkout-layout > * { min-width:0; }
.cart-items, .checkout-summary { padding:clamp(16px, 2.2vw, 32px); }
.cart-items h2, .checkout-summary h2 { font-size:1.35rem; }
.cart-item { border-top:1px solid var(--edge); padding-top:var(--s5); margin-top:var(--s5); display:grid; gap:var(--s3); overflow-wrap:anywhere; }
.cart-product { display:flex; align-items:flex-start; gap:var(--s3); min-width:0; }
.cart-photo { width:clamp(56px, 8vw, 80px); height:auto; aspect-ratio:1; flex:none; object-fit:contain; background:var(--wash); border-radius:var(--radius-input); }
.variant, .cart-item small, .charge-lines { color:var(--muted); }
.unit-price, .due-now strong { color:var(--pink); font-weight:700; }
.item-actions { display:flex; flex-wrap:wrap; gap:var(--s2); align-items:end; }
.item-actions input { width:5.5rem; }
.item-actions button { min-height:44px; padding-inline:var(--s4); }
.save-qty { color:var(--action); background:var(--ice); }
.amount-row { flex-wrap:wrap; }
.checkout-summary > .amount-row { border-block:1px solid var(--edge); padding-block:var(--s4); }
.quote-button { width:100%; }
.quote-group { display:grid; gap:var(--s3); border-top:1px solid var(--edge); padding-top:var(--s4); }
.quote-group p { font-size:.9rem; color:var(--muted); }
.charge-lines { margin:var(--s2) 0; }
.charge-lines dd { margin:0; }
.due-now { font-weight:700; padding:var(--s3); background:var(--blush); border-radius:var(--radius-sm); }
@media (min-width: 56rem) {
  .checkout-layout { grid-template-columns:minmax(0, 1.4fr) minmax(22rem, 1fr); }
  .cart-item { grid-template-columns:minmax(0,1fr) auto; align-items:center; }
}
.stack, :deep(label:has(select)) {
  grid-template-columns: minmax(0, 1fr);
}

:deep(select) {
  width: 100%;
  min-width: 0;
}
</style>
