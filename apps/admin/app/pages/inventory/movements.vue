<script setup lang="ts">
import type { TableColumn } from '@nuxt/ui'
import type { paths } from '@snowego/api-types'
import { movementLabels, type InventoryList } from '~/composables/useInventory'
import { statusMeta } from '~/utils/status'
import { formatSigned } from '~/utils/format'
import { reasonLabel } from '~/utils/labels'

definePageMeta({ permission: 'inventory.movement.view', key: route => route.fullPath })
useHead({ title: 'Mutasi Stok · Snowego Admin' })
type Ledger = InventoryList<'/admin/stock-movements'>
type Movement = Ledger['data'][number]
type Query = NonNullable<paths['/admin/stock-movements']['get']['parameters']['query']>
const route = useRoute()
const initial = Number(route.query.level)
const level = ref(Number.isInteger(initial) && initial > 0 && initial <= 2147483647 ? String(initial) : '')
const search = ref('')
const type = ref<NonNullable<Query['type']> | 'all'>('all')
const from = ref('')
const to = ref('')
const pages = ref<string[]>([])
const filters = ref<Query>({ level_id: Number(level.value) || undefined })
const query = computed(() => ({ ...filters.value, cursor: pages.value.at(-1) }))
const { data, status, refresh } = useFetch<Ledger>(`${inventoryApi}/stock-movements`, { ...inventoryFetch, query })
function apply() {
  pages.value = []
  filters.value = {
    level_id: Number(level.value) || undefined,
    q: search.value.trim() || undefined, type: type.value === 'all' ? undefined : type.value,
    from: from.value ? `${from.value}T00:00:00+07:00` : undefined,
    to: to.value ? `${to.value}T23:59:59.999999+07:00` : undefined
  }
}
function next() {
  if (status.value === 'success' && data.value?.meta.next_cursor) pages.value.push(data.value.meta.next_cursor)
}
function deltaClass(value: number) {
  return value > 0 ? 'text-success' : value < 0 ? 'text-error' : 'text-muted'
}
const right = { class: { th: 'text-right', td: 'text-right' } }
const columns: TableColumn<Movement>[] = [
  { accessorKey: 'occurred_at', header: 'Waktu', cell: ({ row }) => inventoryTime(row.original.occurred_at) },
  { id: 'product', header: 'Produk' },
  { accessorKey: 'sku', header: 'SKU' },
  { accessorKey: 'warehouse_name', header: 'Gudang' },
  { accessorKey: 'type', header: 'Jenis' },
  { id: 'on_hand_delta', header: 'Fisik', meta: right },
  { id: 'reserved_delta', header: 'Ditahan', meta: right },
  { id: 'committed_delta', header: 'Dialokasikan', meta: right },
  { id: 'reason', header: 'Alasan' },
  { id: 'reference', header: 'Referensi' }
]
</script>

<template>
  <AdminPage
    title="Mutasi Stok"
    description="Riwayat semua perubahan stok, dari yang terbaru: barang masuk, penahanan untuk pesanan, dan pengiriman. Catatan di sini permanen dan tidak bisa diubah."
  >
    <InventoryListTable
      title="Riwayat mutasi"
      :rows="data?.data ?? []"
      :columns="columns"
      :status="status"
      @retry="refresh()"
    >
      <template #filters>
        <form
          class="flex flex-wrap items-end gap-2"
          @submit.prevent="apply"
        >
          <UFormField
            v-if="level"
            label="Saldo terpilih"
          >
            <UButton
              label="Lihat semua saldo"
              icon="i-lucide-x"
              variant="outline"
              color="neutral"
              @click="level = ''; apply()"
            />
          </UFormField>
          <UFormField label="Cari">
            <UInput
              v-model="search"
              type="search"
              icon="i-lucide-search"
              placeholder="SKU atau nama produk"
              maxlength="120"
            />
          </UFormField>
          <UFormField
            label="Jenis"
            class="shrink-0"
          >
            <StatusSelect
              v-model="type"
              :items="[{ label: 'Semua jenis', value: 'all' }, ...Object.keys(movementLabels).map(value => ({ value, label: statusMeta(value).label }))]"
            />
          </UFormField>
          <UFormField label="Dari (WIB)">
            <UInput
              v-model="from"
              type="date"
              :max="to || undefined"
            />
          </UFormField>
          <UFormField label="Sampai (WIB)">
            <UInput
              v-model="to"
              type="date"
              :min="from || undefined"
            />
          </UFormField>
          <UButton
            type="submit"
            label="Terapkan"
            variant="outline"
          />
        </form>
      </template>
      <template #reserved_delta-header>
        <span class="inline-flex items-center gap-1">
          Ditahan
          <UTooltip text="Unit yang sedang ditahan untuk pesanan yang belum dibayar.">
            <UIcon
              name="i-lucide-info"
              class="size-4 text-muted"
            />
          </UTooltip>
        </span>
      </template>
      <template #committed_delta-header>
        <span class="inline-flex items-center gap-1">
          Dialokasikan
          <UTooltip text="Unit yang sudah diikat ke pesanan lunas dan menunggu pengiriman.">
            <UIcon
              name="i-lucide-info"
              class="size-4 text-muted"
            />
          </UTooltip>
        </span>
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
      <template #on_hand_delta-cell="{ row }">
        <span :class="deltaClass(row.original.on_hand_delta)">{{ formatSigned(row.original.on_hand_delta) }}</span>
      </template>
      <template #reserved_delta-cell="{ row }">
        <span :class="deltaClass(row.original.reserved_delta)">{{ formatSigned(row.original.reserved_delta) }}</span>
      </template>
      <template #committed_delta-cell="{ row }">
        <span :class="deltaClass(row.original.committed_delta)">{{ formatSigned(row.original.committed_delta) }}</span>
      </template>
      <template #reason-cell="{ row }">
        {{ reasonLabel(row.original.reason_code, 'inventory') }}
      </template>
      <template #reference-cell="{ row }">
        <UButton
          v-if="row.original.order_number"
          :to="`/orders/${row.original.order_number}`"
          :label="row.original.order_number"
          variant="link"
          color="neutral"
          class="p-0"
        />
        <span v-else>—</span>
      </template>
      <template #cursor>
        <template v-if="data?.data.length || pages.length">
          <UButton
            label="Sebelumnya"
            icon="i-lucide-chevron-left"
            variant="outline"
            color="neutral"
            :disabled="!pages.length"
            @click="pages.pop()"
          />
          <span class="text-sm text-muted">Halaman {{ pages.length + 1 }}</span>
          <UButton
            label="Berikutnya"
            trailing-icon="i-lucide-chevron-right"
            variant="outline"
            color="neutral"
            :disabled="!data?.meta.next_cursor"
            @click="next"
          />
        </template>
      </template>
    </InventoryListTable>
  </AdminPage>
</template>
