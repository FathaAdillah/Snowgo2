<script setup lang="ts">
definePageMeta({ permission: ['catalog.category.view', 'catalog.brand.view'] })
const { can } = useAdminAuth()
const tabs = computed(() => [
  ...(can('catalog.category.view') ? [{ label: 'Kategori', value: 'categories', icon: 'i-lucide-folder-tree', slot: 'categories' as const }] : []),
  ...(can('catalog.brand.view') ? [{ label: 'Brand', value: 'brands', icon: 'i-lucide-badge-check', slot: 'brands' as const }] : [])
])
const tab = useRouteTab(() => tabs.value.map(item => item.value))
</script>

<template>
  <AdminPage
    title="Kategori & Brand"
    description="Kelompokkan produk agar mudah ditemukan pembeli di storefront."
  >
    <UTabs
      v-model="tab"
      :items="tabs"
      :unmount-on-hide="true"
      class="w-full"
    >
      <template #categories>
        <CatalogResourceManager
          v-if="can('catalog.category.view')"
          resource="categories"
          grant="catalog.category"
          noun="kategori"
          hierarchical
          describable
        />
      </template>
      <template #brands>
        <CatalogResourceManager
          v-if="can('catalog.brand.view')"
          resource="brands"
          grant="catalog.brand"
          noun="brand"
        />
      </template>
    </UTabs>
  </AdminPage>
</template>
