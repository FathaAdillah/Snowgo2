<script setup lang="ts">
// Business composition: private evidence is only reachable through a short-lived signed URL (API-FND-009).
import type { FileDownload } from '~/composables/useRequestOrders'

const props = defineProps<{ id: string, label?: string, status?: string, mime?: string }>()
const { can } = useAdminAuth()
const open = ref(false)
const url = ref('')
const notice = ref('')
const busy = ref(false)
const ready = computed(() => !props.status || props.status === 'READY')
const isImage = computed(() => !props.mime || props.mime.startsWith('image/'))
async function sign() {
  busy.value = true
  notice.value = ''
  try {
    const response = await $fetch<FileDownload>(`${inventoryApi}/files/${encodeURIComponent(props.id)}/download`, { cache: 'no-store' })
    return response.data.url
  } catch (error) {
    notice.value = authErrorMessage(error)
  } finally {
    busy.value = false
  }
}
async function preview() {
  const signed = await sign()
  if (!signed) return
  if (isImage.value) {
    url.value = signed
    open.value = true
  } else {
    window.open(signed, '_blank', 'noopener')
  }
}
</script>

<template>
  <div class="flex flex-wrap items-center gap-2">
    <UIcon
      :name="isImage ? 'i-lucide-image' : 'i-lucide-file-text'"
      class="size-4 shrink-0 text-muted"
    />
    <span class="text-sm">{{ label ?? 'Berkas bukti' }}</span>
    <StatusBadge
      v-if="status && !ready"
      :value="status"
    />
    <UButton
      v-if="ready && can('foundation.file.download')"
      :label="isImage ? 'Lihat' : 'Buka'"
      icon="i-lucide-eye"
      size="xs"
      color="neutral"
      variant="outline"
      :loading="busy"
      @click="preview"
    />
    <span
      v-if="notice"
      role="alert"
      class="text-xs text-error"
    >{{ notice }}</span>
    <UModal
      v-model:open="open"
      :title="label ?? 'Berkas bukti'"
      :ui="{ content: 'sm:max-w-3xl' }"
    >
      <template #body>
        <img
          :src="url"
          :alt="label ?? 'Berkas bukti'"
          class="mx-auto max-h-[70vh] rounded-md"
        >
      </template>
    </UModal>
  </div>
</template>
