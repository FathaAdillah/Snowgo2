<script setup lang="ts">
withDefaults(defineProps<{ tone?: 'primary' | 'secondary' | 'accent' | 'danger' | 'ghost', loading?: boolean, disabled?: boolean, type?: 'button' | 'submit' | 'reset' }>(), { tone: 'primary', type: 'button' })
</script>

<template>
  <button
    class="ui-button"
    :type="type"
    :data-tone="tone"
    :disabled="disabled || loading"
    :aria-busy="loading || undefined"
  >
    <slot />
  </button>
</template>
