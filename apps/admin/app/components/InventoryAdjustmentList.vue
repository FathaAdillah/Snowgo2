<script setup lang="ts">
import type { TableColumn } from '@nuxt/ui'
import type { InventoryList } from '~/composables/useInventory'
import { formatSigned } from '~/utils/format'
import { reasonLabel } from '~/utils/labels'

type Adjustments = InventoryList<'/admin/stock-adjustments'>
const page = ref(1)
const { data, status, refresh } = useFetch<Adjustments>(`${inventoryApi}/stock-adjustments`, { ...inventoryFetch, query: { page } })
defineExpose({ refresh })
const right = { class: { th: 'text-right', td: 'text-right' } }
const columns: TableColumn<Adjustments['data'][number]>[] = [
  { accessorKey: 'created_at', header: 'Waktu', cell: ({ row }) => inventoryTime(row.original.created_at) },
  { id: 'product', header: 'Produk' }, { accessorKey: 'sku', header: 'SKU' }, { accessorKey: 'warehouse_name', header: 'Gudang' },
  { id: 'delta', header: 'Perubahan fisik', meta: right }, { id: 'reason', header: 'Alasan' }
]
</script>

<template>
  <div class="space-y-3">
    <h2 class="font-semibold text-highlighted">
      Riwayat koreksi
    </h2>
    <InventoryListTable
      title="Riwayat koreksi"
      :rows="data?.data ?? []"
      :columns="columns"
      :status="status"
      :meta="data?.meta"
      @retry="refresh()"
      @page="page = $event"
    >
      <template #product-cell="{ row }">
        <div class="min-w-0">
          <p class="font-medium text-highlighted">
            {{ row.original.product_name }}
          </p>
          <p class="text-sm text-muted">
            {{ row.original.variant_name }}
          </p>
        </div>
      </template>
      <template #delta-cell="{ row }">
        <span :class="row.original.delta < 0 ? 'text-error' : 'text-success'">{{ formatSigned(row.original.delta) }}</span>
      </template>
      <template #reason-cell="{ row }">
        {{ reasonLabel(row.original.reason_code, 'inventory') }}
      </template>
    </InventoryListTable>
  </div>
</template>
