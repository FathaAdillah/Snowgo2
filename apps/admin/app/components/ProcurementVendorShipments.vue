<script setup lang="ts">
import type { paths } from '@snowego/api-types'
import type { InventoryAction } from '~/composables/useInventory'
import { statusMeta } from '~/utils/status'

type Row = paths['/admin/procurement-batches/{number}']['get']['responses'][200]['content']['application/json']['data']['vendor_shipments'][number]
const props = defineProps<{ number: string, stage: string, shipments: Row[], items?: { order_item_id: string, sku: string | null, variant: string | null, name: string | null, qty: number }[] }>()
const emit = defineEmits<{ saved: [] }>()
const { can } = useAdminAuth()
const writable = computed(() => can('procurement.batch.view') && can('procurement.batch.manage'))
const statuses = ['SHIPPED', 'IN_TRANSIT', 'ARRIVED_IN_INDONESIA', 'AT_WAREHOUSE', 'PROBLEM']
const statusItems = statuses.map(value => ({ label: statusMeta(value).label, value }))
const empty = { courier_name: '', tracking_number: '', status: 'SHIPPED', shipped_on: '', eta_date: '', note: '' }
const form = reactive({ ...empty })
const editing = ref<Row>()
const action = ref<InventoryAction>()
const open = ref(false)
const scope = ref('all')
const selectedIds = ref<string[]>([])
const attachment = ref<File | null>(null)
const archive = ref<Pick<Row, 'id' | 'tracking_number'>>()
function start(row?: Row) {
  attachment.value = null
  scope.value = 'all'
  selectedIds.value = []
  editing.value = row
  Object.assign(form, row ? { courier_name: row.courier_name, tracking_number: row.tracking_number, status: row.status, shipped_on: row.shipped_on, eta_date: row.eta_date ?? '', note: row.note ?? '' } : empty)
  open.value = true
}
function submit() {
  if (!writable.value) return
  const body: Record<string, unknown> = {
    courier_name: form.courier_name.trim(), tracking_number: form.tracking_number.trim(), status: form.status,
    shipped_on: form.shipped_on, eta_date: form.eta_date || null, note: form.note.trim() || null
  }
  const row = editing.value
  if (row) {
    const changes = Object.fromEntries(Object.entries(body).filter(([k, v]) => v !== (row as unknown as Record<string, unknown>)[k] && !(v === null && (row as unknown as Record<string, unknown>)[k] === null)))
    action.value = { url: `/api/v1/admin/procurement-vendor-shipments/${row.id}`, method: 'PATCH',
      body: { ...changes, version: row.version }, label: `Simpan perubahan resi ${row.tracking_number}?` }
  } else {
    if (scope.value === 'selected') body.order_item_ids = selectedIds.value
    action.value = { url: `/api/v1/admin/procurement-batches/${props.number}/vendor-shipments`, method: 'POST',
      body, label: `Catat resi ${form.tracking_number} untuk batch ${props.number}?` }
  }
}
function saved(response: unknown) {
  if (attachment.value) archive.value = (response as { data: Row }).data
  action.value = undefined
  open.value = false
  emit('saved')
}
const columns = [
  { accessorKey: 'tracking_number', header: 'No. resi' },
  { accessorKey: 'order_item_ids', header: 'Isi paket' },
  { accessorKey: 'courier_name', header: 'Ekspedisi' },
  { accessorKey: 'status', header: 'Status' },
  { accessorKey: 'shipped_on', header: 'Dikirim' },
  { accessorKey: 'eta_date', header: 'Perkiraan tiba' },
  { id: 'actions', header: 'Aksi' }
]
</script>

<template>
  <UCard>
    <template #header>
      <div class="flex items-center justify-between gap-3">
        <h2 class="font-semibold">
          Resi vendor
          <UTooltip text="Status resi hanya untuk pelacakan internal paket dari vendor; kabar ke pelanggan berasal dari tahap batch.">
            <UIcon
              name="i-lucide-info"
              class="size-4 align-middle text-muted"
            />
          </UTooltip>
        </h2>
        <UButton
          v-if="writable && (stage !== 'PENDING_PURCHASE' || can('procurement.batch.stage'))"
          label="Catat resi"
          icon="i-lucide-plus"
          variant="outline"
          @click="start()"
        />
      </div>
    </template>
    <UTable
      :data="shipments"
      :columns="columns"
      :get-row-id="row => String(row.id)"
      empty="Belum ada resi tercatat."
    >
      <template #order_item_ids-cell="{ row }">
        {{ row.original.order_item_ids?.length ? items?.filter(i => row.original.order_item_ids?.includes(i.order_item_id)).map(i => i.sku || i.variant || i.name).join(', ') : 'Seluruh batch' }}
      </template>
      <template #status-cell="{ row }">
        <StatusBadge :value="row.original.status" />
      </template>
      <template #eta_date-cell="{ row }">
        {{ row.original.eta_date ?? '—' }}
      </template>
      <template #actions="{ row }">
        <AdminRowAction
          v-if="can('foundation.file.view') || (writable && can('foundation.file.create'))"
          :label="`Arsip resi ${row.original.tracking_number}`"
          icon="i-lucide-paperclip"
          @click="attachment = null; archive = row.original"
        />
        <AdminRowAction
          v-if="writable"
          :label="`Edit resi ${row.original.tracking_number}`"
          icon="i-lucide-pencil"
          @click="start(row.original)"
        />
      </template>
    </UTable>
    <AdminFormModal
      v-model:open="open"
      :title="editing ? `Edit resi ${editing.tracking_number}` : 'Catat resi vendor'"
      :disabled="(scope === 'selected' && !selectedIds.length) || !form.courier_name.trim() || !form.tracking_number.trim() || !form.shipped_on || (attachment?.size ?? 0) > 10485760"
      @submit="submit"
    >
      <UFormField
        v-if="!editing"
        label="Isi paket vendor"
      >
        <USelect
          v-model="scope"
          :items="[{ label: 'Seluruh item dalam batch', value: 'all' }, { label: 'Pilih item untuk resi ini', value: 'selected' }]"
        />
        <div
          v-if="scope === 'selected'"
          class="mt-3 space-y-2"
        >
          <label
            v-for="item in items"
            :key="item.order_item_id"
            class="flex items-center gap-2"
          >
            <input
              v-model="selectedIds"
              type="checkbox"
              :value="item.order_item_id"
            >
            {{ item.name }} / {{ item.variant }} / {{ item.sku }} ({{ item.qty }} unit)
          </label>
        </div>
      </UFormField>
      <UFormField
        label="Ekspedisi vendor"
        required
      >
        <UInput
          v-model="form.courier_name"
          maxlength="80"
          class="w-full"
        />
      </UFormField>
      <UFormField
        label="Nomor resi"
        required
      >
        <UInput
          v-model="form.tracking_number"
          maxlength="120"
          class="w-full"
        />
      </UFormField>
      <UFormField
        label="Status"
        required
      >
        <StatusSelect
          v-model="form.status"
          :items="statusItems"
        />
      </UFormField>
      <UFormField
        label="Tanggal kirim"
        required
      >
        <UInput
          v-model="form.shipped_on"
          type="date"
          class="w-full"
        />
      </UFormField>
      <UFormField label="Perkiraan tiba">
        <UInput
          v-model="form.eta_date"
          type="date"
          class="w-full"
        />
      </UFormField>
      <UFormField label="Catatan">
        <UInput
          v-model="form.note"
          maxlength="1000"
          class="w-full"
        />
      </UFormField>
      <UFormField
        v-if="!editing && can('foundation.file.create')"
        label="Arsip resi vendor"
        class="sm:col-span-2"
        help="Berkas diunggah setelah nomor resi berhasil disimpan."
      >
        <UFileUpload
          v-model="attachment"
          accept="image/jpeg,image/png,image/webp,application/pdf"
          label="Pilih foto atau PDF resi"
          description="Maksimal 10 MB. Hanya untuk staf."
        />
      </UFormField>
    </AdminFormModal>
    <VendorReceiptArchive
      v-if="archive"
      :shipment="archive"
      :initial="attachment ?? undefined"
      @close="archive = undefined; attachment = null"
    />
    <ConfirmAdminAction
      v-if="action"
      :action="action"
      @cancel="action = undefined"
      @saved="saved"
    />
  </UCard>
</template>
