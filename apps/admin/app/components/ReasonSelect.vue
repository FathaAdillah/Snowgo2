<script setup lang="ts">
// Business composition around USelect: reason codes are system references; staff pick a readable reason for one domain.
import { reasonDefaults } from '~/utils/labels'

const props = defineProps<{ domain: string, placeholder?: string, requireActive?: boolean }>()
const model = defineModel<string>({ default: '' })
const { can } = useAdminAuth()
type Page = { data: { domain: string, code: string, label: string, active: boolean }[] }
const { data, status, refresh } = useFetch<Page>(`${inventoryApi}/reason-codes`, {
  ...inventoryFetch, query: { per_page: 100, active: 1 }, immediate: can('geography.reason.view'), key: 'reason-code-options'
})
const items = computed(() => {
  const live = (Array.isArray(data.value?.data) ? data.value.data : []).filter(row => row.domain === props.domain).map(row => ({ value: row.code, label: row.label }))
  return live.length || props.requireActive ? live : Object.entries(reasonDefaults[props.domain] ?? {}).map(([value, label]) => ({ value, label }))
})
watch(items, (choices) => {
  if (props.requireActive && model.value && !choices.some(choice => choice.value === model.value)) model.value = ''
}, { immediate: true })
</script>

<template>
  <USelect
    v-model="model"
    :items="items"
    :disabled="requireActive && !items.length"
    :loading="requireActive && status === 'pending'"
    :placeholder="placeholder ?? 'Pilih alasan'"
    class="w-full"
  />
  <p
    v-if="requireActive && !items.length && status !== 'pending'"
    class="text-sm text-muted"
    role="status"
  >
    {{ !can('geography.reason.view') ? 'Akun ini perlu izin melihat alasan.' : status === 'error' ? 'Daftar alasan gagal dimuat.' : 'Belum ada alasan aktif untuk invoice.' }}
    <UButton
      v-if="status === 'error' && can('geography.reason.view')"
      label="Muat ulang"
      variant="link"
      size="xs"
      @click="refresh()"
    />
  </p>
</template>
