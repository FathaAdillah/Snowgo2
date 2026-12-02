<script setup lang="ts">
// Business composition: variants and SKUs are managed inside their product, never as a detached table.
import type { TableColumn } from '@nuxt/ui'
import type { paths } from '@snowego/api-types'
import type { InventoryAction } from '~/composables/useInventory'

type Page = paths['/admin/variants']['get']['responses'][200]['content']['application/json']
type Variant = Page['data'][number]
type Option = { id: number, name?: string, label?: string, code: string, attribute_id?: number, active: boolean }
const props = defineProps<{ product: { id: number, name: string } }>()
const emit = defineEmits<{ changed: [] }>()
const { can } = useAdminAuth()
const url = `${inventoryApi}/variants`
const { data, status, refresh } = useFetch<Page>(url, { ...inventoryFetch, query: computed(() => ({ product_id: props.product.id, per_page: 100 })) })
function lookup<T>(resource: string, permission: string) {
  return useFetch<{ data: T[] }>(`${inventoryApi}/${resource}`, {
    ...inventoryFetch, query: { per_page: 100, active: 1 }, immediate: can(permission), key: `options-${resource}`
  }).data
}
const units = lookup<Option>('units', 'geography.unit.view')
const attributes = lookup<Option>('attributes', 'catalog.attribute.view')
const values = lookup<Option>('attribute-values', 'catalog.attribute_value.view')
const unitItems = computed(() => (units.value?.data ?? []).map(unit => ({ value: String(unit.id), label: unit.name ?? unit.code })))
const valueLabel = (id: number) => values.value?.data.find(value => value.id === id)?.label
const optionText = (variant: Variant) => variant.attribute_value_ids.map(valueLabel).filter(Boolean).join(' · ') || 'Tanpa opsi'
const canCreate = computed(() => can('catalog.variant.create'))
const canUpdate = computed(() => can('catalog.variant.update'))
const canArchive = computed(() => canUpdate.value && can('catalog.variant.archive'))
const columns = computed<TableColumn<Variant>[]>(() => [
  { id: 'variant', header: 'Varian' },
  { accessorKey: 'sku', header: 'SKU' },
  { id: 'price', header: 'Harga Ready Stock' },
  { id: 'weight', header: 'Berat' },
  { accessorKey: 'active', header: 'Status' },
  ...(canUpdate.value ? [{ id: 'actions', header: 'Aksi' }] : [])
])

const open = ref(false)
const editing = ref<Variant>()
const blank = { sku: '', name: '', unit_id: '', rts_enabled: true, rts_price_amount: undefined as number | undefined, weight_g: undefined as number | undefined, length_mm: undefined as number | undefined, width_mm: undefined as number | undefined, height_mm: undefined as number | undefined }
const form = reactive({ ...blank })
const chosen = reactive<Record<number, string>>({})
const action = ref<InventoryAction>()
function edit(row?: Variant) {
  editing.value = row
  Object.assign(form, blank, row
    ? {
        sku: row.sku, name: row.name, unit_id: String(row.unit_id), rts_enabled: row.rts_enabled, rts_price_amount: row.rts_price_amount ?? undefined,
        weight_g: row.weight_g, length_mm: row.length_mm ?? undefined, width_mm: row.width_mm ?? undefined, height_mm: row.height_mm ?? undefined
      }
    : { unit_id: unitItems.value[0]?.value ?? '' })
  for (const attribute of attributes.value?.data ?? []) {
    const current = values.value?.data.find(value => value.attribute_id === attribute.id && row?.attribute_value_ids.includes(value.id))
    chosen[attribute.id] = current ? String(current.id) : 'none'
  }
  open.value = true
}
const valueItems = (attribute: number) => [
  { value: 'none', label: 'Tidak dipakai' },
  ...(values.value?.data ?? []).filter(value => value.attribute_id === attribute).map(value => ({ value: String(value.id), label: value.label ?? value.code }))
]
const valid = computed(() => !!form.sku.trim() && !!form.name.trim() && !!form.unit_id && (form.weight_g ?? 0) > 0 && (!form.rts_enabled || form.rts_price_amount != null))
function submit() {
  const row = editing.value
  const next: Record<string, unknown> = {
    sku: form.sku.trim(), name: form.name.trim(), unit_id: Number(form.unit_id), rts_enabled: form.rts_enabled,
    rts_price_amount: form.rts_price_amount ?? null, weight_g: form.weight_g,
    length_mm: form.length_mm ?? null, width_mm: form.width_mm ?? null, height_mm: form.height_mm ?? null,
    attribute_value_ids: Object.values(chosen).filter(value => value !== 'none').map(Number).sort((a, b) => a - b)
  }
  if (!row) {
    action.value = { url, method: 'POST', body: { ...next, product_id: props.product.id, active: true }, label: `Tambah varian ${next.sku} ke ${props.product.name}?` }
    return
  }
  const body = Object.fromEntries(Object.entries(next).filter(([key, value]) => {
    const old = row[key as keyof Variant]
    return Array.isArray(value) ? value.join() !== [...(old as number[])].sort((a, b) => a - b).join() : (old ?? null) !== value
  }))
  if (Object.keys(body).length) action.value = { url: `${url}/${row.id}`, method: 'PATCH', body, label: `Simpan perubahan varian ${row.sku}?` }
  else open.value = false
}
function toggle(row: Variant) {
  action.value = { url: `${url}/${row.id}`, method: 'PATCH', body: { active: !row.active }, label: `${row.active ? 'Arsipkan' : 'Aktifkan kembali'} varian ${row.sku}?` }
}
async function saved() {
  action.value = undefined
  open.value = false
  await refresh()
  emit('changed')
}
</script>

<template>
  <div>
    <InventoryListTable
      title="Varian dan SKU"
      :columns="columns"
      :rows="data?.data ?? []"
      :status="status"
      @retry="refresh()"
    >
      <template #filters>
        <p class="text-sm text-muted">
          Setiap varian memiliki SKU, harga dan berat sendiri. Produk membutuhkan minimal satu varian aktif untuk diterbitkan.
        </p>
        <UButton
          v-if="canCreate"
          icon="i-lucide-plus"
          label="Tambah varian"
          class="ms-auto"
          @click="edit()"
        />
      </template>
      <template #variant-cell="{ row }">
        <p class="font-medium text-highlighted">
          {{ row.original.name }}
        </p>
        <p class="text-xs text-muted">
          {{ optionText(row.original) }}
        </p>
      </template>
      <template #price-cell="{ row }">
        {{ row.original.rts_enabled ? formatRupiah(row.original.rts_price_amount) : 'Tidak dijual Ready Stock' }}
      </template>
      <template #weight-cell="{ row }">
        {{ formatWeight(row.original.weight_g) }}
      </template>
      <template #actions="{ item }">
        <AdminRowAction
          :label="`Ubah varian ${item.sku}`"
          icon="i-lucide-pencil"
          @click="edit(item)"
        />
        <AdminRowAction
          v-if="!item.active || canArchive"
          :label="`${item.active ? 'Arsipkan' : 'Aktifkan kembali'} varian ${item.sku}`"
          :icon="item.active ? 'i-lucide-archive' : 'i-lucide-archive-restore'"
          :color="item.active ? 'error' : 'neutral'"
          @click="toggle(item)"
        />
      </template>
    </InventoryListTable>
    <AdminFormModal
      v-model:open="open"
      wide
      :title="editing ? `Ubah varian ${editing.sku}` : 'Tambah varian'"
      :description="product.name"
      :disabled="!valid"
      @submit="submit"
    >
      <UFormField
        label="Nama varian"
        required
      >
        <UInput
          v-model="form.name"
          required
          maxlength="160"
          placeholder="Misal: Merah / L"
          class="w-full"
        />
      </UFormField>
      <UFormField
        label="SKU"
        required
        help="Kode unik stok. Tidak bisa diubah selama masih ada stok fisik."
      >
        <UInput
          v-model="form.sku"
          required
          maxlength="80"
          pattern="[A-Za-z0-9_.\-]+"
          class="w-full"
        />
      </UFormField>
      <UFormField
        v-for="attribute in attributes?.data ?? []"
        :key="attribute.id"
        :label="attribute.name"
      >
        <USelect
          v-model="chosen[attribute.id]"
          :items="valueItems(attribute.id)"
          class="w-full"
        />
      </UFormField>
      <UFormField
        label="Satuan"
        required
      >
        <USelect
          v-model="form.unit_id"
          :items="unitItems"
          placeholder="Pilih satuan"
          class="w-full"
        />
      </UFormField>
      <UFormField
        label="Berat (gram)"
        required
        help="Dipakai untuk menghitung ongkos kirim."
      >
        <UInputNumber
          v-model="form.weight_g"
          :min="1"
          class="w-full"
        />
      </UFormField>
      <UFormField
        label="Dimensi (mm)"
        help="Panjang × lebar × tinggi, opsional."
        class="sm:col-span-2"
      >
        <div class="grid grid-cols-3 gap-2">
          <UInputNumber
            v-model="form.length_mm"
            :min="1"
            placeholder="Panjang"
            aria-label="Panjang (mm)"
          />
          <UInputNumber
            v-model="form.width_mm"
            :min="1"
            placeholder="Lebar"
            aria-label="Lebar (mm)"
          />
          <UInputNumber
            v-model="form.height_mm"
            :min="1"
            placeholder="Tinggi"
            aria-label="Tinggi (mm)"
          />
        </div>
      </UFormField>
      <USwitch
        v-model="form.rts_enabled"
        label="Dijual sebagai Ready Stock"
        description="Matikan bila varian hanya dijual lewat Preorder."
        class="sm:col-span-2"
      />
      <UFormField
        v-if="form.rts_enabled"
        label="Harga Ready Stock (Rp)"
        required
      >
        <UInputNumber
          v-model="form.rts_price_amount"
          :min="0"
          :format-options="{ style: 'currency', currency: 'IDR', maximumFractionDigits: 0 }"
          class="w-full"
        />
      </UFormField>
    </AdminFormModal>
    <ConfirmAdminAction
      v-if="action"
      :action="action"
      @saved="saved"
      @cancel="action = undefined"
    />
  </div>
</template>
