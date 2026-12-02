<script setup lang="ts">
const route = useRoute()
const slug = computed(() => String(route.params.slug))
const { data, error, refresh } = await useFetch<StoreRead<'/products/{slug}'>>(() => '/api/v1/products/' + encodeURIComponent(slug.value))
if (error.value?.statusCode === 404) throw createError({ statusCode: 404, statusMessage: 'Produk tidak ditemukan' })
const product = computed(() => data.value?.data)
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
    class="product-detail"
  >
    <div class="product-gallery">
      <img
        v-for="m in product.media"
        :key="m.url"
        :src="m.url"
        :alt="m.alt"
      >
      <div
        v-if="!product.media.length"
        class="cover"
      >
        Snowe GO
      </div>
    </div>
    <div>
      <NuxtLink class="eyebrow" to="/shop">← Kembali ke katalog</NuxtLink>
      <h1>{{ product.name }}</h1>
      <p class="prose-copy">
        {{ product.description }}
      </p>
      <ul>
        <li
          v-for="o in product.offers"
          :key="o.campaign_slug || o.method"
        >
          {{ o.method === 'RTS' ? 'Siap kirim' : 'Preorder' }} · Mulai {{ rupiah(o.from_amount) }}
        </li>
      </ul>
    </div>
    <section class="panel stack">
      <h2>Pilih varian</h2>
      <div
        v-for="v in product.variants"
        :key="v.sku"
        class="stack"
      >
        <h3>{{ v.name }}</h3>
        <small>{{ v.sku }} · {{ v.weight_g }} g</small>
        <div
          v-for="o in v.offers"
          :key="o.campaign_slug || o.method"
        >
          <p>{{ o.method === 'RTS' ? 'Siap kirim' : 'Preorder' }} · {{ rupiah(o.unit_amount) }}</p>
          <p v-if="!o.available">
            Belum tersedia
          </p>
          <NuxtLink
            v-else-if="o.campaign_slug"
            :to="'/drops/' + o.campaign_slug"
          >Pilih termin &amp; lihat jadwal preorder →</NuxtLink>
          <AddToCart
            v-else
            :sku="v.sku"
          />
        </div>
      </div>
    </section>
    <FavoriteButton :slug="product.slug" />
  </article>
</template>
