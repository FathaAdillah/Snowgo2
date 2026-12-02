<script setup lang="ts">
// Business composition around UModal: every create/edit dialog shares title, native form submit and footer buttons.
withDefaults(defineProps<{
  title: string
  description?: string
  submitLabel?: string
  disabled?: boolean
  wide?: boolean
}>(), { submitLabel: 'Simpan' })
const open = defineModel<boolean>('open', { required: true })
const emit = defineEmits<{ submit: [] }>()
</script>

<template>
  <UModal
    v-model:open="open"
    :title="title"
    :description="description"
    :ui="{ content: wide ? 'sm:max-w-3xl' : 'sm:max-w-xl', footer: 'justify-end' }"
  >
    <template #body>
      <form
        id="admin-form-modal"
        class="grid gap-4 sm:grid-cols-2"
        @submit.prevent="emit('submit')"
      >
        <slot />
      </form>
    </template>
    <template #footer>
      <slot name="footer-start" />
      <UButton
        label="Batal"
        color="neutral"
        variant="outline"
        @click="open = false"
      />
      <UButton
        type="submit"
        form="admin-form-modal"
        :label="submitLabel"
        :disabled="disabled"
      />
    </template>
  </UModal>
</template>
