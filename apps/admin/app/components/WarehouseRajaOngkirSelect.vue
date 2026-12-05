<script setup lang="ts">
import type { paths } from '@snowego/api-types'
import type { RemoteChoice } from '~/utils/labels'

type Results = paths['/admin/warehouse-locations']['get']['responses'][200]['content']['application/json']
const selected = defineModel<RemoteChoice>()
const search = ref('')
const term = ref('')
watch(search, (value, _, cleanup) => {
  const timer = setTimeout(() => {
    term.value = value.trim()
  }, 300)
  cleanup(() => clearTimeout(timer))
})
const { data, status, refresh } = useAsyncData(useId(), async () => {
  if (term.value.length < 2) return []
  const response = await $fetch<Results>('/api/v1/admin/warehouse-locations', { query: { q: term.value }, retry: 0 })
  return response.data.map((row): RemoteChoice => ({ value: row.id, label: row.name, description: row.zip || undefined }))
}, { server: false, watch: [term], default: () => [] })
</script>

<template>
  <USelectMenu
    v-model="selected"
    v-model:search-term="search"
    :items="data"
    by="value"
    ignore-filter
    :loading="status === 'pending'"
    :search-input="{ placeholder: 'Ketik kecamatan atau kode pos…' }"
    placeholder="Cari wilayah RajaOngkir…"
    class="w-full"
  >
    <template #empty>
      {{ term.length < 2 ? 'Ketik minimal dua karakter.' : status === 'error' ? 'Daftar RajaOngkir tidak dapat dimuat.' : 'Wilayah tidak ditemukan.' }}
    </template>
  </USelectMenu>
  <UButton
    v-if="status === 'error'"
    label="Coba lagi memuat wilayah"
    variant="link"
    size="xs"
    @click="refresh()"
  />
</template>
