<script setup lang="ts">
import type { paths } from '@snowego/api-types'
import { statusMeta } from '~/utils/status'

type Page = paths['/admin/returns']['get']['responses'][200]['content']['application/json']
definePageMeta({ permission: 'returns.return.view' })
const { can } = useAdminAuth()
const creating = ref(false)
const statuses = [{ label: 'Semua status', value: 'all' }, ...['REQUESTED', 'UNDER_REVIEW', 'APPROVED', 'AWAITING_SHIPMENT', 'IN_TRANSIT', 'RECEIVED', 'INSPECTING', 'ACCEPTED', 'INSPECTION_FAILED', 'RESOLVED', 'REJECTED', 'CANCELLED'].map(value => ({ label: statusMeta(value).label, value }))]
const { filters, params, changePage, reset, dirty } = useListFilters({ status: 'all' }, f => ({
  status: f.status === 'all' ? undefined : f.status
}))
const { data, status, refresh } = useFetch<Page>('/api/v1/admin/returns', { ...inventoryFetch, query: params })
const columns = [{ accessorKey: 'number', header: 'Nomor' }, { accessorKey: 'order_number', header: 'Pesanan' }, { accessorKey: 'status', header: 'Status' }, { id: 'actions', header: 'Aksi' }]
</script>

<template>
  <AdminPage
    title="Retur"
    description="Kelola pengajuan retur pelanggan dari peninjauan, instruksi pengiriman kembali, inspeksi fisik, hingga resolusi (ganti barang, perbaikan, atau refund)."
  >
    <template #actions>
      <UButton
        v-if="can('returns.return.create')"
        label="Ajukan retur"
        icon="i-lucide-plus"
        @click="creating = true"
      />
    </template>
    <USlideover
      v-if="creating && can('returns.return.create')"
      v-model:open="creating"
      title="Ajukan retur baru"
    >
      <template #body>
        <CaseCreate
          mode="return"
          @close="creating = false"
          @saved="creating = false; changePage(1); refresh()"
        />
      </template>
    </USlideover>
    <InventoryListTable
      title="Antrean retur"
      :columns="columns"
      :rows="(data?.data ?? []).map(row => ({ ...row, id: row.number }))"
      :status="status"
      :meta="data?.meta"
      :resettable="dirty"
      @page="changePage"
      @retry="refresh()"
      @reset="reset"
    >
      <template #filters>
        <StatusSelect
          v-model="filters.status"
          :items="statuses"
        />
      </template>
      <template #number-cell="{ row }">
        <ULink
          :to="`/returns/${row.original.number}`"
          class="font-medium"
        >
          {{ row.original.number }}
        </ULink>
      </template>
      <template #order_number-cell="{ row }">
        <ULink :to="`/orders/${row.original.order_number}`">
          {{ row.original.order_number }}
        </ULink>
      </template>
      <template #status-cell="{ row }">
        <StatusBadge :value="row.original.status" />
      </template>
      <template #actions="{ item }">
        <AdminRowAction
          :to="`/returns/${item.number}`"
          :label="`Lihat retur ${item.number}`"
          icon="i-lucide-eye"
        />
      </template>
    </InventoryListTable>
  </AdminPage>
</template>
