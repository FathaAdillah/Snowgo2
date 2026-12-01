<script setup lang="ts">
import type { paths } from '@snowego/api-types'
import { statusMeta } from '~/utils/status'

type Page = paths['/admin/refunds']['get']['responses'][200]['content']['application/json']
definePageMeta({ permission: 'refunds.refund.view' })
const { can } = useAdminAuth()
const creating = ref(false)
const statuses = [{ label: 'Semua status', value: 'all' }, ...['REQUESTED', 'UNDER_REVIEW', 'APPROVED', 'PROCESSING', 'FAILED', 'COMPLETED', 'CANCELLED', 'REJECTED'].map(value => ({ label: statusMeta(value).label, value }))]
const filter = ref('all')
const { params, changePage } = useInventoryPaging(() => ({ status: filter.value === 'all' ? undefined : filter.value }))
const { data, status, refresh } = useFetch<Page>('/api/v1/admin/refunds', { ...inventoryFetch, query: params })
const columns = [{ accessorKey: 'number', header: 'Nomor' }, { accessorKey: 'order_number', header: 'Pesanan' }, { accessorKey: 'status', header: 'Status' }, { id: 'actions', header: 'Aksi' }]
</script>

<template>
  <section class="space-y-5">
    <header class="flex justify-between">
      <h1 class="text-2xl font-bold">
        Refund
      </h1>
      <UButton
        v-if="can('refunds.refund.create') && !creating"
        label="Ajukan Refund"
        @click="creating = true"
      />
    </header>
    <RefundShortages
      v-if="can('refunds.shortage.review')"
      @decided="refresh()"
    />
    <CaseCreate
      v-if="creating && can('refunds.refund.create')"
      mode="refund"
      @close="creating = false"
      @saved="creating = false; changePage(1); refresh()"
    />
    <InventoryListTable
      title="Antrean Refund"
      :columns="columns"
      :rows="(data?.data ?? []).map(row => ({ ...row, id: row.number }))"
      :status="status"
      :meta="data?.meta"
      @page="changePage"
      @retry="refresh()"
    >
      <template #filters>
        <UFormField
          label="Status"
          class="shrink-0"
        >
          <StatusSelect
            v-model="filter"
            :items="statuses"
          />
        </UFormField>
      </template>
      <template #actions="{ item }">
        <AdminRowAction
          :to="`/finance/refunds/${item.number}`"
          :label="`Lihat refund ${item.number}`"
          icon="i-lucide-eye"
        />
      </template>
    </InventoryListTable>
  </section>
</template>
