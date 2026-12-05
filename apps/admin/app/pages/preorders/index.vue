<script setup lang="ts">
import type { paths } from '@snowego/api-types'
import { statusMeta } from '~/utils/status'
import { formatDateTime, formatRupiah } from '~/utils/format'

type Page = paths['/admin/preorder-campaigns']['get']['responses'][200]['content']['application/json']
type Row = Page['data'][number]
definePageMeta({ permission: 'preorders.campaign.view' })
const { can } = useAdminAuth()
const creating = ref(false)
const { filters, params, changePage, reset, dirty } = useListFilters({ q: '', status: 'all' }, f => ({
  status: f.status === 'all' ? undefined : f.status
}))
const { data, status, refresh } = useFetch<Page>(`${inventoryApi}/preorder-campaigns`, { ...inventoryFetch, query: params })
const rows = computed(() => (data.value?.data ?? [])
  .filter(row => !filters.q.trim() || row.name.toLowerCase().includes(filters.q.trim().toLowerCase()) || row.number.toLowerCase().includes(filters.q.trim().toLowerCase()))
  .map(row => ({ ...row, id: row.number })))
const total = (row: Row, key: 'reserved_qty' | 'confirmed_qty') => row.variants.reduce((sum, v) => sum + v[key], 0)
const right = { class: { th: 'text-right', td: 'text-right' } }
const columns = computed(() => [
  { accessorKey: 'number', header: 'Kampanye' },
  { id: 'window', header: 'Periode' },
  { accessorKey: 'payment_scheme', header: 'Pembayaran' },
  { id: 'price', header: 'Harga mulai', meta: right },
  { id: 'quota', header: 'Kuota', meta: right },
  { accessorKey: 'status', header: 'Status' },
  { id: 'actions', header: 'Aksi' }
])
</script>

<template>
  <AdminPage
    title="Kampanye Preorder"
    description="Preorder (PO) adalah penjualan barang yang belum tiba: pelanggan memesan dulu, staf lalu mengadakan barang lewat batch pengadaan."
  >
    <template
      v-if="can('preorders.campaign.manage') && can('preorders.campaign.create')"
      #actions
    >
      <UButton
        icon="i-lucide-plus"
        label="Buat kampanye"
        @click="creating = true"
      />
    </template>
    <InventoryListTable
      title="Kampanye"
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
          placeholder="Cari nama atau nomor kampanye"
          aria-label="Cari kampanye"
          maxlength="120"
          class="w-full sm:w-72"
        />
        <StatusSelect
          v-model="filters.status"
          :items="[{ label: 'Semua status', value: 'all' }, ...['DRAFT', 'SCHEDULED', 'OPEN', 'CLOSED', 'IN_PROCUREMENT', 'FULFILLING', 'COMPLETED', 'CANCELLED'].map(value => ({ value, label: statusMeta(value).label }))]"
        />
      </template>
      <template #number-cell="{ row }">
        <ULink
          :to="`/preorders/${row.original.number}`"
          class="font-medium"
        >
          {{ row.original.name }}
        </ULink>
        <p class="text-xs text-muted">
          {{ row.original.number }}
        </p>
      </template>
      <template #window-cell="{ row }">
        {{ formatDateTime(row.original.starts_at) }} → {{ formatDateTime(row.original.ends_at) }}
      </template>
      <template #payment_scheme-cell="{ row }">
        {{ { FULL_ONLY: 'Bayar penuh', DEPOSIT_ONLY: 'Wajib DP', FULL_OR_DEPOSIT: 'Penuh atau DP' }[row.original.payment_scheme] ?? row.original.payment_scheme }}
      </template>
      <template #price-cell="{ row }">
        {{ row.original.variants.length ? formatRupiah(Math.min(...row.original.variants.map(v => v.unit_amount))) : '—' }}
      </template>
      <template #quota-header>
        <span class="inline-flex items-center gap-1">
          Kuota
          <UTooltip text="Unit terkonfirmasi dibayar / unit masih ditahan / sisa kuota yang bisa dipesan.">
            <UIcon
              name="i-lucide-info"
              class="size-4 text-muted"
            />
          </UTooltip>
        </span>
      </template>
      <template #quota-cell="{ row }">
        {{ total(row.original, 'confirmed_qty') }} / {{ total(row.original, 'reserved_qty') }} / {{ row.original.variants.reduce((s, v) => s + v.available_qty, 0) }}
      </template>
      <template #status-cell="{ row }">
        <StatusBadge :value="row.original.status" />
      </template>
      <template #actions="{ item }">
        <AdminRowAction
          :to="`/preorders/${item.number}`"
          :label="`Lihat kampanye ${item.name}`"
          icon="i-lucide-eye"
        />
        <AdminRowAction
          v-if="['DRAFT', 'SCHEDULED'].includes(item.status) && can('preorders.campaign.manage') && can('preorders.campaign.update')"
          :to="{ path: `/preorders/${item.number}`, query: { edit: '1' } }"
          :label="`Ubah kampanye ${item.name}`"
          icon="i-lucide-pencil"
        />
      </template>
    </InventoryListTable>
    <USlideover
      v-if="creating"
      :open="true"
      title="Buat kampanye preorder"
      :ui="{ content: 'sm:max-w-3xl' }"
      description="Jadwalkan periode pesan, harga, dan kuota varian sebelum kampanye dibuka ke pelanggan."
      @update:open="open => { if (!open) creating = false }"
    >
      <template #body>
        <PreorderCampaignForm
          @cancel="creating = false"
          @saved="creating = false; refresh()"
        />
      </template>
    </USlideover>
  </AdminPage>
</template>
