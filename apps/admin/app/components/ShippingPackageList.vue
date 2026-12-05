<script setup lang="ts">
import type { paths } from '@snowego/api-types'
import type { InventoryAction } from '~/composables/useInventory'
import { statusMeta } from '~/utils/status'
import { formatDateTime, formatNumber, formatRupiah, localInputToIso } from '~/utils/format'

type Page = paths['/admin/shipments']['get']['responses'][200]['content']['application/json']
type Package = Page['data'][number]
type PickupResult = { shipment_number: string, status: 'SCHEDULED' | 'FAILED' | 'UNCERTAIN', message?: string, tracking_number?: string }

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
  { id: 'weight', header: 'Berat', meta: right },
  { accessorKey: 'packing_status', header: 'Packing' },
  { accessorKey: 'status', header: 'Status' },
  { accessorKey: 'tracking_number', header: 'Resi' },
  { id: 'shipped_at', header: 'Dikirim', meta: right },
  { id: 'actions', header: 'Aksi' }
])

const planning = ref(false)
const action = ref<InventoryAction>()
async function planSaved() {
  planning.value = false
  await refresh()
}

// --- Detail paket (slideover)
const selected = ref<Package>()
const tracking = ref('')
const sandboxAwb = ref('')
const nextStatus = ref('IN_TRANSIT')
const eventTime = ref('')
const eventNote = ref('')
const reason = ref('')
const quote = ref('')
const pickupDate = ref('')
const pickupTime = ref('09:00')
const pickupVehicle = ref<'Motor' | 'Mobil' | 'Truk'>('Motor')
const pickupSelection = ref<string[]>([])
const pickupResults = ref<PickupResult[]>([])
const pickupRows = ref<Record<string, Package>>({})
const pickupPackages = computed(() => pickupSelection.value.map(number => pickupRows.value[number]).filter((row): row is Package => !!row))
const pickupWeight = computed(() => pickupPackages.value.reduce((sum, row) => sum + (row.weight_g ?? 0), 0))
const pickupWarehouse = computed(() => pickupPackages.value[0]?.warehouse_id)
const readyForPickup = (row: Package) => row.status === 'PENDING' && row.packing_status === 'READY_FOR_DISPATCH'
  && row.provider === 'KOMERCE' && row.provider_order_state === 'CREATED'
const pickupCandidates = computed(() => rows.value.filter(readyForPickup))
const vehicleProblem = computed(() => pickupWeight.value >= 10000 && pickupVehicle.value !== 'Truk'
  ? 'Total berat 10 kg atau lebih memerlukan Truk.'
  : pickupVehicle.value === 'Motor' && pickupPackages.value.some(row => (row.weight_g ?? 0) > 5000)
    ? 'Motor hanya untuk paket dengan berat masing-masing maksimal 5 kg.'
    : '')
function choosePickup(row: Package, checked: boolean) {
  if (!checked) {
    pickupSelection.value = pickupSelection.value.filter(number => number !== row.number)
    return
  }
  if (!readyForPickup(row) || pickupSelection.value.length >= 50
    || (pickupSelection.value.length > 0 && row.warehouse_id !== pickupWarehouse.value)) return
  pickupRows.value[row.number] = row
  pickupSelection.value = [...new Set([...pickupSelection.value, row.number])]
}
function choosePickupPage() {
  for (const row of pickupCandidates.value) choosePickup(row, true)
}
function schedulePackage(row: Package) {
  pickupSelection.value = []
  choosePickup(row, true)
  selected.value = undefined
}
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
  sandboxAwb.value = ''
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
  const preview = window.open('about:blank', '_blank')
  if (preview) preview.opener = null
  try {
    const response = await fetch(`${inventoryApi}/shipment-labels?numbers[]=${encodeURIComponent(row.number)}&page=page_1`, { credentials: 'include' })
    if (!response.ok) {
      const data = await response.json().catch(() => ({ message: 'Label tidak dapat diunduh.' }))
      throw { data }
    }
    const url = URL.createObjectURL(await response.blob())
    if (preview) preview.location.replace(url)
    else {
      const link = document.createElement('a')
      link.href = url
      link.download = `${row.number}-label.pdf`
      link.click()
    }
    window.setTimeout(() => URL.revokeObjectURL(url), 60_000)
  } catch (error) {
    preview?.close()
    toast.add({ title: authErrorMessage(error), color: 'error' })
  }
}
async function saved(response?: unknown) {
  if (action.value?.url.includes('/komerce-pickups')) {
    const received = (response as { data?: PickupResult[] } | undefined)?.data
    const results = Array.isArray(received) ? received : []
    pickupResults.value = pickupSelection.value.map(number => results.find(row => row?.shipment_number === number
      && ['SCHEDULED', 'FAILED', 'UNCERTAIN'].includes(row.status))
    ?? { shipment_number: number, status: 'UNCERTAIN', message: 'Hasil pengajuan belum tersedia. Periksa detail order Komerce sebelum mengajukan ulang.' })
    const scheduled = new Set(pickupResults.value.filter(row => row.status === 'SCHEDULED').map(row => row.shipment_number))
    const uncertain = pickupResults.value.some(row => row.status === 'UNCERTAIN')
    pickupSelection.value = pickupSelection.value.filter(number => !scheduled.has(number))
    toast.add(pickupSelection.value.length
      ? { title: uncertain ? 'Ada hasil pickup yang belum pasti. Periksa rincian pengajuan di halaman ini.' : `${scheduled.size} paket terjadwal; ${pickupSelection.value.length} pengajuan ditolak Komerce. Lihat rincian hasil.`, color: 'warning' }
      : { title: 'Pickup dijadwalkan. Buka paket untuk mencetak label, lalu tunggu kurir datang sebelum konfirmasi serah terima.', color: 'success' })
  }
  if (action.value?.url.includes('/komerce-sandbox-awb')) {
    const updated = (response as { data?: Package } | undefined)?.data
    if (updated) {
      // Keep the slideover open so handover can be confirmed right after the AWB is recorded.
      select(updated)
      toast.add({ title: 'AWB sandbox tercatat. Konfirmasi serah terima bisa langsung dilakukan.', color: 'success' })
    }
    action.value = undefined
    await refresh()
    return
  }
  selected.value = action.value = undefined
  await refresh()
}
</script>

<template>
  <AdminPage
    :title="trackingView ? 'Tracking pengiriman' : 'Paket & Dispatch'"
    :description="trackingView
      ? 'Pantau posisi paket yang sudah diserahkan ke kurir. Antrean dibuka dari pengiriman gagal agar bisa segera ditindaklanjuti.'
      : 'Siapkan barang dan berat paket, atur pickup, cetak label, lalu catat serah terima ke kurir.'"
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
        Jadwalkan pickup · {{ pickupSelection.length }} paket
      </h2>
      <p class="mb-3 text-sm text-muted">
        Pilih waktu kurir datang ke gudang, paling cepat 90 menit dari sekarang. Setelah jadwal diterima, cetak label dan tempelkan sebelum kurir datang. Penjadwalan belum mencatat paket keluar gudang.
      </p>
      <div class="mb-4 grid gap-3 rounded-lg bg-elevated/50 p-4 sm:grid-cols-3">
        <div>
          <p class="text-xs text-muted">
            Gudang pengambilan
          </p><p class="mt-1 text-sm font-semibold">
            {{ pickupPackages[0]?.warehouse_name }}
          </p>
        </div>
        <div>
          <p class="text-xs text-muted">
            Paket terpilih
          </p><p class="mt-1 text-xl font-semibold">
            {{ pickupSelection.length }} <span class="text-sm font-normal text-muted">/ 50 paket</span>
          </p>
        </div>
        <div aria-live="polite">
          <p class="text-xs text-muted">
            Total berat pengiriman
          </p><p class="mt-1 text-xl font-semibold tabular-nums">
            {{ formatNumber(pickupWeight / 1000) }} kg <span class="text-sm font-normal text-muted">({{ formatNumber(pickupWeight) }} g)</span>
          </p>
        </div>
      </div>
      <div class="mb-4 flex flex-wrap gap-2">
        <UButton
          v-for="number in pickupSelection"
          :key="number"
          :label="`${number} · ${formatNumber(pickupRows[number]?.weight_g)} g`"
          :aria-label="`Hapus ${number} dari pilihan pickup`"
          trailing-icon="i-lucide-x"
          size="xs"
          variant="soft"
          @click="pickupSelection = pickupSelection.filter(value => value !== number)"
        />
        <UButton
          label="Kosongkan pilihan"
          variant="link"
          size="xs"
          @click="pickupSelection = []"
        />
      </div>
      <div class="grid gap-4 border-t border-default pt-4 sm:grid-cols-3">
        <UFormField label="Tanggal pickup">
          <UInput
            v-model="pickupDate"
            type="date"
            class="w-full"
          />
        </UFormField>
        <UFormField label="Jam pickup (WIB)">
          <UInput
            v-model="pickupTime"
            type="time"
            class="w-full"
          />
        </UFormField>
        <UFormField
          label="Kendaraan pickup"
          help="Motor: tiap paket ≤5 kg. Mobil: paket sedang atau massal. Truk: total ≥10 kg."
        >
          <USelect
            v-model="pickupVehicle"
            :items="['Motor', 'Mobil', 'Truk']"
            class="w-full"
          />
        </UFormField>
      </div>
      <div class="mt-4 flex justify-end">
        <UButton
          label="Konfirmasi jadwal pickup"
          :disabled="!pickupDate || !pickupTime || !!vehicleProblem"
          @click="ask('komerce-pickups', { shipment_numbers: pickupSelection, pickup_date: pickupDate, pickup_time: pickupTime, pickup_vehicle: pickupVehicle }, `Jadwalkan kurir untuk ${pickupSelection.length} paket pada ${pickupDate} ${pickupTime} WIB. Paket belum dicatat keluar gudang.`)"
        />
      </div>
      <p
        v-if="vehicleProblem"
        role="alert"
        class="mt-3 text-sm text-warning"
      >
        {{ vehicleProblem }}
      </p>
    </UCard>
    <UCard
      v-if="pickupResults.length"
      class="space-y-3"
    >
      <h2 class="mb-3 font-semibold">
        Hasil pengajuan pickup terakhir
      </h2>
      <div class="space-y-3">
        <UAlert
          v-for="result in pickupResults"
          :key="result.shipment_number"
          :color="result.status === 'SCHEDULED' ? 'success' : result.status === 'FAILED' ? 'error' : 'warning'"
          variant="subtle"
          :title="`${result.shipment_number} · ${result.status === 'SCHEDULED' ? 'Pickup terjadwal' : result.status === 'FAILED' ? 'Ditolak provider' : 'Hasil belum pasti'}`"
          :description="result.message"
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
        <UButton
          v-if="!trackingView && can('shipping.pickup.create') && pickupCandidates.length"
          label="Pilih paket siap pickup"
          variant="outline"
          @click="choosePickupPage"
        />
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
      <template #weight-cell="{ row }">
        <span class="tabular-nums">{{ formatNumber(row.original.weight_g) }} g</span>
      </template>
      <template #tracking_number-cell="{ row }">
        {{ row.original.tracking_number ?? row.original.provider_awb ?? '—' }}
      </template>
      <template #shipped_at-cell="{ row }">
        {{ formatDateTime(row.original.shipped_at) }}
      </template>
      <template #actions="{ item }">
        <UCheckbox
          v-if="!trackingView && item.status === 'PENDING' && item.packing_status === 'READY_FOR_DISPATCH' && item.provider === 'KOMERCE' && item.provider_order_state === 'CREATED' && can('shipping.pickup.create')"
          :model-value="pickupSelection.includes(item.number)"
          :disabled="!pickupSelection.includes(item.number) && (pickupSelection.length >= 50 || (pickupSelection.length > 0 && item.warehouse_id !== pickupWarehouse))"
          :aria-label="`Pilih ${item.number} untuk pickup Komerce`"
          @update:model-value="checked => choosePickup(item, !!checked)"
        />
        <AdminRowAction
          :label="`Lihat paket ${item.number}`"
          icon="i-lucide-eye"
          @click="select(item)"
        />
      </template>
    </InventoryListTable>

    <ShippingPackagePlanner
      v-if="planning"
      @cancel="planning = false"
      @saved="planSaved"
    />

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
            <div
              v-for="line in selected.items"
              :key="line.id"
              class="flex justify-between gap-4 border-b border-default py-3 text-sm"
            >
              <div>
                <p class="font-medium">
                  {{ line.name }}
                </p><p class="mt-1 text-xs text-muted">
                  {{ line.sku ?? 'Tanpa SKU' }} · {{ line.qty }} unit × {{ line.unit_weight_g ? `${formatNumber(line.unit_weight_g)} g` : 'berat belum tersedia' }}
                </p>
              </div>
              <span class="shrink-0 tabular-nums">{{ line.unit_weight_g ? `${formatNumber(line.qty * line.unit_weight_g)} g` : '—' }}</span>
            </div>
            <div class="mt-3 flex justify-between rounded-lg bg-primary/5 p-3 text-sm">
              <span>Berat paket untuk pengiriman</span>
              <strong class="tabular-nums">{{ formatNumber(selected.weight_g) }} g</strong>
            </div>
          </div>
          <div class="space-y-2">
            <p class="text-sm">
              <span class="font-medium">AWB / Nomor resi:</span>
              {{ selected.provider_awb || selected.tracking_number || 'Belum tersedia' }}
            </p>
            <p
              v-if="selected.provider_sandbox"
              class="text-sm text-muted"
            >
              Label resmi Komerce tidak tersedia di sandbox.
            </p>
            <UButton
              v-if="selected.status !== 'CANCELLED' && selected.provider === 'KOMERCE' && selected.provider_order_no && selected.provider_awb && !selected.provider_sandbox && can('shipping.label.print')"
              label="Cetak label"
              variant="outline"
              @click="printLabel(selected)"
            />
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
            <UBadge
              v-else-if="selected.provider === 'KOMERCE'"
              color="neutral"
              variant="soft"
            >
              {{ selected.provider_awb
                ? (selected.provider_sandbox ? 'AWB sandbox tercatat · label provider tidak tersedia di sandbox' : 'AWB tersedia · cetak label sebelum kurir datang')
                : selected.provider_order_no ? 'Order pengiriman dibuat · jadwalkan pickup' : 'Belum ada order pengiriman' }}
            </UBadge>
            <div class="flex flex-wrap gap-2">
              <UButton
                v-if="selected.provider === 'KOMERCE' && can('shipping.awb.create') && selected.packing_status === 'READY_FOR_DISPATCH' && ['NONE', 'FAILED'].includes(selected.provider_order_state)"
                label="Buat order pengiriman"
                @click="ask(`shipments/${selected.number}/komerce-orders`, {}, `Buat order pengiriman ${selected.number}`)"
              />
              <UButton
                v-if="selected.provider === 'KOMERCE' && selected.provider_order_state === 'UNCERTAIN' && selected.packing_status === 'READY_FOR_DISPATCH' && can('shipping.awb.create')"
                label="Coba ulang setelah pemeriksaan"
                @click="retryUncertainOrder"
              />
              <UButton
                v-if="selected.provider === 'KOMERCE' && selected.provider_order_state === 'CREATED' && selected.packing_status === 'READY_FOR_DISPATCH' && can('shipping.pickup.create')"
                label="Jadwalkan pickup"
                @click="schedulePackage(selected)"
              />
              <UButton
                v-if="can('orders.packing.manage') && stages[selected.packing_status]"
                :label="stages[selected.packing_status]!.label"
                @click="ask(`orders/${selected.order_number}/packing-events`, { action: stages[selected.packing_status]!.next, shipment_number: selected.number }, `Ubah packing ${selected.number}`)"
              />
              <UButton
                v-if="can('shipping.rate.view') && can('shipping.quote.create') && !selected.shipping_at_checkout && selected.method !== 'READY_TO_SHIP' && selected.shipping_amount > 0"
                label="Quote ongkir PO/RO"
                variant="outline"
                @click="showQuote(selected)"
              />
            </div>
            <p
              v-if="selected.provider === 'KOMERCE' && !selected.provider_order_no && selected.packing_status !== 'READY_FOR_DISPATCH'"
              class="text-sm text-muted"
            >
              Selesaikan packing, lalu tandai Siap dikirim untuk membuat order pengiriman.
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
              v-if="selected.provider === 'KOMERCE' && selected.provider_sandbox && !selected.provider_awb && selected.provider_order_state === 'CREATED' && can('shipping.awb.create')"
              class="space-y-2 rounded-lg border border-warning/40 bg-warning/5 p-3"
            >
              <p class="text-sm font-medium">
                AWB sandbox
              </p>
              <p class="text-sm text-muted">
                Sandbox Komerce menolak pickup tanpa menerbitkan AWB. Catat AWB uji unik di bawah supaya serah terima bisa dilatih; nomor ini tercatat di audit dan jalur produksi tetap hanya menerima AWB terbitan provider.
              </p>
              <UFormField label="AWB sandbox">
                <UInput
                  v-model="sandboxAwb"
                  placeholder="mis. AWB-SANDBOX-0001"
                  class="w-full"
                />
              </UFormField>
              <UButton
                label="Catat AWB sandbox"
                :disabled="!sandboxAwb.trim()"
                @click="ask(`shipments/${selected.number}/komerce-sandbox-awb`, { awb: sandboxAwb.trim() }, `Catat AWB sandbox ${sandboxAwb.trim()} untuk ${selected.number}? Nomor ini bukan AWB terbitan Komerce.`)"
              />
            </div>
            <div
              v-if="allowed('dispatch') && selected.packing_status === 'READY_FOR_DISPATCH' && (selected.provider !== 'KOMERCE' || !!selected.provider_awb)"
              class="space-y-2"
            >
              <UFormField
                label="Nomor resi"
                hint="Pastikan label sudah ditempel. Konfirmasikan hanya ketika paket benar-benar diserahkan ke kurir; stok akan dicatat keluar."
              >
                <UInput
                  v-model="tracking"
                  :readonly="selected.provider === 'KOMERCE'"
                  class="w-full"
                />
              </UFormField>
              <UButton
                label="Konfirmasi serah terima"
                :disabled="!tracking.trim()"
                @click="ask(`shipments/${selected.number}/dispatches`, { service_code: selected.service_code, tracking_number: tracking }, `Paket ${selected.number} dengan resi ${tracking} sudah benar-benar diserahkan ke kurir? Konfirmasi akan mencatat stok keluar.`)"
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
              Belum ada riwayat pemindaian kurir. Ini normal sebelum paket diterima dan dipindai kurir; label dapat dicetak setelah AWB tersedia.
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
      :success-message="action.url.endsWith('/komerce-pickups') ? false : undefined"
      @saved="saved"
      @cancel="action = undefined"
    />
  </AdminPage>
</template>
