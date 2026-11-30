<script setup lang="ts">
import type { DirectoryPage, DirectorySource } from '~/composables/useDirectories'

const { source } = defineProps<{ source: DirectorySource }>()
const page = ref(1)
const { data, status, refresh } = useFetch<DirectoryPage>(() => `${inventoryApi}/${source.endpoint}`, { ...inventoryFetch, query: { page } })
const rows = computed(() => (data.value?.data ?? []).map(row => ({ ...row, id: 'id' in row ? row.id : row.number })))
</script>

<template>
  <InventoryListTable
    :title="source.title"
    :columns="source.columns"
    :rows="rows"
    :status="status"
    :meta="data?.meta"
    @page="page = $event"
    @retry="refresh()"
  />
</template>
