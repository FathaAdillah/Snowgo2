<script setup lang="ts">
const route = useRoute()
const slug = computed(() => String(route.params.slug))
const { data, error, refresh } = await useFetch<StoreRead<'/products/{slug}'>>(() => '/api/v1/products/' + encodeURIComponent(slug.value))
if (error.value?.statusCode === 404) throw createError({ statusCode: 404, statusMessage: 'Produk tidak ditemukan' })
const product = computed(() => data.value?.data)
const sku = ref('')
watch([product, () => route.query.sku], ([record, requested]) => {
  sku.value = record?.variants.find(v => v.sku === requested)?.sku ?? ''
}, { immediate: true })
const schedules = computed(() => {
  const groups = new Map<string, NonNullable<typeof product.value>['variants'][number]['offers'][number]>()
  for (const variant of product.value?.variants ?? []) {
    if (sku.value && variant.sku !== sku.value) continue
    for (const offer of variant.offers) {
      if (offer.campaign_slug) groups.set(offer.campaign_slug, offer)
    }
  }
  return [...groups.values()]
})
const starting = computed(() => {
  const offers = product.value?.offers ?? []
  const available = offers.filter(o => o.available)
  return offers.length ? Math.min(...(available.length ? available : offers).map(o => o.from_amount)) : null
})
useStoreSeo(() => product.value?.seo_title || (product.value?.name ?? 'Produk') + ' · Snowe GO', () => product.value?.seo_description || product.value?.description || '', () => '/produk/' + encodeURIComponent(slug.value))
useHead(() => ({ script: product.value
  ? [{ type: 'application/ld+json', textContent: JSON.stringify({
      '@context': 'https://schema.org', '@type': 'Product', 'name': product.value.name, 'description': product.value.description, 'image': product.value.media.map(m => m.url),
      'offers': product.value.variants.flatMap(v => v.offers.map(o => ({ '@type': 'Offer', 'sku': v.sku, 'price': o.unit_amount, 'priceCurrency': 'IDR', 'availability': 'https://schema.org/' + (o.available ? o.method === 'PO' ? 'PreOrder' : 'InStock' : 'OutOfStock') })))
    }).replaceAll('<', '\\u003c') }]
  : [] }))
</script>

<template>
  <section
    v-if="error"
    role="alert"
  >
    Produk tidak dapat dimuat. <button @click="refresh()">
      Coba lagi
    </button>
  </section>
  <article
    v-else-if="product"
    class="stack"
  >
    <NuxtLink
      class="eyebrow"
      to="/shop"
    >← Kembali ke katalog</NuxtLink>
    <ProductShowcase
      :name="product.name"
      :media="product.media"
      :sku="sku"
    >
      <div class="actions">
        <span
          v-for="method in new Set(product.offers.map(o => o.method))"
          :key="method"
          class="badge"
        >{{ method === 'RTS' ? 'Siap kirim' : 'Preorder' }}</span>
      </div>
      <h1>{{ product.name }}</h1>
      <strong
        v-if="starting != null"
        class="display-price"
      >Mulai {{ rupiah(starting) }}</strong>
      <PreOrderPeriodCard
        v-for="offer in schedules"
        :key="offer.campaign_slug"
        :offer="offer"
      />
      <a
        v-if="product.variants.length"
        href="#varian"
        class="button"
      >Pilih variasi &amp; tambahan</a>
      <FavoriteButton :slug="product.slug" />
    </ProductShowcase>
    <VariantPicker
      v-model="sku"
      :product="product"
    />
    <ProductReviews
      :key="product.slug"
      :slug="product.slug"
      :name="product.name"
    />
    <section
      v-if="product.description"
      class="panel stack"
    >
      <h2>Tentang produk</h2><p class="prose-copy">
        {{ product.description }}
      </p>
    </section>
    <ProductRecommendation
      v-if="product.category_slugs[0]"
      :category="product.category_slugs[0]"
      :exclude="product.slug"
    />
  </article>
</template>
