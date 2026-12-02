<script setup lang="ts" generic="Row extends Record<string, unknown>">
// Business composition around USelectMenu: searchable relationship picker backed by an admin list endpoint,
// so staff choose records by name instead of typing database IDs.
import type { RemoteChoice } from '~/utils/labels'

const props = withDefaults(defineProps<{
  /** Admin list path without the API prefix, such as `products`. */
  resource: string
  /** Maps an API row to a choice. */
  choice: (row: Row) => RemoteChoice
  /** Query parameter that carries the search term. */
  searchParam?: string
  query?: Record<string, string | number | undefined>
  placeholder?: string
  multiple?: boolean
  disabled?: boolean
  /** Choices known before the first search, such as the saved value of an edit form. */
  initial?: RemoteChoice[]
}>(), { searchParam: 'q', placeholder: 'Cari…' })
const model = defineModel<RemoteChoice | RemoteChoice[]>()
const search = ref('')
const term = ref('')
watch(search, (next, _, cleanup) => {
  const timer = setTimeout(() => {
    term.value = next.trim()
  }, 300)
  cleanup(() => clearTimeout(timer))
})
const params = computed(() => ({ per_page: 20, ...props.query, [props.searchParam]: term.value || undefined }))
const { data, status, refresh } = useFetch<{ data: Row[] }>(() => `${inventoryApi}/${props.resource}`, { ...inventoryFetch, query: params })
const choices = computed(() => {
  const loaded = (Array.isArray(data.value?.data) ? data.value.data : []).map(props.choice)
  const known = new Set(loaded.map(item => item.value))
  return [...loaded, ...(props.initial ?? []).filter(item => !known.has(item.value) && !term.value)]
})
</script>

<template>
  <div>
    <USelectMenu
      v-model="model as never"
      v-model:search-term="search"
      :items="choices"
      by="value"
      ignore-filter
      :multiple="multiple"
      :disabled="disabled"
      :loading="status === 'pending'"
      :placeholder="placeholder"
      :search-input="{ placeholder: 'Ketik untuk mencari…' }"
      class="w-full"
    >
      <template #empty>
        {{ status === 'error' ? 'Pilihan tidak dapat dimuat.' : 'Tidak ada hasil.' }}
      </template>
    </USelectMenu>
    <UButton
      v-if="status === 'error'"
      label="Coba lagi memuat pilihan"
      variant="link"
      size="xs"
      @click="refresh()"
    />
  </div>
</template>
