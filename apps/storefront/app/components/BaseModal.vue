<script setup lang="ts">
import { useTemplateRef } from 'vue'

const props = defineProps<{ label: string, drawer?: boolean }>()
const dialog = useTemplateRef<HTMLDialogElement>('dialog')
function open() {
  dialog.value?.showModal()
}
function close() {
  dialog.value?.close()
}
defineExpose({ open, close })
</script>

<template>
  <dialog
    ref="dialog"
    :class="props.drawer ? 'catalog-drawer' : 'ui-modal'"
    :aria-label="label"
    @click="e => { if (e.target === dialog) close() }"
  >
    <div class="drawer-inner">
      <div class="section-title">
        <h2>{{ label }}</h2><BaseButton
          tone="secondary"
          @click="close"
        >
          Tutup
        </BaseButton>
      </div>
      <slot />
    </div>
  </dialog>
</template>
