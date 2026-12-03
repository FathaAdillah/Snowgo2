<script setup lang="ts">
const route = useRoute()
const { data, error } = await useFetch<StoreRead<'/preorders/{slug}'>>(() => '/api/v1/preorders/' + encodeURIComponent(String(route.params.slug)))
if (error.value) throw createError({ statusCode: error.value.statusCode || 503, statusMessage: 'Preorder tidak dapat dimuat' })
const variants = data.value?.data.variants ?? []
const match = variants.find(v => v.sku === route.query.sku)
const slug = match?.product_slug ?? (new Set(variants.map(v => v.product_slug)).size === 1 ? variants[0]?.product_slug : undefined)
await navigateTo(slug ? { path: '/produk/' + encodeURIComponent(slug), query: { sku: match?.sku }, hash: match ? '#varian' : '' } : '/shop?method=PO', { replace: true })
</script>

<template>
  <p role="status">
    Membuka katalog preorder…
  </p>
</template>
