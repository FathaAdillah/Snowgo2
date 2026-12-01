<script setup lang="ts">
import { computed } from 'vue'
import { statusMeta } from '~/utils/status'

const props = withDefaults(defineProps<{
  value: string | boolean | null | undefined
  size?: 'xs' | 'sm' | 'md' | 'lg'
}>(), { size: 'sm' })

const meta = computed(() => statusMeta(props.value))
</script>

<template>
  <UBadge
    :color="meta.color"
    variant="subtle"
    :size="size"
    class="rounded-full"
    :title="value == null ? '' : String(value)"
  >
    {{ meta.label }}
  </UBadge>
</template>
