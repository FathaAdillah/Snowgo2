<script setup lang="ts">
defineProps<{ min?: number, max?: number, disabled?: boolean }>()
const qty = defineModel<number>({ required: true })
</script>

<template>
  <div class="stepper">
    <button
      type="button"
      aria-label="Kurangi jumlah"
      :disabled="disabled || qty <= (min ?? 1)"
      @click="qty--"
    >
      −
    </button>
    <input
      v-model.number="qty"
      aria-label="Jumlah unit"
      type="number"
      required
      :disabled="disabled"
      :min="min ?? 1"
      :max="max ?? 10000"
      step="1"
    >
    <button
      type="button"
      aria-label="Tambah jumlah"
      :disabled="disabled || qty >= (max ?? 10000)"
      @click="qty++"
    >
      +
    </button>
  </div>
</template>
