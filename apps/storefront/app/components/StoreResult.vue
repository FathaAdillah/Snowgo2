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
  <p
    v-if="!loaded && (status === 'pending' || status === 'idle')"
    role="status"
  >
    Memuat…
  </p>
  <p
    v-else-if="status === 'error'"
    role="alert"
  >
    Data belum dapat dimuat. <button
      type="button"
      @click="$emit('retry')"
    >
      Coba lagi
    </button>
  </p>
  <slot
    v-else-if="empty"
    name="empty"
  >
    <p>{{ emptyLabel }}</p>
  </slot>
  <slot v-else />
</template>
