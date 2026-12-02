<script setup lang="ts">
import type { BatchDetail } from '~/composables/useProcurement'
import { batchStages } from '~/composables/useProcurement'
import { formatDateTime } from '~/utils/format'
import type { RemoteChoice } from '~/utils/labels'
import type { InventoryAction } from '~/composables/useInventory'

definePageMeta({ permission: 'procurement.batch.view', key: route => route.path })
const { can } = useAdminAuth()
const number = String(useRoute().params.number)
const { data, status, refresh } = useFetch<BatchDetail>(`${batchApi}/${encodeURIComponent(number)}`, inventoryFetch)
const batch = computed(() => data.value?.data)
const editable = computed(() => batch.value ? ['OPEN', 'IN_PROGRESS'].includes(batch.value.status) : false)
const editing = ref(false)
const vendor = ref<RemoteChoice>()
const vendorRef = ref('')
const vendorNotes = ref('')
const vendorAction = ref<InventoryAction>()
watch(editing, (open) => {
  if (!open || !batch.value) return
  vendor.value = batch.value.supplier_id ? { value: batch.value.supplier_id, label: batch.value.supplier_name ?? '' } : undefined
  vendorRef.value = batch.value.supplier_ref ?? ''
  vendorNotes.value = batch.value.notes ?? ''
})
function saveVendor() {
  const body: Record<string, unknown> = {}
  const current = batch.value
  if (!current) return
  const nextId = vendor.value ? Number(vendor.value.value) : null
  if (nextId !== current.supplier_id) body.supplier_id = nextId
  if (vendorRef.value.trim() !== (current.supplier_ref ?? '')) body.supplier_ref = vendorRef.value.trim() || null
  if (vendorNotes.value.trim() !== (current.notes ?? '')) body.notes = vendorNotes.value.trim() || null
  if (!Object.keys(body).length) {
    editing.value = false
    return
  }
  vendorAction.value = { url: `${batchApi}/${number}`, method: 'PATCH', body, label: `Simpan vendor dan catatan batch ${number}?` }
}

// UStepper menampilkan urutan tahap dari riwayat, ditambah tahap saat ini bila belum tercatat.
const stepperItems = computed(() => {
  const events = batch.value?.stage_events ?? []
  const seen = events.map(e => ({ title: batchStages[e.stage] ?? e.stage, description: formatDateTime(e.occurred_at) }))
  if (batch.value && !events.some(e => e.stage === batch.value!.stage)) {
    seen.push({ title: batchStages[batch.value.stage] ?? batch.value.stage, description: 'Tahap saat ini' })
  }
  return seen
})
const right = { class: { th: 'text-right', td: 'text-right' } }
const columns = [
  { accessorKey: 'order_number', header: 'Pesanan' },
  { accessorKey: 'name', header: 'Produk' },
  { accessorKey: 'qty', header: 'Ditugaskan', meta: right },
  { accessorKey: 'received_qty', header: 'Diterima', meta: right },
  { accessorKey: 'failed_qty', header: 'Gagal final', meta: right }
]
const itemRows = computed(() => (batch.value?.items ?? []).map(i => ({ ...i, id: i.order_item_id })))
</script>

<template>
  <AdminPage
    :title="`Batch ${number}`"
    :back="{ to: '/procurement', label: 'Daftar batch' }"
    description="Tahap menunjukkan posisi barang dari pembelian ke pemasok sampai diterima di gudang."
  >
    <template
      v-if="batch"
      #badges
    >
      <StatusBadge :value="batch.status" />
      <StatusBadge :value="batch.stage" />
    </template>
    <UAlert
      v-if="status === 'error'"
      title="Detail batch tidak dapat dimuat."
      color="error"
      :actions="[{ label: 'Coba lagi', onClick: () => refresh() }]"
    />
    <p
      v-else-if="status !== 'success' || !batch"
      role="status"
    >
      Memuat detail…
    </p>
    <template v-else>
      <UCard>
        <UStepper
          :items="stepperItems"
          :model-value="Math.max(0, stepperItems.length - 1)"
          disabled
        />
      </UCard>
      <ProcurementActions
        :batch="batch"
        @saved="refresh()"
      />
      <div class="grid gap-6 lg:grid-cols-3">
        <div class="space-y-6 lg:col-span-2">
          <UCard>
            <template #header>
              <h2 class="font-semibold">
                Unit per pesanan
              </h2>
            </template>
            <UTable
              :data="itemRows"
              :columns="columns"
            >
              <template #order_number-cell="{ row }">
                <ULink
                  :to="`/orders/${row.original.order_number}`"
                  class="font-medium"
                >
                  {{ row.original.order_number }}
                </ULink>
              </template>
              <template #name-cell="{ row }">
                {{ row.original.name ?? '—' }}<span
                  v-if="row.original.variant"
                  class="text-muted"
                > · {{ row.original.variant }}</span>
                <p class="text-xs text-muted">
                  {{ row.original.sku ?? '—' }}
                </p>
              </template>
              <template #failed_qty-header>
                <span class="inline-flex items-center justify-end gap-1">
                  Gagal final
                  <UTooltip text="Unit yang tidak bisa dipasok lagi; otomatis masuk antrean refund pelanggan.">
                    <UIcon
                      name="i-lucide-info"
                      class="size-4 text-muted"
                    />
                  </UTooltip>
                </span>
              </template>
            </UTable>
          </UCard>
          <ProcurementVendorShipments
            :number="number"
            :stage="batch.stage"
            :shipments="batch.vendor_shipments ?? []"
            @saved="refresh()"
          />
        </div>
        <div class="space-y-6">
          <UCard>
            <template #header>
              <h2 class="font-semibold">
                Detail batch
              </h2>
            </template>
            <DetailList
              :columns="1"
              :items="[
                { label: 'Sumber', value: batch.campaign_number ?? batch.request_number },
                { label: 'Vendor', value: batch.supplier_name ?? 'Belum dipilih' },
                { label: 'No. pesanan di vendor', value: batch.supplier_ref },
                { label: 'Estimasi tiba', value: batch.eta_date ?? 'Belum ditetapkan' },
                { label: 'Catatan', value: batch.notes },
                { label: 'Alasan penutupan', value: batch.closure_reason }
              ]"
            />
            <UButton
              v-if="editable && can('procurement.batch.view') && can('procurement.batch.manage')"
              class="mt-3"
              label="Ubah vendor & catatan"
              variant="outline"
              @click="editing = true"
            />
          </UCard>
          <UCard>
            <template #header>
              <h2 class="font-semibold">
                Riwayat tahap
              </h2>
            </template>
            <UTimeline :items="(batch.stage_events ?? []).map(e => ({ title: batchStages[e.stage] ?? e.stage, date: formatDateTime(e.occurred_at), description: [e.note, e.eta_date ? `ETA ${e.eta_date}` : null].filter(Boolean).join(' · '), icon: 'i-lucide-circle-dot' }))" />
          </UCard>
        </div>
      </div>
    </template>
    <AdminFormModal
      v-if="editing"
      v-model:open="editing"
      title="Ubah vendor & catatan batch"
      description="Hanya bisa diubah selama batch belum ditutup."
      @submit="saveVendor"
    >
      <UFormField
        label="Vendor"
        class="sm:col-span-2"
        hint="Pemasok tempat pesanan dibuat; kosongkan bila belum dipilih."
      >
        <RemoteSelect
          v-model="vendor"
          resource="suppliers"
          :choice="(row: { id: number, name: string }) => ({ value: row.id, label: row.name })"
          :initial="vendor ? [vendor] : []"
          placeholder="Cari vendor…"
          class="w-full"
        />
      </UFormField>
      <UFormField
        label="No. pesanan di vendor"
        class="sm:col-span-2"
      >
        <UInput
          v-model="vendorRef"
          maxlength="160"
          class="w-full"
        />
      </UFormField>
      <UFormField
        label="Catatan"
        class="sm:col-span-2"
      >
        <UTextarea
          v-model="vendorNotes"
          maxlength="1000"
          class="w-full"
        />
      </UFormField>
    </AdminFormModal>
    <ConfirmAdminAction
      v-if="vendorAction"
      :action="vendorAction"
      @cancel="vendorAction = undefined"
      @saved="vendorAction = undefined; editing = false; refresh()"
    />
  </AdminPage>
</template>
