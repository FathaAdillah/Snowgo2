<script setup lang="ts">
import type { TableColumn } from '@nuxt/ui'
import type { paths } from '@snowego/api-types'
import { formatRupiah } from '~/utils/format'

definePageMeta({ permission: 'catalog.variant.view' })
type Page = paths['/admin/variants']['get']['responses'][200]['content']['application/json']
type Variant = Page['data'][number]
const { can } = useAdminAuth()
const { filters, params, changePage, reset, dirty } = useListFilters({ q: '', active: 'all' }, f => ({
  q: f.q.trim() || undefined, active: f.active === 'all' ? undefined : f.active
}))
const { data, status, refresh } = useFetch<Page>(`${inventoryApi}/variants`, { ...inventoryFetch, query: params })
const right = { class: { th: 'text-right', td: 'text-right' } }
const columns: TableColumn<Variant>[] = [
  { id: 'product', header: 'Produk' },
  { accessorKey: 'sku', header: 'SKU' },
  { id: 'price', header: 'Harga', meta: right },
  { accessorKey: 'active', header: 'Status' },
  { id: 'actions', header: 'Aksi' }
]
</script>

<template>
  <AdminPage
    title="Varian & SKU"
    description="Semua varian produk beserta SKU dan harga Ready Stock dalam satu daftar. Buka varian untuk mengubah data lewat halaman produknya."
  >
    <InventoryListTable
      title="Daftar varian"
      :columns="columns"
      :rows="data?.data ?? []"
      :status="status"
      :meta="data?.meta"
      :resettable="dirty"
      @page="changePage"
      @retry="refresh()"
      @reset="reset"
    >
      <template #filters>
        <UInput
          v-model="filters.q"
          type="search"
          icon="i-lucide-search"
          placeholder="Cari SKU, varian atau produk"
          aria-label="Cari varian"
          maxlength="120"
          class="w-full sm:w-72"
        />
        <USelect
          v-model="filters.active"
          aria-label="Status varian"
          :items="[{ label: 'Semua status', value: 'all' }, { label: 'Aktif', value: '1' }, { label: 'Tidak aktif', value: '0' }]"
          class="w-44"
        />
      </template>
      <template #product-cell="{ row }">
        <UUser
          :name="row.original.product_name"
          :description="row.original.name"
          :avatar="{ src: row.original.thumbnail_url ?? undefined, icon: 'i-lucide-image', alt: row.original.product_name, ui: { root: 'rounded-md' } }"
          size="lg"
        />
      </template>
      <template #price-cell="{ row }">
        {{ formatRupiah(row.original.rts_enabled ? row.original.rts_price_amount : null) }}
      </template>
      <template #actions="{ item }">
        <AdminRowAction
          :to="`/catalog/products/${item.product_id}?tab=variants`"
          :label="`${can('catalog.variant.update') ? 'Kelola' : 'Lihat'} varian ${item.name}`"
          :icon="can('catalog.variant.update') ? 'i-lucide-pencil' : 'i-lucide-eye'"
        />
      </template>
    </InventoryListTable>
  </AdminPage>
</template>
