<script setup lang="ts">
import type { RequestQueue } from '~/composables/useRequestOrders'
import { caseStatuses } from '~/composables/useRequestOrders'
import { formatDateTime } from '~/utils/format'

definePageMeta({ permission: 'request_orders.request.view' })
const { filters, params, changePage, reset, dirty } = useListFilters({ number: '', status: 'all', from: '', to: '' }, f => ({
  number: f.number.trim() || undefined, status: f.status === 'all' ? undefined : f.status,
  from: f.from || undefined, to: f.to || undefined
}))
const { data, status, refresh } = useFetch<RequestQueue>(caseApi, { ...inventoryFetch, query: params })
const rows = computed(() => (data.value?.data ?? []).map(r => ({ ...r, id: r.number })))
const columns = computed(() => [
  { accessorKey: 'number', header: 'Nomor' },
  { accessorKey: 'title', header: 'Judul' },
  { accessorKey: 'status', header: 'Status' },
  { accessorKey: 'created_at', header: 'Diajukan' },
  { accessorKey: 'target_date', header: 'Target' },
  { id: 'actions', header: 'Aksi' }
])
</script>

<template>
  <AdminPage
    title="Request Order"
    description="Request Order adalah permintaan barang khusus dari pelanggan: staf meninjau, berdiskusi, lalu mengirim penawaran harga sebelum menjadi pesanan."
  >
    <InventoryListTable
      title="Antrean request"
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
          v-model="filters.number"
          type="search"
          icon="i-lucide-search"
          maxlength="40"
          placeholder="Nomor request lengkap"
          aria-label="Cari request"
          class="w-full sm:w-72"
        />
        <StatusSelect
          v-model="filters.status"
          :items="[{ label: 'Semua status', value: 'all' }, ...Object.entries(caseStatuses).map(([value, label]) => ({ label, value }))]"
        />
        <UInput
          v-model="filters.from"
          type="date"
          aria-label="Diajukan dari tanggal"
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
          :to="`/request-orders/${row.original.number}`"
          class="font-medium"
        >
          {{ row.original.number }}
        </ULink>
      </template>
      <template #status-cell="{ row }">
        <StatusBadge :value="row.original.status" />
      </template>
      <template #created_at-cell="{ row }">
        {{ formatDateTime(row.original.created_at) }}
      </template>
      <template #target_date-cell="{ row }">
        {{ row.original.target_date ?? '—' }}
      </template>
      <template #actions="{ item }">
        <AdminRowAction
          :to="`/request-orders/${item.number}`"
          :label="`Lihat request ${item.number}`"
          icon="i-lucide-eye"
        />
      </template>
    </InventoryListTable>
  </AdminPage>
</template>
