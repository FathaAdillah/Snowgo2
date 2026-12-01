<script setup lang="ts">
type Region = { id: number, code: string, name: string, komerce_destination_id?: number | null, komerce_destination_label?: string | null }
type Destination = { id: string, label: string }
const props = defineProps<{ region: Region }>()
const emit = defineEmits<{ saved: [], cancel: [] }>()
const { csrf } = useAdminAuth()
const keyword = ref(props.region.name)
const destinations = ref<Destination[]>([])
const selected = ref<Destination>()
const loading = ref(false)
const saving = ref(false)
const notice = ref('')

async function search() {
  loading.value = true
  notice.value = ''
  try {
    const response = await $fetch<{ data: Destination[] }>('/api/v1/admin/komerce-destinations', {
      query: { keyword: keyword.value.trim() }
    })
    destinations.value = response.data
  } catch (error) {
    notice.value = authErrorMessage(error)
  } finally {
    loading.value = false
  }
}

async function save() {
  if (!selected.value || saving.value) return
  saving.value = true
  notice.value = ''
  try {
    await $fetch(`/api/v1/admin/regions/${props.region.id}/komerce-destination`, {
      method: 'PUT',
      body: { destination_id: selected.value.id, label: selected.value.label },
      headers: { 'X-XSRF-TOKEN': await csrf(), 'Idempotency-Key': crypto.randomUUID() }
    })
    emit('saved')
  } catch (error) {
    notice.value = authErrorMessage(error)
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <UModal
    :open="true"
    title="Pemetaan Komerce"
    :description="`${region.name} (${region.code})`"
    @update:open="open => { if (!open && !saving) emit('cancel') }"
  >
    <template #body>
      <form
        class="space-y-4"
        @submit.prevent="search"
      >
        <UFormField label="Cari wilayah Komerce">
          <div class="flex gap-2">
            <UInput
              v-model="keyword"
              class="min-w-0 flex-1"
              minlength="2"
              maxlength="120"
              required
            />
            <UButton
              type="submit"
              label="Cari"
              :loading="loading"
            />
          </div>
        </UFormField>
      </form>
      <p
        v-if="notice"
        role="alert"
        class="my-3 text-sm text-error"
      >
        {{ notice }}
      </p>
      <div
        v-if="destinations.length"
        class="my-4 max-h-72 space-y-2 overflow-auto"
      >
        <UButton
          v-for="destination in destinations"
          :key="destination.id"
          block
          variant="outline"
          :color="selected?.id === destination.id ? 'primary' : 'neutral'"
          :label="destination.label"
          @click="selected = destination"
        />
      </div>
      <div class="flex justify-end gap-2">
        <UButton
          label="Batal"
          variant="outline"
          @click="emit('cancel')"
        />
        <UButton
          label="Simpan pemetaan"
          :disabled="!selected"
          :loading="saving"
          @click="save"
        />
      </div>
    </template>
  </UModal>
</template>
