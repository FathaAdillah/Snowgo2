<script setup lang="ts">
// Label–value pairs for detail views. Nuxt UI has no description-list component.
export interface DetailItem {
  label: string
  value?: string | number | null
  /** Named slot rendered instead of `value`. */
  slot?: string
}
withDefaults(defineProps<{ items: DetailItem[], columns?: 1 | 2 | 3 }>(), { columns: 2 })
</script>

<template>
  <dl
    class="grid gap-x-6 gap-y-4"
    :class="{ 'sm:grid-cols-2': columns >= 2, 'lg:grid-cols-3': columns === 3 }"
  >
    <div
      v-for="item in items"
      :key="item.label"
      class="min-w-0"
    >
      <dt class="text-xs font-medium text-muted">
        {{ item.label }}
      </dt>
      <dd class="mt-0.5 text-sm wrap-break-word text-highlighted">
        <slot
          v-if="item.slot && $slots[item.slot]"
          :name="item.slot"
        />
        <template v-else>
          {{ item.value === null || item.value === undefined || item.value === '' ? '—' : item.value }}
        </template>
      </dd>
    </div>
  </dl>
</template>
