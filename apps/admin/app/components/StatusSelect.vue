<script setup lang="ts" generic="Value extends string = string">
import StatusBadge from './StatusBadge.vue'

withDefaults(defineProps<{
  modelValue: Value
  items: { label: string, value: Value }[]
  size?: 'sm' | 'md' | 'lg'
}>(), { size: 'md' })

const emit = defineEmits<{ 'update:modelValue': [value: Value] }>()
</script>

<template>
  <USelect
    :model-value="modelValue as never"
    :items="items"
    :size="size"
    class="min-w-44 w-auto shrink-0"
    :ui="{ content: 'min-w-fit' }"
    @update:model-value="emit('update:modelValue', $event)"
  >
    <template #item-label="{ item }">
      <span v-if="item.value === 'all'">{{ item.label }}</span>
      <StatusBadge
        v-else
        :value="item.value"
        size="sm"
      />
    </template>
    <template #default="{ item }">
      <span v-if="!item || item.value === 'all'">{{ item?.label ?? '—' }}</span>
      <StatusBadge
        v-else
        :value="item.value"
        size="sm"
      />
    </template>
  </USelect>
</template>
