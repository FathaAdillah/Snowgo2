<script setup lang="ts">
import type { paths } from '@snowego/api-types'

type Page = paths['/admin/procurement-stock']['get']['responses'][200]['content']['application/json']
const q = ref('')
const { params, changePage } = useInventoryPaging(() => ({ q: q.value.trim() || undefined }))
const { data, status, refresh } = useFetch<Page>(`${inventoryApi}/procurement-stock`, { ...inventoryFetch, query: params })
const right = { class: { th: 'text-right', td: 'text-right' } }
const columns = [
  { accessorKey: 'name', header: 'Barang' }, { accessorKey: 'order_number', header: 'Pesanan' },
  { accessorKey: 'warehouse_name', header: 'Gudang' }, { accessorKey: 'received_qty', header: 'Diterima', meta: right },
  { accessorKey: 'shipped_qty', header: 'Dikirim', meta: right }, { accessorKey: 'on_hand', header: 'Masih di gudang', meta: right }
]
</script>

<template>
  <InventoryListTable
    title="Stok khusus pesanan"
    :columns="columns"
    :rows="data?.data ?? []"
    :status="status"
    :meta="data?.meta"
    @retry="refresh()"
    @page="changePage"
  >
    <template #filters>
      <UInput
        v-model="q"
        type="search"
        icon="i-lucide-search"
        maxlength="120"
        class="w-full sm:w-72"
        placeholder="Cari pesanan, produk, atau SKU"
        aria-label="Cari stok khusus pesanan"
      />
    </template>
    <template #name-cell="{ row }">
      <UUser
        :name="row.original.name ?? row.original.sku ?? 'Barang pesanan'"
        :description="[row.original.variant, row.original.sku].filter(Boolean).join(' / ')"
        :avatar="{ src: row.original.thumbnail_url ?? undefined, icon: 'i-lucide-image', ui: { root: 'rounded-md' } }"
        size="lg"
      />
    </template>
    <template #on_hand-cell="{ row }">
      <UBadge
        color="info"
        variant="subtle"
      >
        {{ row.original.on_hand }} unit
      </UBadge>
    </template>
  </InventoryListTable>
</template>
