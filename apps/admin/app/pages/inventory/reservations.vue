<script setup lang="ts">
import type { TableColumn } from '@nuxt/ui'
import type { InventoryList } from '~/composables/useInventory'
import { reservationStatuses, statusMeta } from '~/utils/status'
import { formatNumber, formatSigned } from '~/utils/format'

definePageMeta({ permission: 'inventory.reservation.view' })
useHead({ title: 'Reservasi Stok · Snowego Admin' })
type Reservations = InventoryList<'/admin/stock-reservations'>
type Reservation = Reservations['data'][number]
type Detail = { data: Reservation & { events?: { id: number, type: string, on_hand_delta: number, reserved_delta: number, committed_delta: number, occurred_at: string }[] } }
const order = ref('')
const state = ref('all')
const before = ref('')
const statusOptions = [{ label: 'Semua status', value: 'all' }, ...Object.entries(reservationStatuses).map(([value, label]) => ({ label, value }))]
const { params, changePage } = useInventoryPaging(() => ({
  order: order.value.trim() || undefined, status: state.value === 'all' ? undefined : state.value,
  expires_before: before.value ? `${before.value}T00:00:00+07:00` : undefined
}))
const { data, status, refresh } = useFetch<Reservations>(`${inventoryApi}/stock-reservations`, { ...inventoryFetch, query: params })
const selected = ref<Reservation>()
const detailUrl = computed(() => selected.value ? `${inventoryApi}/stock-reservations/${selected.value.id}` : '')
const { data: detail, status: detailStatus, refresh: refreshDetail } = useFetch<Detail>(detailUrl, { ...inventoryFetch, immediate: false })
function openDetail(item: Reservation) {
  selected.value = item
  refreshDetail()
}
const timeline = computed(() => (detail.value?.data.events ?? []).map(event => ({
  title: statusMeta(event.type).label,
  description: [
    event.on_hand_delta ? `Fisik ${formatSigned(event.on_hand_delta)}` : '',
    event.reserved_delta ? `Ditahan ${formatSigned(event.reserved_delta)}` : '',
    event.committed_delta ? `Dialokasikan ${formatSigned(event.committed_delta)}` : ''
  ].filter(Boolean).join(' · '),
  date: inventoryTime(event.occurred_at),
  icon: 'i-lucide-arrow-left-right'
})))
const right = { class: { th: 'text-right', td: 'text-right' } }
const columns: TableColumn<Reservation>[] = [
  { id: 'product', header: 'Produk' },
  { accessorKey: 'sku', header: 'SKU' },
  { accessorKey: 'warehouse_name', header: 'Gudang' },
  { accessorKey: 'order_number', header: 'Pesanan' },
  { accessorKey: 'qty', header: 'Jumlah', meta: right },
  { id: 'status', header: 'Status' },
  { accessorKey: 'expires_at', header: 'Batas hold', cell: ({ row }) => inventoryTime(row.original.expires_at) },
  { id: 'actions', header: 'Aksi' }
]
</script>

<template>
  <AdminPage
    title="Reservasi Stok"
    description="Stok yang sedang ditahan untuk pesanan Ready Stock sampai pembeli membayar atau batas waktu habis. Bagian ini hanya untuk memantau; reservasi dibuat dan dilepas otomatis oleh sistem."
  >
    <InventoryListTable
      title="Reservasi stok"
      :columns="columns"
      :rows="data?.data ?? []"
      :status="status"
      :meta="data?.meta"
      @page="changePage"
      @retry="refresh()"
    >
      <template #filters>
        <UFormField label="Nomor pesanan">
          <UInput
            v-model="order"
            type="search"
            maxlength="40"
            placeholder="Nomor lengkap"
          />
        </UFormField>
        <UFormField
          label="Status"
          class="shrink-0"
        >
          <StatusSelect
            v-model="state"
            :items="statusOptions"
          />
        </UFormField>
        <UFormField
          label="Jatuh tempo sebelum (WIB)"
          hint="Batas waktu pembayaran sebelum stok dilepas kembali."
        >
          <UInput
            v-model="before"
            type="date"
          />
        </UFormField>
      </template>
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
      <template #order_number-cell="{ row }">
        <UButton
          :to="`/orders/${row.original.order_number}`"
          :label="row.original.order_number"
          variant="link"
          color="neutral"
          class="p-0"
        />
      </template>
      <template #qty-cell="{ row }">
        {{ formatNumber(row.original.qty) }}
      </template>
      <template #status="{ item }">
        <StatusBadge :value="item.status" />
      </template>
      <template #actions="{ item }">
        <AdminRowAction
          :label="`Lihat reservasi pesanan ${item.order_number}`"
          icon="i-lucide-eye"
          @click="openDetail(item)"
        />
      </template>
    </InventoryListTable>
    <USlideover
      :open="!!selected"
      :title="`Reservasi ${selected?.order_number ?? ''}`"
      description="Detail penahanan stok dan riwayat perubahannya."
      @update:open="!$event && (selected = undefined)"
    >
      <template #body>
        <div
          v-if="selected"
          class="space-y-6"
        >
          <DetailList
            :items="[
              { label: 'Produk', value: `${detail?.data.product_name ?? selected.product_name} — ${detail?.data.variant_name ?? selected.variant_name}` },
              { label: 'SKU', value: selected.sku },
              { label: 'Gudang', value: detail?.data.warehouse_name ?? selected.warehouse_name },
              { label: 'Pesanan', value: selected.order_number },
              { label: 'Ditahan', value: `${formatNumber(selected.qty)} unit` },
              { label: 'Dikirim', value: `${formatNumber(selected.shipped_qty)} unit` },
              { label: 'Dilepas', value: `${formatNumber(selected.released_qty)} unit` },
              { label: 'Batas hold', value: inventoryTime(selected.expires_at) }
            ]"
          />
          <StatusBadge :value="selected.status" />
          <div class="space-y-2">
            <h3 class="font-semibold text-highlighted">
              Riwayat reservasi
            </h3>
            <p
              v-if="detailStatus === 'pending'"
              class="text-sm text-muted"
              role="status"
            >
              Memuat riwayat…
            </p>
            <UTimeline
              v-else-if="timeline.length"
              :items="timeline"
            />
            <p
              v-else
              class="text-sm text-muted"
            >
              Belum ada perubahan tercatat.
            </p>
          </div>
        </div>
      </template>
    </USlideover>
  </AdminPage>
</template>
