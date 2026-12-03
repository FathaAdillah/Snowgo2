<script setup lang="ts">
defineProps<{ title: string, error?: boolean }>()
</script>

<template>
  <div
    class="state-note"
    :class="{ 'state-error': error }"
    :role="error ? 'alert' : 'status'"
  >
    <p>{{ title }}</p><slot />
  </div>
</template>
