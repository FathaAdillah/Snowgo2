<script setup lang="ts">
const props = defineProps<{ shipment: { id: number, tracking_number: string }, initial?: File }>()
const emit = defineEmits<{ close: [] }>()
const { can, csrf } = useAdminAuth()
const canList = can('foundation.file.view')
const file = ref<File | null>(props.initial ?? null)
const busy = ref(false)
const message = ref('')
const { data, refresh, status } = useFetch<{ data: { id: string, label: string, mime: string, status: string }[] }>(
  `${inventoryApi}/procurement-vendor-shipments/${props.shipment.id}/archive`, { ...inventoryFetch, immediate: canList })
let retryKey = crypto.randomUUID()
watch(file, () => {
  retryKey = crypto.randomUUID()
})
async function upload() {
  if (busy.value || !file.value) return
  busy.value = true
  message.value = ''
  try {
    const body = new FormData()
    body.set('file', file.value)
    body.set('owner_type', 'vendor_shipment')
    body.set('owner_ref', String(props.shipment.id))
    body.set('collection', 'vendor_receipt')
    await $fetch(`${inventoryApi}/files`, { method: 'POST', body, headers: { 'X-XSRF-TOKEN': await csrf(), 'Idempotency-Key': retryKey } })
    file.value = null
    message.value = 'Berkas diterima untuk pemindaian.'
    if (canList) await refresh()
  } catch (err) {
    message.value = authErrorMessage(err)
  } finally {
    busy.value = false
  }
}
onMounted(() => {
  if (props.initial) void upload()
})
</script>

<template>
  <UModal
    :open="true"
    :dismissible="!busy"
    :close="!busy"
    :title="`Arsip resi ${shipment.tracking_number}`"
    description="Arsip internal staf. Berkas baru dapat dibuka setelah lolos pemindaian."
    @update:open="v => { if (!v && !busy) emit('close') }"
  >
    <template #body>
      <div class="space-y-4">
        <template v-if="can('foundation.file.create') && can('procurement.batch.manage')">
          <UFileUpload
            v-model="file"
            accept="image/jpeg,image/png,image/webp,application/pdf"
            label="Pilih foto atau PDF resi"
            description="JPG, PNG, WebP atau PDF, maksimal 10 MB per berkas."
            :disabled="busy"
          />
          <UButton
            label="Unggah berkas"
            :loading="busy"
            :disabled="!file || file.size > 10485760"
            @click="upload"
          />
          <p
            v-if="file && file.size > 10485760"
            role="alert"
          >
            Berkas melebihi 10 MB.
          </p>
        </template>
        <p
          v-if="message"
          role="status"
        >
          {{ message }}
        </p>
        <template v-if="canList">
          <UButton
            variant="link"
            label="Perbarui status arsip"
            :loading="status === 'pending'"
            @click="refresh()"
          />
          <p
            v-if="status === 'error'"
            role="alert"
          >
            Arsip tidak dapat dimuat.
          </p>
          <p
            v-else-if="status === 'success' && !data?.data.length"
            class="text-muted"
          >
            Belum ada berkas untuk resi ini.
          </p>
          <FilePreview
            v-for="entry in data?.data"
            :id="entry.id"
            :key="entry.id"
            :label="entry.label"
            :status="entry.status"
            :mime="entry.mime"
          />
        </template>
      </div>
    </template>
  </UModal>
</template>
