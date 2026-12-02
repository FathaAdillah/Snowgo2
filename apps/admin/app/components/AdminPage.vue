<script setup lang="ts">
// Business composition: one page frame (back link, title, description, primary actions) for every admin route.
// UPageHeader targets content pages and has no back-link or status slot, so this stays a thin wrapper.
import type { RouteLocationRaw } from 'vue-router'

const props = defineProps<{
  title: string
  description?: string
  back?: { to: RouteLocationRaw, label: string }
}>()
useHead({ title: () => `${props.title} · Snowego Admin` })
</script>

<template>
  <section class="min-w-0 space-y-6">
    <header class="space-y-2">
      <UButton
        v-if="back"
        :to="back.to"
        :label="back.label"
        icon="i-lucide-arrow-left"
        variant="link"
        color="neutral"
        size="sm"
        class="-ms-2.5"
      />
      <div class="flex flex-wrap items-start justify-between gap-3">
        <div class="min-w-0 space-y-1">
          <div class="flex flex-wrap items-center gap-2">
            <h1 class="text-2xl font-bold text-highlighted">
              {{ title }}
            </h1>
            <slot name="badges" />
          </div>
          <p
            v-if="description || $slots.description"
            class="text-sm text-muted"
          >
            <slot name="description">
              {{ description }}
            </slot>
          </p>
        </div>
        <div
          v-if="$slots.actions"
          class="flex flex-wrap items-center gap-2"
        >
          <slot name="actions" />
        </div>
      </div>
    </header>
    <slot />
  </section>
</template>
