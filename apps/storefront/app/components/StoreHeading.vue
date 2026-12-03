<script setup lang="ts">
defineProps<{ section: string, title: string, description?: string }>()
</script>

<template>
  <header class="store-heading">
    <span class="eyebrow">{{ section }}</span>
    <h1>{{ title }}</h1>
    <p v-if="description">
      {{ description }}
    </p>
  </header>
</template>
