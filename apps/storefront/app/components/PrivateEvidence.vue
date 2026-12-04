<script setup lang="ts">
const props = defineProps<{ owner: string, number: string, collection: string, accept?: string, locked?: boolean, initial?: { id: string, name: string | null, status: string } }>()
const emit = defineEmits<{ ready: [id: string], uploaded: [] }>()
const file = ref<File>()
const id = ref(props.initial?.id ?? '')
const scan = ref(props.initial?.status ?? '')
const { busy, problem, run } = useCustomerAction()
const scanning = computed(() => ['QUARANTINED', 'SCANNING'].includes(scan.value))
const uploading = computed(() => busy.value && !id.value)
const checking = computed(() => scanning.value && !problem.value)
let timer: ReturnType<typeof setTimeout> | undefined
let disposed = false
let delay = 1500
function updateStatus(status: string) {
  if (disposed) return
  scan.value = status
  emit('ready', status === 'READY' ? id.value : '')
  clearTimeout(timer)
  if (scanning.value) {
    timer = setTimeout(() => run(inspect), delay)
    delay = Math.min(delay * 1.5, 8000)
  }
}
async function inspect() {
  const current = id.value
  const result = await $fetch<StoreRead<'/files/{id}'>>('/api/v1/files/' + current, { retry: 0 })
  if (id.value === current) updateStatus(result.data.status)
}
function choose(event: Event) {
  clearTimeout(timer)
  delay = 1500
  file.value = (event.target as HTMLInputElement).files?.[0]
  id.value = ''
  scan.value = ''
  problem.value = ''
  emit('ready', '')
}
onMounted(() => {
  if (id.value) updateStatus(scan.value)
})
onBeforeUnmount(() => {
  disposed = true
  clearTimeout(timer)
})
async function upload() {
  if (!file.value) return
  const form = new FormData()
  form.append('file', file.value)
  form.append('collection', props.collection)
  form.append('owner_type', props.owner)
  form.append('owner_ref', props.number)
  const result = await customerWrite<{ data: { id: string, status: string } }>('/files', 'POST', form)
  id.value = result.data.id
  scan.value = result.data.status
  emit('uploaded')
  updateStatus(result.data.status)
}
</script>

<template>
  <div class="evidence">
    <label
      v-if="collection !== 'payment_proof' || !id || scan === 'REJECTED'"
      class="evidence-picker"
    >Pilih berkas
      <small v-if="collection === 'payment_proof'">JPG, PNG, WebP atau PDF, maksimal 10 MB.</small>
      <input
        type="file"
        :disabled="busy || locked"
        :accept="accept"
        @change="choose"
      >
    </label>
    <div
      v-if="id || uploading"
      class="file-status"
      :class="{ ready: scan === 'READY' }"
      role="status"
    >
      <span
        v-if="uploading || checking"
        class="file-spinner"
        aria-hidden="true"
      />
      <div>
        <strong v-if="uploading">Mengunggah berkas...</strong>
        <strong v-else-if="checking">Memeriksa keamanan berkas...</strong>
        <strong v-else-if="scan === 'READY'">Berkas siap dikirim</strong>
        <strong v-else-if="scan === 'REJECTED'">Berkas ditolak. Pilih berkas lain.</strong>
        <strong v-else>Status berkas perlu diperiksa kembali.</strong>
        <small>{{ file?.name || initial?.name }}</small>
      </div>
    </div>
    <button
      v-if="!id && file"
      type="button"
      :disabled="busy || locked"
      @click="run(upload)"
    >
      Unggah berkas
    </button>
    <button
      v-if="id && problem"
      type="button"
      :disabled="busy || locked"
      @click="run(inspect)"
    >
      Coba periksa kembali
    </button>
    <p
      v-if="problem"
      role="alert"
    >
      {{ problem }}
    </p>
  </div>
</template>

<style scoped>
.evidence { display:grid; gap:var(--s3); min-width:0; }
.evidence-picker { display:grid; gap:var(--s2); padding:var(--s4); border:1px dashed var(--control-border); border-radius:var(--radius-input); }
.evidence-picker input { width:100%; min-width:0; }
.file-status { display:flex; align-items:center; gap:var(--s3); padding:var(--s3) var(--s4); background:var(--ice); border-radius:var(--radius-input); overflow-wrap:anywhere; }
.file-status small { display:block; }
.file-status.ready { color:var(--success-ink); background:var(--mint); }
.file-spinner { flex:none; width:1.25rem; height:1.25rem; border:2px solid var(--control-border); border-top-color:var(--action); border-radius:50%; animation:spin .9s linear infinite; }
@keyframes spin { to { transform:rotate(360deg); } }
@media (prefers-reduced-motion:reduce) { .file-spinner { animation:none; } }
</style>
