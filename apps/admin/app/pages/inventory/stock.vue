<script setup lang="ts">
import type { TableColumn } from '@nuxt/ui'
import type { InventoryList, Warehouse } from '~/composables/useInventory'
import type { RemoteChoice } from '~/utils/labels'
import { formatNumber } from '~/utils/format'

definePageMeta({ permission: 'inventory.stock.view' })
useHead({ title: 'Saldo Stok · Snowego Admin' })
type Levels = InventoryList<'/admin/stock-levels'>
type Level = Levels['data'][number]
const { can } = useAdminAuth()
const procurement = ref(false)
const { filters, params, changePage, reset, dirty } = useListFilters({ q: '', warehouse: '', low: 'all' }, f => ({
  q: f.q.trim() || undefined, warehouse: f.warehouse || undefined,
  low_stock: f.low === 'all' ? undefined : f.low
}))
const { data, status, refresh } = useFetch<Levels>(`${inventoryApi}/stock-levels`, { ...inventoryFetch, query: params })
const warehouseChoice = (w: Warehouse): RemoteChoice => ({ value: w.code, label: `${w.code} — ${w.name}` })
const right = { class: { th: 'text-right', td: 'text-right' } }
const columns = computed<TableColumn<Level>[]>(() => [
  { id: 'product', header: 'Produk' },
  { accessorKey: 'sku', header: 'SKU' },
  { accessorKey: 'warehouse_name', header: 'Gudang' },
  { id: 'on_hand', header: 'Fisik', meta: right },
  { id: 'available', header: 'Tersedia', meta: right },
  { id: 'stock_status', header: 'Status' },
  ...(can('inventory.adjustment.create') || can('inventory.movement.view') ? [{ id: 'actions', header: 'Aksi' }] : [])
])
function stockStatus(item: Level) {
  if (item.available <= 0) return { label: 'Stok habis', color: 'error' as const }
  if (item.available <= item.reorder_point) return { label: 'Stok menipis', color: 'warning' as const }
  return { label: 'Tersedia', color: 'success' as const }
}
</script>

<template>
  <AdminPage
    title="Saldo Stok"
    description="Jumlah unit setiap produk di tiap gudang. Tersedia adalah stok fisik yang belum ditahan untuk pesanan; itu jumlah yang masih bisa dijual."
  >
    <div class="flex gap-2">
      <UButton
        label="Ready Stock"
        :variant="procurement ? 'outline' : 'solid'"
        :aria-pressed="!procurement"
        @click="procurement = false"
      />
      <UButton
        label="Stok khusus PO / RO"
        :variant="procurement ? 'solid' : 'outline'"
        :aria-pressed="procurement"
        @click="procurement = true"
      />
    </div>
    <InventoryProcurementStock v-if="procurement" />
    <InventoryListTable
      v-else
      title="Saldo stok"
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
          placeholder="Cari SKU atau nama produk"
          aria-label="Cari stok"
          maxlength="120"
          class="w-full sm:w-72"
        />
        <RemoteSelect
          v-if="can('inventory.warehouse.view')"
          :model-value="filters.warehouse ? { value: filters.warehouse, label: filters.warehouse } : undefined"
          resource="warehouses"
          :query="{ active: '1' }"
          :choice="warehouseChoice"
          placeholder="Semua gudang"
          aria-label="Filter gudang"
          class="w-56"
          @update:model-value="filters.warehouse = String(($event as RemoteChoice | undefined)?.value ?? '')"
        />
        <UInput
          v-else
          v-model="filters.warehouse"
          placeholder="Kode gudang"
          aria-label="Filter kode gudang"
          maxlength="32"
        />
        <USelect
          v-model="filters.low"
          aria-label="Filter ketersediaan"
          class="min-w-44 w-auto shrink-0"
          :ui="{ content: 'min-w-fit' }"
          :items="[{ label: 'Semua saldo', value: 'all' }, { label: 'Stok menipis', value: '1' }, { label: 'Di atas minimum', value: '0' }]"
        />
      </template>
      <template #available-header>
        <span class="inline-flex items-center gap-1">
          Tersedia
          <UTooltip text="Stok fisik dikurangi yang sedang ditahan pesanan. Jumlah ini yang masih bisa dijual.">
            <UIcon
              name="i-lucide-info"
              class="size-4 text-muted"
            />
          </UTooltip>
        </span>
      </template>
      <template #product-cell="{ row }">
        <UUser
          :name="row.original.product_name"
          :description="row.original.variant_name"
          :avatar="{ src: row.original.thumbnail_url ?? undefined, icon: 'i-lucide-image', alt: row.original.product_name, ui: { root: 'rounded-md' } }"
          size="lg"
        />
      </template>
      <template #on_hand-cell="{ row }">
        {{ formatNumber(row.original.on_hand) }}
      </template>
      <template #available-cell="{ row }">
        {{ formatNumber(row.original.available) }}
      </template>
      <template #stock_status-cell="{ row }">
        <UBadge
          v-bind="stockStatus(row.original)"
          variant="subtle"
        />
      </template>
      <template #actions="{ item }">
        <div class="flex gap-2">
          <AdminRowAction
            v-if="can('inventory.movement.view')"
            :to="{ path: '/inventory/movements', query: { level: item.id } }"
            :label="`Lihat riwayat stok ${item.sku} di ${item.warehouse_name}`"
            icon="i-lucide-history"
          />
          <AdminRowAction
            v-if="can('inventory.adjustment.create')"
            :to="{ path: '/inventory/operations', query: { level: item.id } }"
            :label="`Koreksi stok ${item.sku} di ${item.warehouse_name}`"
            icon="i-lucide-pencil"
          />
        </div>
      </template>
    </InventoryListTable>
  </AdminPage>
</template>
