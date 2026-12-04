<script setup lang="ts">
import type { BatchList } from '~/composables/useProcurement'
import { batchStatuses } from '~/composables/useProcurement'

definePageMeta({ permission: 'procurement.batch.view' })
const { may } = useProcurement()
const route = useRoute()
const initialSource = ref(typeof route.query.source === 'string' ? route.query.source : '')
const creating = ref(!!initialSource.value && may('create'))
const { filters, params, changePage, reset, dirty } = useListFilters({ number: '', status: 'all' }, f => ({
  number: f.number.trim() || undefined, status: f.status === 'all' ? undefined : f.status
}))
const { data, status, refresh } = useFetch<BatchList>(batchApi, { ...inventoryFetch, query: params })
const rows = computed(() => (data.value?.data ?? []).map(b => ({ ...b, id: b.number })))
const right = { class: { th: 'text-right', td: 'text-right' } }
const columns = computed(() => [
  { accessorKey: 'number', header: 'Batch' },
  { id: 'source', header: 'Sumber' },
  { accessorKey: 'status', header: 'Status' },
  { accessorKey: 'stage', header: 'Tahap' },
  { id: 'units', header: 'Unit', meta: right },
  { accessorKey: 'eta_date', header: 'Estimasi tiba' },
  { id: 'actions', header: 'Aksi' }
])
async function saved() {
  creating.value = false
  reset()
  await refresh()
}
</script>

<template>
  <AdminPage
    title="Batch Pengadaan"
    description="Batch pengadaan adalah satu pembelian ke pemasok untuk memenuhi pesanan preorder atau request order yang sudah terbayar. Pantau tahapnya sampai barang diterima."
  >
    <template
      v-if="may('create')"
      #actions
    >
      <UButton
        icon="i-lucide-plus"
        label="Tambah Batch"
        @click="initialSource = ''; creating = true"
      />
    </template>
    <USlideover
      v-if="creating"
      :open="true"
      title="Buat batch pengadaan"
      :ui="{ content: 'sm:max-w-4xl' }"
      @update:open="open => { if (!open) creating = false }"
    >
      <template #body>
        <ProcurementCreate
          :source-number="initialSource"
          @cancel="creating = false"
          @saved="saved"
        />
      </template>
    </USlideover>
    <InventoryListTable
      title="Batch pengadaan"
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
          placeholder="Nomor batch lengkap"
          aria-label="Cari batch"
          class="w-full sm:w-72"
        />
        <StatusSelect
          v-model="filters.status"
          :items="[{ label: 'Semua status', value: 'all' }, ...Object.entries(batchStatuses).map(([value, label]) => ({ label, value }))]"
        />
      </template>
      <template #source-cell="{ row }">
        {{ row.original.campaign_number ?? row.original.request_number }}
      </template>
      <template #status-cell="{ row }">
        <StatusBadge :value="row.original.status" />
      </template>
      <template #stage-cell="{ row }">
        <StatusBadge :value="row.original.stage" />
      </template>
      <template #units-cell="{ row }">
        {{ (row.original.items ?? []).reduce((s, i) => s + i.received_qty, 0) }} / {{ (row.original.items ?? []).reduce((s, i) => s + i.qty, 0) }}
      </template>
      <template #eta_date-cell="{ row }">
        {{ row.original.eta_date ?? 'Belum ditetapkan' }}
      </template>
      <template #actions="{ item }">
        <AdminRowAction
          :to="`/procurement/${item.number}`"
          :label="`Lihat batch ${item.number}`"
          icon="i-lucide-eye"
        />
      </template>
    </InventoryListTable>
  </AdminPage>
</template>
