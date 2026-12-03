<script setup lang="ts">
import { ref, watch } from 'vue'

const props = defineProps<{ status: string, empty?: boolean, emptyLabel?: string }>()
defineEmits<{ retry: [] }>()
// Background refreshes keep loaded content (and in-progress uploads) mounted.
const loaded = ref(false)
watch(() => props.status, (value) => {
  if (value === 'success') loaded.value = true
}, { immediate: true })
</script>

<template>
  <BaseSkeleton
    v-if="!loaded && (status === 'pending' || status === 'idle')"
  />
  <BaseAlert
    v-else-if="status === 'error'"
    title="Data belum dapat dimuat."
    error
  >
    <BaseButton
      tone="secondary"
      type="button"
      @click="$emit('retry')"
    >
      Coba lagi
    </BaseButton>
  </BaseAlert>
  <slot
    v-else-if="empty"
    name="empty"
  >
    <p class="state-note">
      {{ emptyLabel }}
    </p>
  </slot>
  <slot v-else />
</template>
