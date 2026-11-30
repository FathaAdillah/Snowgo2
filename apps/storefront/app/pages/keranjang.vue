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
    <h1>Keranjang</h1>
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
      <template v-if="data">
        <article
          v-for="item in data.data.items"
          :key="item.id"
          class="list-row"
        >
          <div>
            <h3>{{ item.sku }}</h3>
            <small>{{ item.campaign_slug || 'Siap kirim' }} · {{ item.term === 'DEPOSIT' ? 'DP' : 'Penuh' }}</small>
            <p>{{ rupiah(item.display_unit_amount) }}</p>
            <p v-if="item.availability !== 'AVAILABLE'">
              {{ item.availability === 'PRICE_CHANGED' ? 'Harga berubah. Periksa harga di pratinjau checkout.' : 'Penawaran tidak tersedia.' }}
            </p>
          </div>
          <form
            class="filters"
            @submit.prevent="change(item.id, false)"
          >
            <label>Jumlah<input
              v-model.number="quantities[item.id]"
              :aria-describedby="'qty-hint-' + item.id"
              required
              type="number"
              min="1"
              max="10000"
            >
              <small :id="'qty-hint-' + item.id">Masukkan 1–10.000 unit untuk {{ item.sku }}.</small>
            </label>
            <button :disabled="busy">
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
        <div
          ref="checkoutPanel"
          class="panel stack"
        >
          <h2>Checkout</h2>
          <p>Perkiraan harga produk {{ rupiah(data.data.estimated_total_amount) }}</p>
          <AddressSelect
            v-model="address"
            :error="fieldErrors.address_id?.join(' ')"
          />
          <div>
            <button
              ref="initialQuoteButton"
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
              >{{ o.carrier_label }} · {{ o.service_code }} · {{ rupiah(o.amount) }} · {{ o.estimated_days_from }}–{{ o.estimated_days_to }} hari · {{ o.source === 'MANUAL' ? 'Tarif toko' : 'Tarif kurir' }}</option>
            </select>
            </label>
            <small
              v-if="fieldErrors.shipping_quote_id"
              id="checkout-shipping-error"
            >{{ fieldErrors.shipping_quote_id.join(' ') }}</small>
            <article
              v-for="g in preview.groups"
              :key="g.campaign_slug || g.method"
              class="list-row"
            >
              <div>
                <h3>{{ g.campaign_slug || 'Siap kirim' }}</h3>
                <small>Barang {{ rupiah(g.subtotal_amount) }} · Diskon {{ rupiah(g.discount_amount) }} · Pajak {{ rupiah(g.tax_amount) }} · Ongkir {{ rupiah(g.shipping_amount) }}</small>
              </div>
              <div>
                {{ rupiah(g.total_amount) }}<small>Bayar sekarang {{ rupiah(g.due_now_amount) }}</small>
              </div>
            </article>
            <template v-if="activeQuote?.quote_hash">
              <p>Penawaran berlaku sampai {{ activeQuote.expires_at }}</p>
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

            <style scoped>
              .stack, :deep(label:has(select)) {
              grid-template-columns: minmax(0, 1fr);
              }

              :deep(select) {
              width: 100%;
              min-width: 0;
              }
            </style>
          </template>

          <style scoped>
            .stack, :deep(label:has(select)) {
            grid-template-columns: minmax(0, 1fr);
            }

            :deep(select) {
            width: 100%;
            min-width: 0;
            }
          </style>
        </div>
      </template>

      <style scoped>
        .stack, :deep(label:has(select)) {
        grid-template-columns: minmax(0, 1fr);
        }

        :deep(select) {
        width: 100%;
        min-width: 0;
        }
      </style>
    </StoreResult>
    <NuxtLink to="/shop">Lanjut belanja →</NuxtLink>
  </section>
</template>

<style scoped>
.stack, :deep(label:has(select)) {
  grid-template-columns: minmax(0, 1fr);
}

:deep(select) {
  width: 100%;
  min-width: 0;
}
</style>
