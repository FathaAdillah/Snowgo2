<script setup lang="ts">
import { watch } from 'vue'

const props = withDefaults(defineProps<{ sku: string, campaign?: string, min?: number, max?: number, full?: boolean, deposit?: boolean, locked?: boolean }>(), {
  full: true
})
const qty = ref(props.min ?? 1)
const term = ref(props.full === false ? 'DEPOSIT' : 'FULL')
const { busy, notice, problem, run } = useCustomerAction()
watch(() => [props.sku, props.campaign, props.min, props.full], () => {
  qty.value = props.min ?? 1
  term.value = props.full === false ? 'DEPOSIT' : 'FULL'
  notice.value = problem.value = ''
})
const route = useRoute()
async function add(checkout: boolean) {
  if (props.locked || !props.sku || !Number.isInteger(qty.value) || qty.value < (props.min ?? 1) || qty.value > (props.max ?? 10000)) return
  const item = { qty: qty.value, term: term.value, sku: props.sku, ...(props.campaign ? { campaign_slug: props.campaign } : {}) }
  try {
    const cart = await $fetch<StoreRead<'/cart'>>('/api/v1/cart')
    await customerWrite('/cart/items', 'POST', { cart_version: cart.data.version, ...item })
    if (checkout) await navigateTo('/keranjang')
  } catch (err) {
    if ((err as { status?: number }).status === 401) {
      await navigateTo({ path: '/masuk', query: { next: route.fullPath } })
      return
    }
    throw err
  }
}
function submit(event: Event) {
  const checkout = ((event as SubmitEvent).submitter as HTMLButtonElement | null)?.value === 'checkout'
  return run(() => add(checkout), 'Jumlah di keranjang tersimpan.')
}
</script>

<template>
  <form
    class="purchase-panel"
    @submit.prevent="submit"
  >
    <div class="picker-left">
      <slot name="variants" />
      <div class="picker-quantity">
        <strong>Jumlah</strong>
        <BaseQuantityStepper
          v-model="qty"
          :min="min"
          :max="max"
          :disabled="locked || busy"
        />
        <small>{{ !sku ? 'Pilih varian terlebih dahulu.' : locked ? 'Pilihan ini belum dapat dipesan.' : `Minimal ${min ?? 1}, maksimal ${max ?? 10000} unit untuk pilihan ini.` }}</small>
      </div>
    </div>
    <div class="picker-aside">
      <slot name="details" />
      <label v-if="campaign">Pembayaran<select v-model="term">
        <option
          v-if="full !== false"
          value="FULL"
        >Penuh</option>
        <option
          v-if="deposit"
          value="DEPOSIT"
        >DP</option>
      </select>
      </label>
      <div class="payment-note">
        <SnowIcon name="shopping-bag" /><div><strong>Tinjau pesanan di keranjang</strong><small>Belum ada pembayaran saat kamu menambahkan produk.</small></div>
      </div>
    </div>
    <div class="purchase-buttons">
      <button
        class="basket-button"
        :disabled="locked || busy"
      >
        <SnowIcon name="shopping-cart" /> Tambah ke keranjang
      </button>
      <button
        type="submit"
        value="checkout"
        :disabled="locked || busy"
      >
        Beli sekarang
      </button>
    </div>
    <p
      v-if="notice"
      role="status"
    >
      {{ notice }} <NuxtLink to="/keranjang">Lihat keranjang</NuxtLink>
    </p>
    <p
      v-if="problem"
      role="alert"
    >
      {{ problem }}
    </p>
  </form>
</template>
