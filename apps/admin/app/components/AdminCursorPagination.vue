<script setup lang="ts">
defineProps<{ title: string, page: number, count: number, hasNext: boolean }>()
defineEmits<{ previous: [], next: [] }>()
</script>

<template>
  <nav
    v-if="count || page > 1 || hasNext"
    :aria-label="`Halaman ${title}`"
    class="mt-4 flex flex-wrap items-center justify-between gap-3"
  >
    <p
      class="text-sm text-muted"
      aria-live="polite"
    >
      {{ count }} data di halaman ini
    </p>
    <div class="flex items-center gap-1">
      <UButton
        label="Sebelumnya"
        aria-label="Halaman sebelumnya"
        icon="i-lucide-chevron-left"
        :ui="{ label: 'sr-only' }"
        variant="outline"
        color="neutral"
        size="lg"
        :disabled="page <= 1"
        @click="$emit('previous')"
      />
      <span
        aria-current="page"
        class="rounded-md bg-primary/10 px-3 py-2 text-sm font-medium text-primary"
      ><span class="sr-only">Halaman </span>{{ page }}</span>
      <UButton
        label="Berikutnya"
        aria-label="Halaman berikutnya"
        icon="i-lucide-chevron-right"
        :ui="{ label: 'sr-only' }"
        variant="outline"
        color="neutral"
        size="lg"
        :disabled="!hasNext"
        @click="$emit('next')"
      />
    </div>
  </nav>
</template>
