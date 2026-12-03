<script setup lang="ts">
const route = useRoute()
const drawer = useTemplateRef('categoryDrawer')
watch(() => route.fullPath, () => drawer.value?.close())
const { data: categories, error: categoryError, refresh: retryCategories } = await useFetch<StoreRead<'/categories'>>('/api/v1/categories', { query: { per_page: 100 } })
</script>

<template>
  <div>
    <header class="shop-header">
      <div class="top-bar">
        <NuxtLink
          to="/"
          class="brand"
          aria-label="Snowe GO, beranda"
        >
          <img
            src="/brand/snow-logo.webp"
            alt=""
            width="56"
            height="56"
          >Snowe GO</NuxtLink>
        <StoreSearchBar />
        <StoreNavbar />
      </div>
      <StoreCategoryNavigation
        :categories="categories?.data"
        @open="drawer?.open()"
      />
    </header>
    <BaseModal
      ref="categoryDrawer"
      label="Semua kategori"
      drawer
    >
      <p>Pilih koleksi yang ingin kamu jelajahi.</p>
      <nav
        class="drawer-items"
        aria-label="Pilih kategori"
        @click="drawer?.close()"
      >
        <NuxtLink to="/shop"><SnowIcon name="shopping-bag" /> Semua produk</NuxtLink>
        <NuxtLink
          v-for="c in categories?.data"
          :key="c.slug"
          :to="{ path: '/shop', query: { category: c.slug } }"
        ><SnowIcon name="sparkles" /> {{ c.name }}</NuxtLink>
      </nav>
      <button
        v-if="categoryError"
        @click="retryCategories()"
      >
        Muat ulang kategori
      </button>
    </BaseModal>
  </div>
</template>
