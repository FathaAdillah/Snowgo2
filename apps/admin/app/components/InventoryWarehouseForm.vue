<script setup lang="ts">
import type { paths } from '@snowego/api-types'
import type { InventoryAction, Warehouse } from '~/composables/useInventory'
import type { RemoteChoice } from '~/utils/labels'

const props = defineProps<{ warehouse?: Warehouse }>()
const emit = defineEmits<{ cancel: [], saved: [] }>()
const { can } = useAdminAuth()
const form = reactive({ code: props.warehouse?.code ?? '', name: props.warehouse?.name ?? '', district_code: props.warehouse?.district_code ?? '', address: props.warehouse?.address ?? '',
  sender_phone: props.warehouse?.sender_phone ?? '', sender_email: props.warehouse?.sender_email ?? '' })
const district = ref<RemoteChoice | RemoteChoice[] | undefined>(props.warehouse
  ? { value: props.warehouse.district_code, label: props.warehouse.district_name ?? props.warehouse.district_code }
  : undefined)
watch(district, (value) => {
  form.district_code = value && !Array.isArray(value) ? String(value.value) : ''
})
const districtChoice = (row: { code: string, name: string, parent_code?: string | null }): RemoteChoice => ({
  value: row.code, label: row.name, description: `${row.code}${row.parent_code ? ` · ${row.parent_code}` : ''}`
})
const promote = ref(false)
const useRajaOngkir = ref(!props.warehouse && can('geography.region.view'))
const rajaOngkir = ref<RemoteChoice>()
const showMap = ref(false)
const pinpoint = reactive({ latitude: String(props.warehouse?.latitude ?? ''), longitude: String(props.warehouse?.longitude ?? '') })
const invalidCoordinates = computed(() => {
  const latitude = pinpoint.latitude.trim()
  const longitude = pinpoint.longitude.trim()
  if (!latitude && !longitude) return false
  return !latitude || !longitude || !(Math.abs(Number(latitude)) <= 90 && Math.abs(Number(longitude)) <= 180)
})
function setPin(latitude: string, longitude: string) {
  Object.assign(pinpoint, { latitude, longitude })
}
const action = ref<InventoryAction>()
function submit() {
  const existing = props.warehouse
  if (!can(`inventory.warehouse.${existing ? 'update' : 'create'}`)) return
  if (invalidCoordinates.value || (useRajaOngkir.value ? !rajaOngkir.value : !form.district_code.trim())) return
  const coordinates = {
    latitude: pinpoint.latitude.trim() ? Number(pinpoint.latitude) : null,
    longitude: pinpoint.longitude.trim() ? Number(pinpoint.longitude) : null
  }
  if (existing) {
    const body: NonNullable<paths['/admin/warehouses/{id}']['patch']['requestBody']>['content']['application/json'] = {}
    for (const key of Object.keys(form) as (keyof typeof form)[]) {
      if (key === 'district_code' && useRajaOngkir.value) continue
      if (form[key].trim() !== (existing[key] ?? '')) body[key] = form[key].trim()
    }
    if (useRajaOngkir.value && rajaOngkir.value) body.rajaongkir_search_id = String(rajaOngkir.value.value)
    if (coordinates.latitude !== (existing.latitude ?? null) || coordinates.longitude !== (existing.longitude ?? null)) {
      Object.assign(body, coordinates)
    }
    if (promote.value && existing.active && !existing.is_default) body.is_default = true
    if (!Object.keys(body).length) return emit('cancel')
    action.value = { url: `${inventoryApi}/warehouses/${existing.id}`, method: 'PATCH', body, label: `Simpan perubahan gudang ${existing.code}${body.is_default ? ' dan jadikan gudang utama' : ''}?` }
  } else {
    const { district_code, ...fields } = form
    const location = useRajaOngkir.value && rajaOngkir.value ? { rajaongkir_search_id: String(rajaOngkir.value.value) } : { district_code }
    const body = { ...fields, ...location, ...coordinates, sender_phone: form.sender_phone.trim() || null, sender_email: form.sender_email.trim() || null,
      active: true, is_default: false } satisfies paths['/admin/warehouses']['post']['requestBody']['content']['application/json']
    action.value = { url: `${inventoryApi}/warehouses`, method: 'POST', body, label: `Buat gudang ${form.code}?` }
  }
}
</script>

<template>
  <AdminFormModal
    :open="true"
    :title="warehouse ? `Edit gudang ${warehouse.code}` : 'Tambah gudang aktif'"
    :description="warehouse ? warehouse.name : 'Gudang baru langsung aktif dan bisa menerima stok.'"
    :disabled="invalidCoordinates || (useRajaOngkir ? !rajaOngkir : !form.district_code.trim())"
    wide
    @update:open="!$event && emit('cancel')"
    @submit="submit"
  >
    <UFormField label="Kode gudang">
      <UInput
        v-model.trim="form.code"
        required
        pattern="[A-Za-z0-9_.\-]+"
        maxlength="32"
        class="w-full"
      />
    </UFormField>
    <UFormField label="Nama gudang">
      <UInput
        v-model.trim="form.name"
        required
        maxlength="120"
        class="w-full"
      />
    </UFormField>
    <UFormField
      label="Kecamatan gudang"
      hint="Pemetaan Shipping Delivery dilakukan dari daftar gudang setelah disimpan."
    >
      <WarehouseRajaOngkirSelect
        v-if="useRajaOngkir"
        v-model="rajaOngkir"
      />
      <RemoteSelect
        v-else-if="can('geography.region.view')"
        v-model="district"
        resource="regions"
        :choice="districtChoice"
        :query="{ kind: 'DISTRICT', active: '1' }"
        :initial="district && !Array.isArray(district) ? [district] : []"
        placeholder="Cari nama kecamatan gudang…"
      />
      <UInput
        v-else
        v-model.trim="form.district_code"
        required
        maxlength="48"
        class="w-full"
      />
      <UButton
        :label="useRajaOngkir ? 'Pilih dari wilayah toko' : 'Cari di RajaOngkir'"
        type="button"
        variant="link"
        size="xs"
        @click="useRajaOngkir = !useRajaOngkir"
      />
    </UFormField>
    <UFormField
      label="Telepon pengirim"
      hint="Nomor kontak gudang yang dapat dihubungi kurir."
    >
      <UInput
        v-model.trim="form.sender_phone"
        type="tel"
        maxlength="32"
        placeholder="Contoh: +6281234567890"
        class="w-full"
      />
    </UFormField>
    <UFormField
      label="Email pengirim"
      hint="Kontak pengiriman gudang, bukan alamat email notifikasi sistem."
    >
      <UInput
        v-model.trim="form.sender_email"
        type="email"
        maxlength="254"
        placeholder="gudang@toko.com"
        class="w-full"
      />
    </UFormField>
    <p class="text-sm text-muted sm:col-span-2">
      Untuk membuat AWB, lengkapi kontak dan pemetaan wilayah gudang.
      Jika kontak dikosongkan, konfigurasi kontak pengirim dari operator digunakan bila tersedia.
      Pemetaan wilayah berlaku untuk semua alamat pada kecamatan yang sama.
    </p>
    <UFormField
      label="Alamat"
      class="sm:col-span-2"
    >
      <UInput
        v-model.trim="form.address"
        required
        maxlength="255"
        class="w-full"
      />
    </UFormField>
    <UCheckbox
      v-if="warehouse?.active && !warehouse.is_default"
      v-model="promote"
      label="Jadikan gudang utama"
      class="sm:col-span-2"
    />
    <div class="space-y-2 sm:col-span-2">
      <UButton
        type="button"
        icon="i-lucide-map-pin"
        variant="outline"
        :label="showMap ? 'Tutup peta' : 'Pilih pin lokasi di peta'"
        :aria-expanded="showMap"
        @click="showMap = !showMap"
      />
      <template v-if="showMap">
        <p class="text-sm text-muted">
          Klik lokasi gudang di peta atau geser pin untuk mengisi kedua koordinat.
        </p>
        <WarehouseLocationMap
          :latitude="pinpoint.latitude"
          :longitude="pinpoint.longitude"
          @select="setPin"
        />
      </template>
    </div>
    <UFormField
      label="Latitude gudang"
      hint="Koordinat lintang, misalnya -7.3092114."
    >
      <UInput
        v-model="pinpoint.latitude"
        type="text"
        inputmode="decimal"
        class="w-full"
      />
    </UFormField>
    <UFormField
      label="Longitude gudang"
      hint="Koordinat bujur, misalnya 112.6837008. Isi bersama latitude."
    >
      <UInput
        v-model="pinpoint.longitude"
        type="text"
        inputmode="decimal"
        class="w-full"
      />
    </UFormField>
    <p
      v-if="invalidCoordinates"
      class="text-sm text-error sm:col-span-2"
      role="alert"
    >
      Isi lintang antara −90 dan 90 serta bujur antara −180 dan 180, atau kosongkan keduanya.
    </p>
    <ConfirmAdminAction
      v-if="action"
      :action="action"
      @cancel="action = undefined"
      @saved="emit('saved')"
    />
  </AdminFormModal>
</template>
