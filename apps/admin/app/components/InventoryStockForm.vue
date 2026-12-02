<script setup lang="ts">
import type { paths } from '@snowego/api-types'
import type { InventoryAction } from '~/composables/useInventory'
import type { RemoteChoice } from '~/utils/labels'
import { formatNumber } from '~/utils/format'

const props = defineProps<{ mode: 'receipt' | 'adjustment', initialLevel?: number }>()
const emit = defineEmits<{ cancel: [], saved: [] }>()
const { can } = useAdminAuth()
type Variant = { sku: string, name: string, product_name: string }
type Level = { id: number, sku: string, warehouse_name: string, product_name: string, variant_name: string, available: number }
const variantChoice = (v: Variant): RemoteChoice => ({ value: v.sku, label: v.sku, description: `${v.product_name} — ${v.name}` })
const levelChoice = (l: Level): RemoteChoice => ({ value: l.id, label: `${l.sku} — ${l.warehouse_name}`, description: `${l.product_name} — ${l.variant_name}` })
const warehouseChoice = (w: { id: number, code: string, name: string }): RemoteChoice => ({ value: w.id, label: `${w.code} — ${w.name}` })
const selectedWarehouse = ref<RemoteChoice>()
const selectedSku = ref<RemoteChoice>()
const selectedLevel = ref<RemoteChoice>()
const levelChoices = ref<RemoteChoice[]>([])
const { data: initialLevelData } = useFetch<{ data: Level }>(`${inventoryApi}/stock-levels/${props.initialLevel}`, { ...inventoryFetch, immediate: !!props.initialLevel })
watch(initialLevelData, (result) => {
  const level = result?.data
  if (level && typeof level === 'object' && !Array.isArray(level) && !selectedLevel.value) {
    const choice = levelChoice(level)
    levelChoices.value = [choice]
    selectedLevel.value = choice
  }
}, { immediate: true })
const type = ref<'INITIAL' | 'PURCHASE'>('PURCHASE')
const quantity = ref<number>()
const reason = ref('')
const note = ref('')
const action = ref<InventoryAction>()
const receipt = computed(() => props.mode === 'receipt')
const valid = computed(() => {
  const n = Number(quantity.value)
  const target = receipt.value
    ? Number.isInteger(Number(selectedWarehouse.value?.value)) && !!selectedSku.value?.value
    : Number.isInteger(Number(selectedLevel.value?.value))
  return target && reason.value.trim().length > 0 && Number.isInteger(n)
    && (receipt.value ? n > 0 && n <= 10000 : n !== 0 && Math.abs(n) <= 2147483647)
})
function submit() {
  if (!valid.value || !can(receipt.value ? 'inventory.receipt.create' : 'inventory.adjustment.create')) return
  const common = { reason_code: reason.value.trim(), note: note.value.trim() || null }
  if (receipt.value) {
    const body = { ...common, warehouse_id: Number(selectedWarehouse.value?.value), sku: String(selectedSku.value?.value), type: type.value, qty: Number(quantity.value) } satisfies paths['/admin/stock-receipts']['post']['requestBody']['content']['application/json']
    action.value = { method: 'POST', url: `${inventoryApi}/stock-receipts`, body, label: `${movementLabels[body.type]}: tambahkan ${body.qty} unit ${body.sku} ke gudang ${selectedWarehouse.value?.label}?` }
  } else {
    const body = { ...common, level_id: Number(selectedLevel.value?.value), delta: Number(quantity.value) } satisfies paths['/admin/stock-adjustments']['post']['requestBody']['content']['application/json']
    action.value = { method: 'POST', url: `${inventoryApi}/stock-adjustments`, body, label: `${body.delta < 0 ? 'Kurangi' : 'Tambah'} ${formatNumber(Math.abs(body.delta))} unit ${selectedLevel.value?.label} dengan alasan ${body.reason_code}?` }
  }
}
</script>

<template>
  <AdminFormModal
    :open="true"
    :title="receipt ? 'Terima stok' : 'Koreksi stok'"
    :description="receipt ? 'Catat barang masuk ke gudang. Stok tersedia bertambah segera.' : 'Sesuaikan jumlah stok dengan hasil hitung fisik. Koreksi tercatat permanen.'"
    submit-label="Tinjau transaksi"
    :disabled="!valid"
    @update:open="!$event && emit('cancel')"
    @submit="submit"
  >
    <template v-if="receipt">
      <UFormField
        v-if="can('inventory.warehouse.view')"
        label="Gudang"
        required
      >
        <RemoteSelect
          v-model="selectedWarehouse"
          resource="warehouses"
          :query="{ active: '1' }"
          :choice="warehouseChoice"
          placeholder="Pilih gudang tujuan"
        />
      </UFormField>
      <UFormField
        label="SKU"
        required
        hint="Cari berdasarkan kode SKU atau nama produk."
      >
        <RemoteSelect
          v-model="selectedSku"
          resource="variants"
          :query="{ active: '1' }"
          :choice="variantChoice"
          placeholder="Pilih SKU yang diterima"
        />
      </UFormField>
      <UFormField label="Jenis penerimaan">
        <USelect
          v-model="type"
          :items="[{ label: 'Penerimaan pembelian', value: 'PURCHASE' }, { label: 'Saldo pembuka (mutasi pertama)', value: 'INITIAL' }]"
          class="w-full"
        />
      </UFormField>
    </template>
    <UFormField
      v-else
      label="Stok yang dikoreksi"
      required
      hint="Pilih produk dan gudang; bisa juga dibuka langsung dari halaman Saldo Stok."
      class="sm:col-span-2"
    >
      <RemoteSelect
        v-model="selectedLevel"
        resource="stock-levels"
        search-param="q"
        :choice="levelChoice"
        :initial="levelChoices"
        placeholder="Cari SKU atau nama produk"
      />
    </UFormField>
    <UFormField
      :label="receipt ? 'Jumlah diterima' : 'Selisih unit'"
      :description="receipt ? undefined : 'Angka positif menambah stok, angka negatif mengurangi stok.'"
      required
    >
      <UInput
        v-model.number="quantity"
        type="number"
        step="1"
        :min="receipt ? 1 : -2147483647"
        :max="receipt ? 10000 : 2147483647"
        required
        class="w-full"
      />
    </UFormField>
    <UFormField
      label="Alasan"
      required
      hint="Alasan dicatat di riwayat mutasi dan tidak bisa diubah."
    >
      <ReasonSelect
        v-model="reason"
        domain="inventory"
      />
    </UFormField>
    <UFormField
      label="Catatan (opsional)"
      class="sm:col-span-2"
    >
      <UTextarea
        v-model="note"
        maxlength="1000"
        class="w-full"
      />
    </UFormField>
    <ConfirmAdminAction
      v-if="action"
      :action="action"
      @cancel="action = undefined"
      @saved="emit('saved')"
    />
  </AdminFormModal>
</template>
