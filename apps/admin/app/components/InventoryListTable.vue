<script setup lang="ts" generic="T extends { id: number | string }">
import { computed } from 'vue'
import type { TableColumn } from '@nuxt/ui'
import StatusBadge from './StatusBadge.vue'

const props = defineProps<{
  title: string
  rows: T[]
  columns: TableColumn<T>[]
  status: string
  meta?: { page: number, total: number, per_page: number }
}>()
const emit = defineEmits<{ retry: [], page: [page: number] }>()
const statusKeys = new Set([
  'status', 'payment_status', 'fulfillment_status', 'to_status', 'stage', 'kind', 'method',
  'resolution', 'payment_scheme', 'active', 'type', 'packing_status', 'pdf_status', 'order_status'
])
function columnKey(column: TableColumn<T>): string | undefined {
  const { accessorKey, id } = column as unknown as { accessorKey?: unknown, id?: unknown }
  const key = typeof accessorKey === 'string' ? accessorKey : id
  return typeof key === 'string' ? key : undefined
}
const statusColumns = computed(() => props.columns.map(columnKey).filter((key): key is string => !!key && statusKeys.has(key)))

function statusValue(row: T, key: string): string | boolean | null | undefined {
  const value = (row as unknown as Record<string, unknown>)[key]
  return typeof value === 'string' || typeof value === 'boolean' ? value : null
}
</script>

<template>
  <UCard :ui="{ body: 'p-3 sm:p-6' }">
    <div
      v-if="$slots.filters"
      class="mb-3 flex flex-wrap gap-2 border-b border-default pb-4"
    >
      <slot name="filters" />
    </div>
    <UAlert
      v-if="status === 'error'"
      color="error"
      :title="`${title} tidak dapat dimuat.`"
      :actions="[{ label: 'Coba lagi', onClick: () => emit('retry') }]"
    />
    <UTable
      v-else
      :caption="title"
      :columns="columns"
      :data="rows"
      :get-row-id="row => String(row.id)"
      :watch-options="{ deep: false }"
      :loading="status !== 'success'"
      :ui="{ th: 'py-4', td: 'py-3' }"
      empty="Tidak ada data yang cocok."
    >
      <template #loading>
        <span role="status">Memuat data…</span>
      </template>
      <template
        v-if="$slots.actions"
        #actions-cell="{ row }"
      >
        <div class="flex items-center gap-2">
          <slot
            name="actions"
            :item="row.original"
          />
        </div>
      </template>
      <template
        v-for="key in statusColumns"
        :key="key"
        #[`${key}-cell`]="{ row }"
      >
        <slot
          v-if="$slots[`${key}-cell`]"
          :name="`${key}-cell`"
          :row="row"
          :item="row.original"
        />
        <slot
          v-else-if="$slots[key]"
          :name="key"
          :item="row.original"
          :row="row"
        />
        <StatusBadge
          v-else
          :value="statusValue(row.original, key)"
        />
      </template>
    </UTable>
    <div
      v-if="status === 'success' && (meta?.total || $slots.cursor)"
      class="mt-4 flex flex-wrap items-center justify-end gap-3"
    >
      <UPagination
        v-if="meta && meta.total > 0"
        :page="meta.page"
        :items-per-page="meta.per_page"
        :total="meta.total"
        :sibling-count="1"
        show-controls
        first-icon="i-lucide-chevrons-left"
        prev-icon="i-lucide-chevron-left"
        next-icon="i-lucide-chevron-right"
        last-icon="i-lucide-chevrons-right"
        size="lg"
        :ui="{ item: 'min-w-9 justify-center', label: 'min-w-0' }"
        :aria-label="`Halaman ${title}`"
        @update:page="emit('page', $event)"
      />
      <slot name="cursor" />
    </div>
  </UCard>
</template>
