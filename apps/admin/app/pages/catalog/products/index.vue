<script setup lang="ts">
import type { TableColumn } from '@nuxt/ui'
import type { paths } from '@snowego/api-types'

definePageMeta({ permission: 'catalog.product.view' })
type Page = paths['/admin/products']['get']['responses'][200]['content']['application/json']
type Product = Page['data'][number]
const { can } = useAdminAuth()
const { filters, params, changePage, reset, dirty } = useListFilters({ q: '', active: 'all' }, f => ({
  q: f.q.trim() || undefined, active: f.active === 'all' ? undefined : f.active
}))
const { data, status, refresh } = useFetch<Page>(`${inventoryApi}/products`, { ...inventoryFetch, query: params })
const right = { class: { th: 'text-right', td: 'text-right' } }
const columns: TableColumn<Product>[] = [
  { id: 'product', header: 'Produk' },
  { id: 'brand', header: 'Brand' },
  { id: 'variants', header: 'Varian', meta: right },
  { id: 'price', header: 'Harga mulai', meta: right },
  { accessorKey: 'status', header: 'Status' },
  { id: 'actions', header: 'Aksi' }
]
</script>

<template>
  <AdminPage
    title="Produk"
    description="Kelola informasi produk, varian, harga dan gambar yang tampil di storefront."
  >
    <template
      v-if="can('catalog.product.create')"
      #actions
    >
      <UButton
        icon="i-lucide-plus"
        label="Tambah produk"
        to="/catalog/products/new"
      />
    </template>
    <InventoryListTable
      title="Daftar produk"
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
          placeholder="Cari nama produk"
          aria-label="Cari produk"
          maxlength="120"
          class="w-full sm:w-72"
        />
        <USelect
          v-model="filters.active"
          aria-label="Status terbit"
          :items="[{ label: 'Semua status', value: 'all' }, { label: 'Diterbitkan', value: '1' }, { label: 'Draf atau diarsipkan', value: '0' }]"
          class="w-52"
        />
      </template>
      <template #product-cell="{ row }">
        <UUser
          :name="row.original.name"
          :description="`/${row.original.slug}`"
          :avatar="{ src: row.original.thumbnail_url ?? undefined, icon: 'i-lucide-image', alt: row.original.name, ui: { root: 'rounded-md' } }"
          size="lg"
        />
      </template>
      <template #brand-cell="{ row }">
        {{ row.original.brand_name ?? '—' }}
      </template>
      <template #variants-cell="{ row }">
        {{ formatNumber(row.original.variant_count) }}
      </template>
      <template #price-cell="{ row }">
        <span class="inline-flex items-center justify-end gap-1">
          {{ formatRupiah(row.original.price_from ?? row.original.preorder_price_from) }}
          <UTooltip
            v-if="row.original.price_from == null && row.original.preorder_price_from != null"
            text="Produk ini hanya dijual lewat preorder; harga mengikuti kampanye yang sedang dibuka."
          >
            <UBadge
              label="Preorder"
              color="info"
              variant="subtle"
              size="sm"
            />
          </UTooltip>
        </span>
      </template>
      <template #actions="{ item }">
        <AdminRowAction
          :to="`/catalog/products/${item.id}`"
          :label="`${can('catalog.product.update') ? 'Kelola' : 'Lihat'} produk ${item.name}`"
          :icon="can('catalog.product.update') ? 'i-lucide-pencil' : 'i-lucide-eye'"
        />
      </template>
    </InventoryListTable>
  </AdminPage>
</template>
