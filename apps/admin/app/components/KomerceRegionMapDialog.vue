<script setup lang="ts">
type Region = { id: number, code: string, name: string, komerce_destination_id?: number | null, komerce_destination_label?: string | null }
type Destination = { id: string, label: string }
const props = defineProps<{ region: Region, warehouse?: { name: string, address: string, is_default: boolean } }>()
const emit = defineEmits<{ saved: [], cancel: [] }>()
const { csrf } = useAdminAuth()
const keyword = ref(props.region.name)
const destinations = ref<Destination[]>([])
const selected = ref<Destination>()
const loading = ref(false)
const saving = ref(false)
const notice = ref('')

const searched = ref('')
let request: AbortController | undefined
watch(keyword, () => {
  request?.abort()
  destinations.value = []
  selected.value = undefined
  searched.value = ''
  notice.value = ''
  loading.value = false
}, { flush: 'sync' })
onBeforeUnmount(() => request?.abort())

async function search() {
  const term = keyword.value.trim()
  if (term.length < 2 || saving.value) return
  request?.abort()
  const controller = new AbortController()
  request = controller
  selected.value = undefined
  destinations.value = []
  searched.value = ''
  loading.value = true
  notice.value = ''
  try {
    const response = await $fetch<{ data: Destination[] }>('/api/v1/admin/komerce-destinations', {
      query: { keyword: term }, signal: controller.signal
    })
    if (controller.signal.aborted) return
    searched.value = term
    destinations.value = response.data
  } catch (error) {
    if (!controller.signal.aborted) notice.value = authErrorMessage(error)
  } finally {
    if (!controller.signal.aborted) loading.value = false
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
    :title="warehouse ? 'Asal pengiriman gudang' : 'Pemetaan wilayah pengiriman'"
    :description="warehouse ? warehouse.name + ' / ' + region.name : region.name + ' (' + region.code + ')'"
    :dismissible="!saving"
    @update:open="open => { if (!open && !saving) emit('cancel') }"
  >
    <template #body>
      <div class="space-y-5">
        <div class="space-y-2 rounded-lg bg-elevated p-4">
          <p
            v-if="warehouse"
            class="text-sm"
          >
            {{ warehouse.address }}
          </p>
          <p class="text-sm font-semibold">
            Wilayah kirim saat ini
          </p>
          <p class="text-sm">
            {{ region.komerce_destination_label || 'Belum dipetakan' }}
          </p>
        </div>
        <p class="text-sm text-muted">
          {{ warehouse?.is_default ? 'Checkout memakai gudang utama ini sebagai asal perhitungan ongkir domestik.' : warehouse ? 'Tarif paket dihitung dari lokasi ini saat dispatcher memilih gudang ini.' : 'Lokasi Komerce ini digunakan saat menghitung tarif pengiriman.' }}
          Pemetaan berlaku untuk semua gudang dan alamat pengiriman di kecamatan {{ region.name }}.
        </p>
        <form @submit.prevent="search">
          <UFormField
            label="Cari lokasi di Komerce"
            description="Masukkan kelurahan, kecamatan, atau kode pos. Cocokkan hasilnya dengan alamat lengkap."
          >
            <div class="flex gap-2">
              <UInput
                v-model="keyword"
                class="min-w-0 flex-1"
                minlength="2"
                maxlength="120"
                required
                :disabled="saving"
              />
              <UButton
                type="submit"
                label="Cari"
                :loading="loading"
                :disabled="saving || keyword.trim().length < 2"
              />
            </div>
          </UFormField>
        </form>
        <p
          v-if="notice"
          role="alert"
          class="text-sm text-error"
        >
          {{ notice }}
        </p>
        <p
          v-if="loading"
          role="status"
          class="text-sm text-muted"
        >
          Mencari lokasi...
        </p>
        <p
          v-else-if="searched && !destinations.length"
          role="status"
          class="text-sm"
        >
          Lokasi untuk {{ searched }} belum ditemukan. Coba kode pos atau nama kelurahan.
        </p>
        <fieldset
          v-if="destinations.length"
          :disabled="saving"
          class="space-y-2"
        >
          <legend class="mb-2 text-sm font-medium">
            Pilih lokasi yang sesuai
          </legend>
          <div class="max-h-56 space-y-2 overflow-y-auto p-1">
            <label
              v-for="destination in destinations"
              :key="destination.id"
              class="flex cursor-pointer items-start gap-3 rounded-lg border border-default p-3 text-sm has-checked:border-primary focus-within:ring-2 focus-within:ring-primary"
            >
              <input
                v-model="selected"
                type="radio"
                name="komerce-location"
                :value="destination"
                class="mt-1"
              >
              {{ destination.label }}
            </label>
          </div>
        </fieldset>
      </div>
    </template>
    <template #footer>
      <div class="flex w-full flex-wrap justify-end gap-2">
        <UButton
          label="Batal"
          variant="outline"
          :disabled="saving"
          @click="emit('cancel')"
        />
        <UButton
          label="Simpan pemetaan"
          :disabled="!selected || loading"
          :loading="saving"
          @click="save"
        />
      </div>
    </template>
  </UModal>
</template>
