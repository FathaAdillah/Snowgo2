<script setup lang="ts">
import { operationAccess } from '~/composables/useAdminNavigation'

definePageMeta({ permission: operationAccess, key: route => route.fullPath })
useHead({ title: 'Penerimaan & Koreksi · Snowego Admin' })
const { can } = useAdminAuth()
const route = useRoute()
const initial = Number(route.query.level)
const initialLevel = Number.isInteger(initial) && initial > 0 && initial <= 2147483647 ? initial : undefined
const mode = ref<'receipt' | 'adjustment' | undefined>(initialLevel && can('inventory.adjustment.create') ? 'adjustment' : undefined)
const history = useTemplateRef('history')
const guide = ref(true)
async function saved() {
  const adjusted = mode.value === 'adjustment'
  mode.value = undefined
  if (adjusted) await history.value?.refresh()
}
</script>

<template>
  <AdminPage
    title="Penerimaan & Koreksi"
    description="Catat barang masuk atau selisih hasil penghitungan fisik."
  >
    <template #actions>
      <UButton
        v-if="can('inventory.receipt.create')"
        icon="i-lucide-plus"
        label="Terima Stok"
        @click="mode = 'receipt'"
      />
      <UButton
        v-if="can('inventory.adjustment.create')"
        icon="i-lucide-clipboard-pen"
        label="Koreksi Stok"
        variant="outline"
        @click="mode = 'adjustment'"
      />
    </template>
    <UAlert
      v-if="guide"
      color="neutral"
      variant="subtle"
      icon="i-lucide-info"
      title="Terima Stok dipakai saat barang baru datang ke gudang. Koreksi Stok dipakai saat jumlah di rak tidak sama dengan jumlah di sistem. Setiap perubahan tercatat permanen di Mutasi Stok."
      close
      @update:open="guide = $event"
    />
    <InventoryStockForm
      v-if="mode && can(mode === 'receipt' ? 'inventory.receipt.create' : 'inventory.adjustment.create')"
      :key="mode"
      :mode="mode"
      :initial-level="initialLevel"
      @cancel="mode = undefined"
      @saved="saved"
    />
    <InventoryAdjustmentList
      v-if="can('inventory.adjustment.view')"
      ref="history"
    />
  </AdminPage>
</template>
