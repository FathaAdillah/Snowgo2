<script setup lang="ts">
// Business composition around USelect: reason codes are system references; staff pick a readable reason for one domain.
import { reasonDefaults } from '~/utils/labels'

const props = defineProps<{ domain: string, placeholder?: string }>()
const model = defineModel<string>({ default: '' })
const { can } = useAdminAuth()
type Page = { data: { domain: string, code: string, label: string, active: boolean }[] }
const { data } = useFetch<Page>(`${inventoryApi}/reason-codes`, {
  ...inventoryFetch, query: { per_page: 100, active: 1 }, immediate: can('geography.reason.view'), key: 'reason-code-options'
})
const items = computed(() => {
  const live = (Array.isArray(data.value?.data) ? data.value.data : []).filter(row => row.domain === props.domain).map(row => ({ value: row.code, label: row.label }))
  return live.length ? live : Object.entries(reasonDefaults[props.domain] ?? {}).map(([value, label]) => ({ value, label }))
})
</script>

<template>
  <USelect
    v-model="model"
    :items="items"
    :placeholder="placeholder ?? 'Pilih alasan'"
    class="w-full"
  />
</template>
