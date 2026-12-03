<script setup lang="ts">
const route = useRoute()
const search = ref('')
watch(() => route.query.q, (q) => {
  search.value = typeof q === 'string' ? q : ''
}, { immediate: true })
</script>

<template>
  <form
    class="search-bar"
    role="search"
    @submit.prevent="navigateTo({ path: '/shop', query: search.trim() ? { q: search.trim() } : {} })"
  >
    <BaseSearchInput
      v-model="search"
      label="Cari produk"
      placeholder="Cari produk, karakter, atau kategori…"
    />
    <button aria-label="Cari">
      <SnowIcon name="search" />
    </button>
  </form>
</template>
