<script setup lang="ts">
import type { paths } from '@snowego/api-types'
import type { RemoteChoice } from '~/utils/labels'
import { statusMeta } from '~/utils/status'

type Page = paths['/admin/procurement-vendor-shipments']['get']['responses'][200]['content']['application/json']
definePageMeta({ permission: 'procurement.batch.view' })
const supplier = ref<RemoteChoice>()
watch(supplier, () => changePage(1))
const { filters, params, changePage, reset, dirty } = useListFilters({ status: 'all', q: '' }, f => ({
  status: f.status === 'all' ? undefined : f.status, q: f.q.trim() || undefined,
  supplier_id: supplier.value ? String(supplier.value.value) : undefined
}))
const { data, status, refresh } = useFetch<Page>('/api/v1/admin/procurement-vendor-shipments', { ...inventoryFetch, query: params })
const statuses = ['SHIPPED', 'IN_TRANSIT', 'ARRIVED_IN_INDONESIA', 'AT_WAREHOUSE', 'PROBLEM']
const columns = [
  { accessorKey: 'tracking_number', header: 'No. resi' },
  { accessorKey: 'courier_name', header: 'Ekspedisi vendor' },
  { accessorKey: 'batch_number', header: 'Batch' },
  { accessorKey: 'supplier_name', header: 'Vendor' },
  { accessorKey: 'status', header: 'Status' },
  { accessorKey: 'shipped_on', header: 'Dikirim' },
  { accessorKey: 'eta_date', header: 'Perkiraan tiba' }
]
</script>

<template>
  <AdminPage
    title="Rekap Resi Vendor"
    description="Status resi mencatat posisi paket dari vendor untuk pelacakan internal; kabar ke pelanggan berasal dari tahap batch, bukan dari resi ini."
  >
    <InventoryListTable
      title="Resi lintas batch"
      :columns="columns"
      :rows="(data?.data ?? []).map(row => ({ ...row }))"
      :status="status"
      :meta="data?.meta"
      :resettable="dirty || !!supplier"
      @page="changePage"
      @retry="refresh()"
      @reset="reset(); supplier = undefined"
    >
      <template #filters>
        <RemoteSelect
          v-model="supplier"
          resource="suppliers"
          :choice="(row: { id: number, name: string }) => ({ value: row.id, label: row.name })"
          placeholder="Semua vendor"
          class="w-56"
        />
        <StatusSelect
          v-model="filters.status"
          :items="[{ label: 'Semua status', value: 'all' }, ...statuses.map(value => ({ label: statusMeta(value).label, value }))]"
        />
        <UInput
          v-model="filters.q"
          type="search"
          icon="i-lucide-search"
          maxlength="120"
          placeholder="Cari resi atau nomor batch"
          aria-label="Cari resi"
          class="w-full sm:w-64"
        />
      </template>
      <template #batch_number-cell="{ row }">
        <ULink
          :to="`/procurement/${row.original.batch_number}`"
          class="font-medium"
        >
          {{ row.original.batch_number }}
        </ULink>
      </template>
      <template #supplier_name-cell="{ row }">
        {{ row.original.supplier_name ?? '—' }}
      </template>
      <template #status-cell="{ row }">
        <StatusBadge :value="row.original.status" />
      </template>
      <template #eta_date-cell="{ row }">
        {{ row.original.eta_date ?? '—' }}
      </template>
    </InventoryListTable>
  </AdminPage>
</template>
