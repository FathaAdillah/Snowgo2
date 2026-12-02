<script setup lang="ts">
import { warehouseAccess } from '~/composables/useAdminNavigation'
import type { Warehouse } from '~/composables/useInventory'

definePageMeta({ permission: warehouseAccess })
useHead({ title: 'Gudang · Snowego Admin' })
const { can } = useAdminAuth()
const editing = ref<Warehouse | 'new'>()
const list = useTemplateRef('list')
async function saved() {
  editing.value = undefined
  await list.value?.refresh()
}
</script>

<template>
  <AdminPage
    title="Gudang"
    description="Lokasi tempat stok fisik disimpan. Stok setiap produk dihitung per gudang."
  >
    <template
      v-if="can('inventory.warehouse.create')"
      #actions
    >
      <UButton
        label="Tambah Gudang"
        icon="i-lucide-plus"
        size="lg"
        @click="editing = 'new'"
      />
    </template>
    <InventoryWarehouseForm
      v-if="editing"
      :key="editing === 'new' ? 'new' : editing.id"
      :warehouse="editing === 'new' ? undefined : editing"
      @cancel="editing = undefined"
      @saved="saved"
    />
    <InventoryWarehouseList
      v-if="can('inventory.warehouse.view')"
      ref="list"
      @edit="editing = $event"
    />
  </AdminPage>
</template>
