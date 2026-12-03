<script setup lang="ts">
const props = defineProps<{ category: string, exclude: string }>()
const { data } = await useFetch<StoreRead<'/products'>>('/api/v1/products', { query: computed(() => ({ category: props.category, per_page: 5 })) })
const products = computed(() => data.value?.data.filter(p => p.slug !== props.exclude).slice(0, 4) ?? [])
</script>

<template>
  <section
    v-if="products.length"
    class="stack"
  >
    <div class="section-title">
      <h2>Dari kategori yang sama</h2><NuxtLink :to="{ path: '/shop', query: { category } }">Lihat semua</NuxtLink>
    </div>
    <ProductGrid :products="products" />
  </section>
</template>
