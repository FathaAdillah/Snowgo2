<script setup lang="ts">
defineProps<{ page: number, last: number }>()
defineEmits<{ change: [page: number] }>()
</script>

<template>
  <nav
    v-if="last > 1"
    class="actions"
    aria-label="Halaman hasil"
  >
    <BaseButton
      tone="secondary"
      :disabled="page <= 1"
      @click="$emit('change', page - 1)"
    >
      Sebelumnya
    </BaseButton>
    <small>Halaman {{ page }} dari {{ last }}</small>
    <BaseButton
      tone="secondary"
      :disabled="page >= last"
      @click="$emit('change', page + 1)"
    >
      Berikutnya
    </BaseButton>
  </nav>
</template>
