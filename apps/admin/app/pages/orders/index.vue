<script setup lang="ts">
import type { paths } from '@snowego/api-types'
import { statusMeta } from '~/utils/status'
import { formatDateTime, formatRupiah } from '~/utils/format'

type Page = paths['/admin/orders']['get']['responses'][200]['content']['application/json']
definePageMeta({ permission: 'orders.order.view' })

const { filters, params, changePage, reset, dirty } = useListFilters(
  { q: '', status: 'all', method: 'all', fulfillment: 'all', from: '', to: '' },
  f => ({
    q: f.q.trim() || undefined,
    status: f.status === 'all' ? undefined : f.status,
    method: f.method === 'all' ? undefined : f.method,
    fulfillment: f.fulfillment === 'all' ? undefined : f.fulfillment,
    from: f.from || undefined,
    to: f.to || undefined
  })
)
const { data, status, refresh } = useFetch<Page>('/api/v1/admin/orders', { ...inventoryFetch, query: params })
const rows = computed(() => (data.value?.data ?? []).map(row => ({ ...row, id: row.number })))

const statusItems = [{ label: 'Semua status', value: 'all' }, ...['PENDING_PAYMENT', 'CONFIRMED', 'COMPLETED', 'CANCELLED', 'EXPIRED'].map(value => ({ label: statusMeta(value).label, value }))]
const methodItems = [{ label: 'Semua cara beli', value: 'all' }, ...['READY_TO_SHIP', 'PREORDER', 'REQUEST_ORDER'].map(value => ({ label: statusMeta(value).label, value }))]
const fulfillmentItems = [{ label: 'Semua pengiriman', value: 'all' }, ...['UNFULFILLED', 'AWAITING_STOCK', 'READY_TO_PACK', 'PACKING', 'PACKED', 'READY_FOR_DISPATCH', 'PARTIALLY_SHIPPED', 'SHIPPED', 'DELIVERED', 'RETURNED'].map(value => ({ label: statusMeta(value).label, value }))]

function dispatchDue(value?: string | null) {
  if (!value) return '—'
  return Date.parse(value) < Date.now() ? `Lewat SLA · ${formatDateTime(value)}` : formatDateTime(value)
}
const right = { class: { th: 'text-right', td: 'text-right' } }
const columns = computed(() => [
  { accessorKey: 'number', header: 'Pesanan' },
  { accessorKey: 'created_at', header: 'Tanggal' },
  { accessorKey: 'customer_name', header: 'Pelanggan' },
  { accessorKey: 'method', header: 'Cara beli' },
  { accessorKey: 'total_amount', header: 'Total', meta: right },
  { accessorKey: 'status', header: 'Status' },
  { accessorKey: 'payment_status', header: 'Pembayaran' },
  { accessorKey: 'fulfillment_status', header: 'Pengiriman' },
  { accessorKey: 'dispatch_due_at', header: 'Batas kirim' },
  { id: 'actions', header: 'Aksi' }
])
</script>

<template>
  <AdminPage
    title="Semua Order"
    description="Semua pesanan pelanggan: siap kirim (RTS), preorder, dan request order. Batas kirim adalah tenggat agar paket diserahkan ke kurir sesuai SLA."
  >
    <InventoryListTable
      title="Pesanan"
      :columns="columns"
      :rows="rows"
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
          placeholder="Cari nomor atau nama pelanggan"
          aria-label="Cari pesanan"
          maxlength="120"
          class="w-full sm:w-72"
        />
        <StatusSelect
          v-model="filters.status"
          :items="statusItems"
        />
        <StatusSelect
          v-model="filters.method"
          :items="methodItems"
        />
        <StatusSelect
          v-model="filters.fulfillment"
          :items="fulfillmentItems"
        />
        <UInput
          v-model="filters.from"
          type="date"
          aria-label="Dari tanggal"
          :max="filters.to || undefined"
          class="w-auto shrink-0"
        />
        <UInput
          v-model="filters.to"
          type="date"
          aria-label="Sampai tanggal"
          :min="filters.from || undefined"
          class="w-auto shrink-0"
        />
      </template>
      <template #number-cell="{ row }">
        <ULink
          :to="`/orders/${row.original.number}`"
          class="font-medium"
        >
          {{ row.original.number }}
        </ULink>
      </template>
      <template #created_at-cell="{ row }">
        {{ formatDateTime(row.original.created_at) }}
      </template>
      <template #customer_name-cell="{ row }">
        {{ row.original.customer_name ?? '—' }}
      </template>
      <template #method-cell="{ row }">
        <StatusBadge :value="row.original.method" />
      </template>
      <template #total_amount-cell="{ row }">
        {{ formatRupiah(row.original.total_amount) }}
      </template>
      <template #dispatch_due_at-header>
        <span class="inline-flex items-center gap-1">
          Batas kirim
          <UTooltip text="Tenggat agar paket pesanan yang sudah lunas diserahkan ke kurir sesuai SLA. Lewat tanggal ini perlu diprioritaskan.">
            <UIcon
              name="i-lucide-info"
              class="size-4 text-muted"
            />
          </UTooltip>
        </span>
      </template>
      <template #dispatch_due_at-cell="{ row }">
        {{ dispatchDue(row.original.dispatch_due_at) }}
      </template>
      <template #actions="{ item }">
        <AdminRowAction
          :to="`/orders/${item.number}`"
          :label="`Lihat pesanan ${item.number}`"
          icon="i-lucide-eye"
        />
      </template>
    </InventoryListTable>
  </AdminPage>
</template>
