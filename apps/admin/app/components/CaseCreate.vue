<script setup lang="ts">
import { statusMeta } from '~/utils/status'
import type { paths } from '@snowego/api-types'
import type { RemoteChoice } from '~/utils/labels'

const props = defineProps<{ mode: 'refund' | 'return' }>()
const emit = defineEmits<{ saved: [], close: [] }>()
const order = ref('')
const shipment = ref('')
const kind = ref('PARTIAL')
const amount = ref<number>()
const reason = ref('')
const note = ref('')
const cancelOrder = ref(false)
const lines = ref([{ id: '', qty: 1, amount: 0 }])
type Order = paths['/admin/orders']['get']['responses'][200]['content']['application/json']['data'][number]
type Parcel = paths['/admin/shipments/{number}']['get']['responses'][200]['content']['application/json']['data']
const { can } = useAdminAuth()
const picked = ref<Order>()
const parcel = ref<Parcel>()
const parcelError = ref(false)
const orderChoice = (row: Order) => ({ value: row.number, label: row.number, description: row.customer_name ?? undefined, row })
function pickOrder(choice?: RemoteChoice | RemoteChoice[]) {
  picked.value = (choice as ReturnType<typeof orderChoice> | undefined)?.row
  order.value = picked.value?.number ?? ''
  shipment.value = ''
  lines.value = [{ id: '', qty: 1, amount: 0 }]
}
watch(shipment, async (number, _, cleanup) => {
  parcel.value = undefined
  parcelError.value = false
  lines.value = [{ id: '', qty: 1, amount: 0 }]
  if (!number || !can('shipping.shipment.view')) return
  let current = true
  cleanup(() => {
    current = false
  })
  try {
    const result = await $fetch<{ data: Parcel }>(`${inventoryApi}/shipments/${encodeURIComponent(number)}`, inventoryFetch)
    if (current) parcel.value = result.data
  } catch { if (current) parcelError.value = true }
})
const choices = computed(() => (props.mode === 'return' ? parcel.value?.items : picked.value?.items)?.flatMap(i => i.id ? [{ label: i.name ?? 'Barang pesanan', value: i.id }] : []) ?? [])
const needsItems = computed(() => props.mode === 'return' || kind.value === 'ITEM')
const { action, ask, finish } = useCaseAction(`/api/v1/admin/${props.mode}s`, async () => {
  emit('saved')
})
function create() {
  const common = { order_number: order.value, reason_code: reason.value, ...(note.value && { note: note.value }) }
  if (props.mode === 'return') {
    ask('', { ...common, shipment_number: shipment.value, items: lines.value.map(l => ({ shipment_item_id: l.id, qty: l.qty })) }, 'Ajukan retur untuk paket ini')
  } else {
    const items = lines.value.map(l => ({ order_item_id: l.id, qty: l.qty, requested_amount: l.amount }))
    ask('', { ...common, kind: kind.value, cancel_order: cancelOrder.value, requested_amount: needsItems.value ? lines.value.reduce((total, l) => total + Number(l.amount), 0) : amount.value, ...(needsItems.value && { items }) }, 'Ajukan refund untuk pesanan ini')
  }
}
</script>

<template>
  <div>
    <form
      class="grid gap-4 sm:grid-cols-2 [&_input]:w-full"
      @submit.prevent="create"
    >
      <UFormField
        label="Pesanan pelanggan"
        class="sm:col-span-2"
      >
        <RemoteSelect
          v-if="can('orders.order.view')"
          resource="orders"
          :choice="orderChoice"
          :model-value="picked ? orderChoice(picked) : undefined"
          placeholder="Cari nomor pesanan atau nama pelanggan"
          @update:model-value="pickOrder"
        />
        <UInput
          v-else
          v-model="order"
          required
        />
      </UFormField>
      <UFormField
        v-if="mode === 'return'"
        label="Nomor paket terkirim"
      >
        <USelect
          v-if="picked && can('shipping.shipment.view')"
          v-model="shipment"
          :items="picked.shipment_numbers"
          placeholder="Pilih paket"
          class="w-full"
        />
        <UInput
          v-else
          v-model="shipment"
          required
        />
      </UFormField>
      <template v-else>
        <UFormField label="Jenis refund">
          <StatusSelect
            v-model="kind"
            :items="['PARTIAL', 'FULL', 'ITEM'].map(value => ({ value, label: statusMeta(value).label }))"
          />
        </UFormField>
        <UFormField
          v-if="!needsItems"
          label="Jumlah refund (Rp)"
        >
          <UInput
            v-model="amount"
            type="number"
            min="1"
            required
          />
        </UFormField>
        <UCheckbox
          v-model="cancelOrder"
          label="Batalkan pesanan setelah transfer"
        />
      </template>
      <UFormField label="Alasan pengajuan">
        <ReasonSelect
          v-model="reason"
          :domain="mode === 'return' ? 'returns' : 'refunds'"
        />
      </UFormField>
      <UFormField
        label="Catatan (opsional)"
        class="sm:col-span-2"
      >
        <UTextarea
          v-model="note"
          class="w-full"
          maxlength="1000"
        />
      </UFormField>
      <template v-if="needsItems">
        <div
          v-for="(line, index) in lines"
          :key="index"
          class="grid gap-3 rounded-lg border border-default p-3 sm:col-span-2 sm:grid-cols-2"
        >
          <UFormField
            label="Barang"
            class="sm:col-span-2"
          >
            <USelect
              v-if="mode === 'return' ? can('shipping.shipment.view') : can('orders.order.view')"
              v-model="line.id"
              :items="choices"
              :placeholder="parcelError ? 'Gagal memuat barang paket' : 'Pilih barang'"
              class="w-full"
            />
            <UInput
              v-else
              v-model="line.id"
              required
            />
          </UFormField>
          <UFormField label="Unit">
            <UInput
              v-model="line.qty"
              type="number"
              min="1"
              required
            />
          </UFormField>
          <UFormField
            v-if="mode === 'refund'"
            label="Jumlah baris (Rp)"
          >
            <UInput
              v-model="line.amount"
              type="number"
              min="1"
              required
            />
          </UFormField>
          <AdminRowAction
            v-if="lines.length > 1"
            :label="`Hapus baris ${index + 1}`"
            icon="i-lucide-trash-2"
            @click="lines.splice(index, 1)"
          />
        </div>
        <UButton
          label="Tambah item"
          variant="outline"
          @click="lines.push({ id: '', qty: 1, amount: 0 })"
        />
      </template>
      <UButton
        type="submit"
        label="Tinjau pengajuan"
        :disabled="!order || !reason || (mode === 'return' && !shipment) || (needsItems && lines.some(l => !l.id))"
      />
      <UButton
        variant="outline"
        label="Tutup"
        @click="emit('close')"
      />
    </form>
    <ConfirmAdminAction
      v-if="action"
      :action="action"
      @saved="finish"
      @cancel="action = undefined"
    />
  </div>
</template>
