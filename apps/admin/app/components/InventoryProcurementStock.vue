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
        placeholder="Cari pesanan, produk, atau SKU"
        aria-label="Cari stok khusus pesanan"
      />
    </template>
  </InventoryListTable>
</template>
