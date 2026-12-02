<script setup lang="ts">
definePageMeta({ permission: ['catalog.collection.view', 'catalog.tag.view'] })
const { can } = useAdminAuth()
const tabs = computed(() => [
  ...(can('catalog.collection.view') ? [{ label: 'Koleksi', value: 'collections', icon: 'i-lucide-bookmark', slot: 'collections' as const }] : []),
  ...(can('catalog.tag.view') ? [{ label: 'Tag', value: 'tags', icon: 'i-lucide-tag', slot: 'tags' as const }] : [])
])
const tab = useRouteTab(() => tabs.value.map(item => item.value))
</script>

<template>
  <AdminPage
    title="Koleksi & Tag"
    description="Kurasi produk untuk kampanye dan filter pencarian."
  >
    <UTabs
      v-model="tab"
      :items="tabs"
      :unmount-on-hide="true"
      class="w-full"
    >
      <template #collections>
        <CatalogResourceManager
          resource="collections"
          grant="catalog.collection"
          noun="koleksi"
          describable
        />
      </template>
      <template #tags>
        <CatalogResourceManager
          resource="tags"
          grant="catalog.tag"
          noun="tag"
        />
      </template>
    </UTabs>
  </AdminPage>
</template>
