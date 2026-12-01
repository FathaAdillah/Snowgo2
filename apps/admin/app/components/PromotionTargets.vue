<script setup lang="ts">
import type { paths } from '@snowego/api-types'
import type { InventoryAction } from '~/composables/useInventory'

type Targets = paths['/admin/promotions/{id}/targets']['get']['responses'][200]['content']['application/json']['data']
const props = defineProps<{ id: number, name: string }>()
const emit = defineEmits<{ close: [] }>()
const url = `${inventoryApi}/promotions/${props.id}/targets`
const { data, status, refresh } = useFetch<{ data: Targets }>(url, inventoryFetch)
const draft = ref({ product_ids: '', category_ids: '', customer_ids: '', all: false, revision: '' })
watch(() => data.value?.data, (current) => {
  if (current) {
    draft.value = {
      product_ids: current.rule?.product_ids?.join(', ') ?? '', category_ids: current.rule?.category_ids?.join(', ') ?? '',
      customer_ids: current.rule?.customer_ids?.join(', ') ?? '', all: current.rule === null, revision: current.revision
    }
  }
}, { immediate: true })
const labels = { product_ids: 'ID produk', category_ids: 'ID kategori', customer_ids: 'ID pelanggan' }
const action = ref<InventoryAction>()
const problem = ref('')
function save() {
  if (status.value !== 'success' || !draft.value.revision) return
  problem.value = ''
  const filters: Record<string, number[]> = {}
  if (!draft.value.all) {
    for (const key of Object.keys(labels) as (keyof typeof labels)[]) {
      if (!draft.value[key].trim()) continue
      const parts = draft.value[key].split(',').map(p => p.trim())
      const ids = parts.map(Number)
      if (parts.length > 100 || parts.some(p => !/^[1-9]\d*$/.test(p)) || !ids.every(Number.isSafeInteger) || new Set(ids).size !== parts.length) {
        problem.value = `Periksa ${labels[key]}: masukkan maksimal 100 ID unik, dipisahkan koma.`
        return
      }
      filters[key] = ids
    }
    if (!Object.keys(filters).length) {
      problem.value = 'Pilih sedikitnya satu target, atau pilih semua barang dan pelanggan.'
      return
    }
  }
  action.value = {
    label: draft.value.all ? `Berlakukan ${props.name} untuk semua barang dan pelanggan?` : `Ganti target ${props.name}?`,
    method: 'PATCH', url, body: {
      revision: draft.value.revision, audience: draft.value.all ? 'ALL' : 'SELECTED', rule: draft.value.all ? null : { version: 1, ...filters }
    }
  }
}
</script>

<template>
  <UCard>
    <template #header>
      <h2 class="font-semibold">
        Target promosi: {{ name }}
      </h2>
    </template>
    <p v-if="status === 'pending'">
      Memuat target…
    </p>
    <UAlert
      v-else-if="status === 'error'"
      title="Target tidak dapat dimuat"
      :actions="[{ label: 'Coba lagi', onClick: () => refresh() }]"
    />
    <form
      v-else-if="draft.revision"
      class="grid gap-3"
      @submit.prevent="save"
    >
      <UCheckbox
        v-model="draft.all"
        label="Semua barang dan pelanggan"
      />
      <template v-if="!draft.all">
        <p>Produk atau kategori harus cocok. Jika ID pelanggan diisi, pelanggan juga harus cocok. Pisahkan ID dengan koma.</p>
        <nav
          aria-label="Cari ID target di tab baru"
          class="flex flex-wrap gap-3"
        >
          <ULink to="/directory/products" target="_blank">Cari ID produk</ULink>
          <ULink to="/directory/taxonomy" target="_blank">Cari ID kategori</ULink>
          <ULink to="/directory/customers" target="_blank">Cari ID pelanggan</ULink>
        </nav>
        <UFormField
          v-for="(label, key) in labels"
          :key="key"
          :label="label"
        >
          <UInput v-model="draft[key]" />
        </UFormField>
      </template>
      <p
        v-if="problem"
        role="alert"
      >
        {{ problem }}
      </p>
      <div class="flex gap-2">
        <UButton
          label="Tinjau target"
          type="submit"
        />
        <UButton
          label="Muat ulang target"
          variant="outline"
          @click="refresh()"
        />
      </div>
    </form>
    <UButton
      class="mt-3"
      label="Tutup"
      variant="ghost"
      @click="emit('close')"
    />
    <ConfirmAdminAction
      v-if="action"
      :action="action"
      @cancel="action = undefined"
      @saved="emit('close')"
    />
  </UCard>
</template>
