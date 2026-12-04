<script setup lang="ts">
type Product = StoreRead<'/products/{slug}'>['data']
const props = defineProps<{ product: Product }>()
const sku = defineModel<string>({ required: true })
const variant = computed(() => props.product.variants.find(v => v.sku === sku.value))
const choice = ref('')
const offers = computed(() => variant.value?.offers ?? [])
watch(offers, (list) => {
  const first = list.find(o => o.available) ?? list[0]
  choice.value = first?.campaign_slug ?? first?.method ?? ''
}, { immediate: true })
const offer = computed(() => offers.value.find(o => (o.campaign_slug ?? o.method) === choice.value))
const all = computed(() => props.product.variants.flatMap(v => v.offers))
const price = computed(() => {
  if (offer.value) return rupiah(offer.value.unit_amount)
  if (variant.value) return 'Belum tersedia'
  const values = all.value.map(o => o.unit_amount)
  if (!values.length) return 'Belum tersedia'
  const min = Math.min(...values)
  const max = Math.max(...values)
  return min === max ? rupiah(min) : `${rupiah(min)} – ${rupiah(max)}`
})
const media = computed(() => props.product.media.find(m => m.sku === sku.value) ?? props.product.media.find(m => !m.sku) ?? props.product.media[0])
const total = computed(() => all.value.reduce((n, o) => n + o.available_qty, 0))
const limit = computed(() => Math.min(offer.value?.available_qty ?? 0, offer.value?.max_qty ?? 10000, 10000))
</script>

<template>
  <section
    id="varian"
    class="variant-section"
    aria-labelledby="variant-title"
  >
    <small class="eyebrow">{{ product.offers.every(o => o.method === 'PO') && product.offers.length ? 'Produk preorder' : 'Pilihan produk' }}</small>
    <h2 id="variant-title">
      Varian
    </h2>
    <AddToCart
      :sku="sku"
      :campaign="offer?.campaign_slug"
      :min="offer?.min_qty"
      :max="limit"
      :full="offer?.full_allowed ?? true"
      :deposit="offer?.deposit_allowed"
      :locked="!offer?.available"
    >
      <template #variants>
        <div class="picker-caption">
          Pilih varian produk
        </div>
        <div
          class="picker-summary"
          :class="{ chosen: variant }"
          aria-live="polite"
        >
          <img
            v-if="media"
            :src="media.url"
            :alt="media.alt || product.name"
            width="80"
            height="80"
          >
          <SnowIcon
            v-else
            name="shopping-bag"
          />
          <div>
            <small>{{ variant ? 'Harga pilihan' : 'Rentang harga' }}</small>
            <strong>{{ price }}</strong>
            <b>{{ variant?.name || 'Belum ada pilihan' }}</b>
            <small>{{ variant ? `${offer?.available_qty ?? 0} tersedia` : `${total} unit total` }}</small>
          </div>
        </div>
        <fieldset class="picker-choices">
          <legend>Variasi</legend>
          <div class="choice-wrap">
            <button
              v-for="v in product.variants"
              :key="v.sku"
              type="button"
              :aria-label="`${v.name} · ${v.sku}`"
              :aria-pressed="sku === v.sku"
              @click="sku = v.sku"
            >
              {{ v.name }}
            </button>
          </div>
          <p v-if="!product.variants.length">
            Belum ada varian yang tersedia.
          </p>
          <label v-if="offers.length > 1">Pilih cara beli
            <select v-model="choice"><option
              v-for="o in offers"
              :key="o.campaign_slug || o.method"
              :value="o.campaign_slug || o.method"
            >{{ o.method === 'RTS' ? 'Siap kirim' : `Preorder · ${o.ends_at ? preorderDeadline(o.ends_at) : o.campaign_slug}` }} · {{ rupiah(o.unit_amount) }}{{ o.available ? '' : ' · Habis' }}</option></select>
          </label>
        </fieldset>
      </template>
      <template #details>
        <p
          v-if="offer?.campaign_slug"
          class="payment-note"
        >
          {{ offer.ends_at ? `PO tutup ${preorderDeadline(offer.ends_at)}. ` : '' }}{{ offer.deposit_allowed && offer.deposit_unit_amount ? `DP per unit ${rupiah(offer.deposit_unit_amount)}.` : 'Bayar penuh untuk pilihan ini.' }} Ongkir domestik dihitung saat checkout. Biaya impor tambahan, jika ada, memerlukan persetujuan.
        </p>
      </template>
    </AddToCart>
  </section>
</template>
