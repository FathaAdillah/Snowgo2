<script setup lang="ts">
import type { paths } from '@snowego/api-types'
import type { InventoryAction } from '~/composables/useInventory'
import type { RemoteChoice } from '~/utils/labels'
import { statusMeta } from '~/utils/status'
import { formatDateTime, formatRupiah, localInputToIso } from '~/utils/format'

type Page = paths['/admin/shipments']['get']['responses'][200]['content']['application/json']
type Package = Page['data'][number]
type OrderRow = paths['/admin/orders']['get']['responses'][200]['content']['application/json']['data'][number]
type OrderItem = OrderRow['items'][number]
type RateOption = paths['/admin/shipment-rate-options']['get']['responses'][200]['content']['application/json']['data'][number]
type WarehouseRow = { id: number, code: string, name: string }

const { trackingView = false } = defineProps<{ trackingView?: boolean }>()
const { can, csrf } = useAdminAuth()
const toast = useToast()
const allowed = (action: string) => can('shipping.shipment.manage') && can(`shipping.shipment.${action}`)

const { filters, params, changePage, reset, dirty } = useListFilters({ status: trackingView ? 'FAILED' : 'all' }, f => ({
  status: f.status === 'all' ? undefined : f.status
}))
const { data, status, refresh } = useFetch<Page>(`${inventoryApi}/shipments`, { ...inventoryFetch, query: params })
const rows = computed(() => (data.value?.data ?? []).map(s => ({ ...s, id: s.number })))
const right = { class: { th: 'text-right', td: 'text-right' } }
const columns = computed(() => [
  { accessorKey: 'number', header: 'Paket' },
  { id: 'order', header: 'Pesanan' },
  { accessorKey: 'customer_name', header: 'Pelanggan' },
  { id: 'courier', header: 'Kurir & layanan' },
  { accessorKey: 'packing_status', header: 'Packing' },
  { accessorKey: 'status', header: 'Status' },
  { accessorKey: 'tracking_number', header: 'Resi' },
  { id: 'shipped_at', header: 'Dikirim', meta: right },
  { id: 'actions', header: 'Aksi' }
])

// --- Perencanaan paket (slideover): staf memilih pesanan, gudang, dan layanan dengan nama — tanpa mengetik ID.
const planning = ref(false)
const order = ref<RemoteChoice>()
const orderRows = ref<OrderRow>()
const orderLoading = ref(false)
const orderProblem = ref('')
const orderChoice = (row: OrderRow): RemoteChoice => ({
  value: row.number,
  label: row.number,
  description: `${statusMeta(row.method).label} · ${statusMeta(row.fulfillment_status).label}`
})
const warehouse = ref<RemoteChoice>()
const warehouseChoice = (w: WarehouseRow): RemoteChoice => ({ value: w.id, label: `${w.code} — ${w.name}` })
const weight = ref<number>()
const lines = ref<{ order_item_id: string, qty: number, max: number, label: string }[]>([])
const checkoutService = ref('')
const isRts = computed(() => orderRows.value?.method === 'READY_TO_SHIP')
watch(order, async (next) => {
  orderRows.value = undefined
  lines.value = []
  checkoutService.value = ''
  rates.value = []
  chosenRate.value = undefined
  rateProblem.value = ''
  if (!next) return
  orderLoading.value = true
  orderProblem.value = ''
  try {
    const detail = await $fetch<{ data: OrderRow }>(`${inventoryApi}/orders/${encodeURIComponent(String(next.value))}`)
    orderRows.value = detail.data
    checkoutService.value = detail.data.checkout_shipping?.service_code ?? ''
    lines.value = detail.data.items
      .map((item: OrderItem) => {
        const max = Math.max(0, Math.min(item.qty - item.cancelled_qty, detail.data.method === 'READY_TO_SHIP' ? item.qty : item.received_qty) - item.shipped_qty)
        return { order_item_id: String(item.id), qty: max, max, label: `${item.name}${item.variant ? ` · ${item.variant}` : ''}` }
      })
      .filter(line => line.max > 0 && line.order_item_id !== 'null')
    if (!lines.value.length) orderProblem.value = 'Semua item pesanan ini sudah masuk paket.'
  } catch (error) {
    orderProblem.value = authErrorMessage(error)
  } finally {
    orderLoading.value = false
  }
})
const rates = ref<RateOption[]>([])
const chosenRate = ref<RateOption>()
const rateProblem = ref('')
const loadingRates = ref(false)
watch([warehouse, weight], () => {
  rates.value = []
  chosenRate.value = undefined
})
async function lookupRates() {
  if (!order.value || !warehouse.value || !weight.value) return
  const query = { order_number: String(order.value.value), warehouse_id: Number(warehouse.value.value), measured_weight_g: weight.value }
  loadingRates.value = true
  rates.value = []
  rateProblem.value = ''
  try {
    const result = await $fetch<{ data: RateOption[] }>(`${inventoryApi}/shipment-rate-options`, { query })
    if (order.value?.value === query.order_number) rates.value = result.data
  } catch (error) {
    rateProblem.value = authErrorMessage(error)
  } finally {
    loadingRates.value = false
  }
}
const planValid = computed(() => Boolean(order.value && warehouse.value && lines.value.length
  && lines.value.every(line => line.qty >= 1 && line.qty <= line.max)
  && (isRts.value ? checkoutService.value : chosenRate.value)))
const action = ref<InventoryAction>()
function plan() {
  if (!order.value || !warehouse.value) return
  action.value = {
    url: `${inventoryApi}/shipments`,
    method: 'POST',
    body: {
      order_number: String(order.value.value),
      warehouse_id: Number(warehouse.value.value),
      service_code: isRts.value ? checkoutService.value : chosenRate.value?.service_code,
      ...(chosenRate.value ? { service_id: chosenRate.value.service_id, rate_key: chosenRate.value.rate_key } : {}),
      ...(weight.value ? { measured_weight_g: weight.value } : {}),
      items: lines.value.filter(line => line.qty > 0).map(line => ({ order_item_id: line.order_item_id, qty: line.qty }))
    },
    label: `Buat paket untuk pesanan ${order.value.value}`
  }
}
async function planSaved() {
  action.value = undefined
  planning.value = false
  order.value = warehouse.value = undefined
  orderRows.value = undefined
  lines.value = []
  await refresh()
}

// --- Detail paket (slideover)
const selected = ref<Package>()
const tracking = ref('')
const nextStatus = ref('IN_TRANSIT')
const eventTime = ref('')
const eventNote = ref('')
const reason = ref('')
const quote = ref('')
const pickupDate = ref('')
const pickupTime = ref('09:00')
const pickupVehicle = ref<'Motor' | 'Mobil' | 'Truk'>('Motor')
const pickupSelection = ref<string[]>([])
const trackingOptions: Record<string, string[]> = {
  PICKED_UP: ['IN_TRANSIT', 'OUT_FOR_DELIVERY', 'DELIVERED', 'FAILED', 'RETURNED'],
  IN_TRANSIT: ['OUT_FOR_DELIVERY', 'DELIVERED', 'FAILED', 'RETURNED'],
  OUT_FOR_DELIVERY: ['DELIVERED', 'FAILED', 'RETURNED'],
  FAILED: ['IN_TRANSIT', 'OUT_FOR_DELIVERY', 'DELIVERED', 'RETURNED']
}
const stages: Record<string, { next: string, label: string }> = {
  PENDING: { next: 'PACK_START', label: 'Mulai packing' },
  PACKING: { next: 'PACK_FINISH', label: 'Packing selesai' },
  PACKED: { next: 'READY_FOR_DISPATCH', label: 'Siap dikirim' }
}
const timelineItems = computed(() => (selected.value?.tracking ?? []).map(event => ({
  title: statusMeta(event.status).label,
  date: formatDateTime(event.occurred_at),
  icon: 'i-lucide-circle-dot'
})))
function select(row: Package) {
  selected.value = row
  nextStatus.value = trackingOptions[row.status]?.[0] ?? ''
  eventNote.value = eventTime.value = ''
  reason.value = quote.value = ''
  tracking.value = row.provider_awb ?? ''
}
// Refresh the local history, not the external courier, while its tracking panel is open.
watch(() => selected.value?.number, (number, _, cleanup) => {
  if (!number || selected.value?.provider !== 'KOMERCE') return
  let active = true
  let busy = false
  const update = async () => {
    if (busy || document.hidden) return
    busy = true
    try {
      const { data: latest } = await $fetch<{ data: Package }>(`${inventoryApi}/shipments/${encodeURIComponent(number)}`, inventoryFetch)
      if (active && selected.value?.number === number) selected.value = latest
    } catch {
      // Keep the last known timeline; the next tick retries the read.
    } finally {
      busy = false
    }
  }
  void update()
  const timer = setInterval(update, 60000)
  cleanup(() => {
    active = false
    clearInterval(timer)
  })
})
const route = useRoute()
watch(() => route.query.shipment, async (number, _, cleanup) => {
  if (typeof number !== 'string' || !number) return
  let current = true
  cleanup(() => {
    current = false
  })
  try {
    const response = await $fetch<{ data: Package }>(`${inventoryApi}/shipments/${encodeURIComponent(number)}`, inventoryFetch)
    if (current) select(response.data)
  } catch {
    if (current) toast.add({ title: 'Paket tidak dapat dibuka. Periksa nomor paket dan izin akses.', color: 'error' })
  }
}, { immediate: true })
function ask(path: string, body: Record<string, unknown>, label: string) {
  action.value = { url: `${inventoryApi}/${path}`, body, method: 'POST', label }
}
function retryUncertainOrder() {
  if (selected.value && window.confirm('Sudah memeriksa dashboard Komerce dan memastikan order belum dibuat?')) {
    ask(`shipments/${selected.value.number}/komerce-orders`, { acknowledge_uncertain: true }, `Coba ulang order ${selected.value.number}`)
  }
}
async function showQuote(row: Package) {
  try {
    const result = await $fetch<{ data: { id: string, amount: number }[] }>(`${inventoryApi}/shipping-quotes`, { method: 'POST', body: { order_number: row.order_number, shipment_number: row.number }, headers: { 'X-XSRF-TOKEN': await csrf(), 'Idempotency-Key': crypto.randomUUID() } })
    if (selected.value?.number === row.number && result.data[0]) quote.value = `ID quote: ${result.data[0].id} · ${formatRupiah(result.data[0].amount)} (untuk proposal di Commerce → Invoice)`
  } catch (error) { if (selected.value?.number === row.number) quote.value = authErrorMessage(error) }
}
async function printLabel(row: Package) {
  try {
    const response = await fetch(`${inventoryApi}/shipment-labels?numbers[]=${encodeURIComponent(row.number)}&page=page_1`, { credentials: 'include' })
    if (!response.ok) throw new Error('Label tidak dapat diunduh.')
    const url = URL.createObjectURL(await response.blob())
    window.open(url, '_blank', 'noopener')
    window.setTimeout(() => URL.revokeObjectURL(url), 60_000)
  } catch (error) {
    toast.add({ title: authErrorMessage(error), color: 'error' })
  }
}
async function saved() {
  if (action.value?.url.includes('/komerce-pickups')) pickupSelection.value = []
  selected.value = action.value = undefined
  await refresh()
}
</script>

<template>
  <AdminPage
    :title="trackingView ? 'Tracking pengiriman' : 'Paket & Dispatch'"
    :description="trackingView
      ? 'Pantau posisi paket yang sudah diserahkan ke kurir. Antrean dibuka dari pengiriman gagal agar bisa segera ditindaklanjuti.'
      : 'Rencanakan paket dari pesanan yang sudah dikonfirmasi, packing, lalu dispatch — yaitu mencatat nomor resi saat paket diserahkan ke kurir.'"
  >
    <template
      v-if="!trackingView && allowed('create')"
      #actions
    >
      <UButton
        icon="i-lucide-package-plus"
        label="Rencanakan paket"
        @click="planning = true"
      />
    </template>
    <ShippingBalanceCard v-if="!trackingView" />
    <UCard v-if="!trackingView && can('shipping.pickup.create') && pickupSelection.length">
      <h2 class="mb-3 font-semibold">
        Pickup Komerce · {{ pickupSelection.length }} paket
      </h2>
      <p class="mb-3 text-sm text-muted">
        Pickup adalah permintaan agar kurir menjemput paket ke gudang pada jadwal yang dipilih.
      </p>
      <div class="flex flex-wrap items-end gap-3">
        <UFormField label="Tanggal pickup">
          <UInput
            v-model="pickupDate"
            type="date"
          />
        </UFormField>
        <UFormField label="Jam pickup">
          <UInput
            v-model="pickupTime"
            type="time"
          />
        </UFormField>
        <UFormField label="Kendaraan">
          <USelect
            v-model="pickupVehicle"
            :items="['Motor', 'Mobil', 'Truk']"
          />
        </UFormField>
        <UButton
          label="Minta pickup"
          :disabled="!pickupDate"
          @click="ask('komerce-pickups', { shipment_numbers: pickupSelection, pickup_date: pickupDate, pickup_time: pickupTime, pickup_vehicle: pickupVehicle }, `Pickup ${pickupSelection.length} paket pada ${pickupDate}`)"
        />
      </div>
    </UCard>
    <InventoryListTable
      title="Paket"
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
        <StatusSelect
          v-model="filters.status"
          :items="[{ label: 'Semua status', value: 'all' }, ...['PENDING', 'PICKED_UP', 'IN_TRANSIT', 'OUT_FOR_DELIVERY', 'FAILED', 'DELIVERED', 'RETURNED', 'CANCELLED'].map(value => ({ value, label: statusMeta(value).label }))]"
        />
      </template>
      <template #packing_status-header>
        <span class="inline-flex items-center gap-1">
          Packing
          <UTooltip text="Tahap penyiapan barang di gudang sebelum paket diserahkan ke kurir.">
            <UIcon
              name="i-lucide-info"
              class="size-4 text-muted"
            />
          </UTooltip>
        </span>
      </template>
      <template #order-cell="{ row }">
        <ULink
          :to="`/orders/${row.original.order_number}`"
          class="font-medium"
        >
          {{ row.original.order_number }}
        </ULink>
      </template>
      <template #courier-cell="{ row }">
        {{ row.original.carrier_label }} · {{ row.original.service_code }}
      </template>
      <template #tracking_number-cell="{ row }">
        {{ row.original.tracking_number ?? '—' }}
      </template>
      <template #shipped_at-cell="{ row }">
        {{ formatDateTime(row.original.shipped_at) }}
      </template>
      <template #actions="{ item }">
        <UCheckbox
          v-if="!trackingView && item.provider === 'KOMERCE' && item.provider_order_state === 'CREATED' && can('shipping.pickup.create')"
          :model-value="pickupSelection.includes(item.number)"
          :aria-label="`Pilih ${item.number} untuk pickup Komerce`"
          @update:model-value="checked => pickupSelection = checked ? [...new Set([...pickupSelection, item.number])] : pickupSelection.filter(number => number !== item.number)"
        />
        <AdminRowAction
          :label="`Lihat paket ${item.number}`"
          icon="i-lucide-eye"
          @click="select(item)"
        />
      </template>
    </InventoryListTable>

    <USlideover
      v-if="planning"
      :open="true"
      title="Rencanakan paket"
      description="Pilih pesanan yang sudah dikonfirmasi, gudang pengirim, dan layanan kurir. Sistem menghitung ongkir dan menjaga jumlah item agar tidak melebihi sisa pesanan."
      @update:open="open => { if (!open) planning = false }"
    >
      <template #body>
        <div class="space-y-4">
          <UFormField
            label="Pesanan"
            required
            hint="Hanya pesanan berstatus dikonfirmasi yang bisa dipaketkan."
          >
            <RemoteSelect
              v-model="order"
              resource="orders"
              :query="{ status: 'CONFIRMED' }"
              :choice="orderChoice"
              placeholder="Cari nomor pesanan"
            />
          </UFormField>
          <UAlert
            v-if="orderProblem"
            color="warning"
            variant="subtle"
            :title="orderProblem"
          />
          <p
            v-if="orderLoading"
            role="status"
            class="text-sm text-muted"
          >
            Memuat item pesanan…
          </p>
          <template v-if="orderRows">
            <UFormField
              label="Gudang pengirim"
              required
            >
              <RemoteSelect
                v-model="warehouse"
                resource="warehouses"
                :query="{ active: '1' }"
                :choice="warehouseChoice"
                placeholder="Pilih gudang"
              />
            </UFormField>
            <UFormField
              v-if="!isRts"
              label="Berat terukur (gram)"
              required
              hint="Pesanan preorder/request order memakai berat timbangan aktual untuk hitung ongkir."
            >
              <UInput
                v-model="weight"
                type="number"
                min="1"
                class="w-full"
              />
            </UFormField>
            <UFormField
              v-if="isRts"
              label="Layanan kurir"
              hint="Layanan mengikuti pilihan pelanggan saat checkout dan tidak bisa diubah."
            >
              <UInput
                :model-value="`${orderRows.checkout_shipping?.carrier_label ?? ''} · ${checkoutService}`"
                disabled
                class="w-full"
              />
            </UFormField>
            <div
              v-else-if="can('shipping.rate.view') && can('shipping.quote.create')"
              class="space-y-2"
            >
              <UButton
                label="Cek layanan & ongkir"
                variant="outline"
                :disabled="!warehouse || !weight"
                :loading="loadingRates"
                @click="lookupRates"
              />
              <UAlert
                v-if="rateProblem"
                color="error"
                :title="rateProblem"
              />
              <UButton
                v-for="rate in rates"
                :key="`${rate.service_id}:${rate.rate_key}`"
                block
                :variant="chosenRate === rate ? 'soft' : 'outline'"
                :color="chosenRate === rate ? 'primary' : 'neutral'"
                :label="`${rate.carrier_label} · ${rate.service_code} · ${formatRupiah(rate.amount)} (RajaOngkir)`"
                @click="chosenRate = rate"
              />
            </div>
            <fieldset class="space-y-2">
              <legend class="text-sm font-medium">
                Item yang dipaketkan
              </legend>
              <div
                v-for="(line, i) in lines"
                :key="line.order_item_id"
                class="flex items-center gap-3"
              >
                <span class="min-w-0 flex-1 truncate text-sm">{{ line.label }}</span>
                <UFormField :label="`Jumlah (maks ${line.max})`">
                  <UInput
                    v-model="lines[i]!.qty"
                    type="number"
                    :min="0"
                    :max="line.max"
                    class="w-28"
                  />
                </UFormField>
              </div>
            </fieldset>
            <div class="flex justify-end gap-2">
              <UButton
                label="Batal"
                variant="outline"
                color="neutral"
                @click="planning = false"
              />
              <UButton
                label="Tinjau paket"
                :disabled="!planValid"
                @click="plan"
              />
            </div>
          </template>
        </div>
      </template>
    </USlideover>

    <USlideover
      v-if="selected"
      :open="true"
      :title="selected ? `Paket ${selected.number}` : ''"
      :description="selected ? `${selected.order_number} · ${selected.carrier_label} ${selected.service_code}` : ''"
      @update:open="open => { if (!open) selected = undefined }"
    >
      <template
        v-if="selected"
        #body
      >
        <div class="space-y-5">
          <div>
            <h3 class="mb-2 text-sm font-semibold">
              Isi paket
            </h3>
            <p
              v-for="line in selected.items"
              :key="line.id"
              class="text-sm"
            >
              {{ line.name }} · {{ line.qty }} unit
            </p>
          </div>
          <div
            v-if="selected.status === 'PENDING'"
            class="space-y-3"
          >
            <UBadge
              v-if="selected.provider_order_state === 'UNCERTAIN'"
              color="warning"
              variant="soft"
            >
              Status order Komerce belum pasti
            </UBadge>
            <StatusBadge
              v-else-if="selected.provider === 'KOMERCE'"
              :value="selected.provider_order_state"
            />
            <div class="flex flex-wrap gap-2">
              <UButton
                v-if="selected.provider === 'KOMERCE' && can('shipping.awb.create') && ['NONE', 'FAILED'].includes(selected.provider_order_state)"
                label="Buat AWB Komerce"
                :disabled="selected.packing_status !== 'READY_FOR_DISPATCH'"
                @click="ask(`shipments/${selected.number}/komerce-orders`, {}, `Buat AWB ${selected.number}`)"
              />
              <UButton
                v-if="selected.provider === 'KOMERCE' && selected.provider_order_state === 'UNCERTAIN' && can('shipping.awb.create')"
                label="Coba ulang setelah pemeriksaan"
                :disabled="selected.packing_status !== 'READY_FOR_DISPATCH'"
                @click="retryUncertainOrder"
              />
              <UButton
                v-if="selected.provider === 'KOMERCE' && selected.provider_order_no && can('shipping.label.print')"
                label="Cetak label"
                variant="outline"
                @click="printLabel(selected)"
              />
              <UButton
                v-if="can('orders.packing.manage') && stages[selected.packing_status]"
                :label="stages[selected.packing_status]!.label"
                @click="ask(`orders/${selected.order_number}/packing-events`, { action: stages[selected.packing_status]!.next, shipment_number: selected.number }, `Ubah packing ${selected.number}`)"
              />
              <UButton
                v-if="can('shipping.rate.view') && can('shipping.quote.create') && selected.method !== 'READY_TO_SHIP' && selected.shipping_amount > 0"
                label="Quote ongkir PO/RO"
                variant="outline"
                @click="showQuote(selected)"
              />
            </div>
            <p
              v-if="selected.provider === 'KOMERCE' && !selected.provider_order_no && selected.packing_status !== 'READY_FOR_DISPATCH'"
              class="text-sm text-muted"
            >
              Selesaikan packing, lalu tandai Siap dikirim untuk membuat AWB.
            </p>
            <p
              v-if="selected.provider === 'KOMERCE' && !selected.provider_order_no && selected.packing_status === 'READY_FOR_DISPATCH'"
              class="text-sm text-muted"
            >
              AWB memerlukan tarif provider yang valid, pemetaan wilayah asal dan tujuan, serta telepon dan email pengirim di master gudang.
              <NuxtLink
                v-if="can('inventory.warehouse.view')"
                to="/inventory/warehouses"
                class="text-primary underline"
              >Periksa gudang pengirim</NuxtLink>.
            </p>
            <p
              v-if="quote"
              class="text-sm text-muted"
            >
              {{ quote }}
            </p>
            <div
              v-if="allowed('dispatch') && selected.packing_status === 'READY_FOR_DISPATCH'"
              class="space-y-2"
            >
              <UFormField
                label="Nomor resi"
                hint="Dispatch: paket dicatat keluar gudang dan diserahkan ke kurir dengan nomor resi ini."
              >
                <UInput
                  v-model="tracking"
                  class="w-full"
                />
              </UFormField>
              <UButton
                label="Dispatch paket"
                :disabled="!tracking.trim()"
                @click="ask(`shipments/${selected.number}/dispatches`, { service_code: selected.service_code, tracking_number: tracking }, `Kirim ${selected.number} · ${tracking}`)"
              />
            </div>
            <div
              v-if="allowed('cancel')"
              class="space-y-2"
            >
              <UFormField label="Alasan pembatalan">
                <ReasonSelect
                  v-model="reason"
                  domain="shipping"
                  placeholder="Pilih alasan pembatalan"
                />
              </UFormField>
              <UButton
                label="Batalkan paket"
                variant="outline"
                color="error"
                :disabled="!reason.trim()"
                @click="ask(`shipments/${selected.number}/cancellations`, { reason_code: reason }, `Batalkan ${selected.number}`)"
              />
            </div>
          </div>
          <div>
            <h3 class="mb-2 text-sm font-semibold">
              Riwayat pelacakan
            </h3>
            <p
              v-if="selected.provider === 'KOMERCE'"
              class="mb-3 text-sm text-muted"
            >
              Setelah paket diserahkan ke kurir, status mengikuti RajaOngkir/Komerce secara otomatis. Tahap pembelian dari pemasok dicatat terpisah di Batch Pengadaan.
            </p>
            <UTimeline
              v-if="timelineItems.length"
              :items="timelineItems"
            />
            <p
              v-else
              class="text-sm text-muted"
            >
              Belum ada pelacakan. Paket mulai dilacak setelah dispatch.
            </p>
          </div>
          <form
            v-if="selected.provider !== 'KOMERCE' && can('shipping.tracking.manage') && trackingOptions[selected.status]"
            class="space-y-3"
            @submit.prevent="ask(`shipments/${selected.number}/tracking-events`, { status: nextStatus, occurred_at: localInputToIso(eventTime), ...(eventNote ? { note: eventNote } : {}) }, `Catat ${statusMeta(nextStatus).label} untuk ${selected.number}`)"
          >
            <UFormField label="Status pelacakan">
              <StatusSelect
                v-model="nextStatus"
                :items="(trackingOptions[selected.status] ?? []).map(value => ({ value, label: statusMeta(value).label }))"
              />
            </UFormField>
            <UFormField label="Waktu kejadian">
              <UInput
                v-model="eventTime"
                type="datetime-local"
                required
                class="w-full"
              />
            </UFormField>
            <UFormField label="Catatan">
              <UTextarea
                v-model="eventNote"
                :required="['FAILED', 'RETURNED'].includes(nextStatus)"
                class="w-full"
              />
            </UFormField>
            <UButton
              type="submit"
              label="Catat pelacakan"
            />
          </form>
        </div>
      </template>
    </USlideover>
    <ConfirmAdminAction
      v-if="action"
      :action="action"
      @saved="action?.url === `${inventoryApi}/shipments` ? planSaved() : saved()"
      @cancel="action = undefined"
    />
  </AdminPage>
</template>
