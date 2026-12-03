<script setup lang="ts">
defineProps<{ label: string, placeholder?: string }>()
const search = defineModel<string>({ required: true })
</script>

<template>
  <input
    v-model="search"
    type="search"
    :aria-label="label"
    :placeholder="placeholder"
    maxlength="120"
  >
</template>
