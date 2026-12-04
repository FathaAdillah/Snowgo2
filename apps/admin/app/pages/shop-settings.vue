<script setup lang="ts">
import type { paths } from '@snowego/api-types'

definePageMeta({ permission: ['admin.setting.view', 'geography.unit.view', 'geography.tax.view'] })
type Page = paths['/admin/settings']['get']['responses'][200]['content']['application/json']
type Row = Page['data'][number]
type ModeOption = { value: string, label: string, ready: boolean, reasons: string[] }
type ProviderMode = { value: string, revision: number, options: ModeOption[] }
type ProviderModesPage = { data: { payment: ProviderMode, shipping: ProviderMode } }
const base = '/api/v1/admin/settings'
const modesBase = '/api/v1/admin/provider-modes'
const { can, refresh: refreshMe } = useAdminAuth()
const { data, status, refresh } = useFetch<Page>(base, inventoryFetch)
const { data: providerModes, status: modesStatus, refresh: refreshModes } = useFetch<ProviderModesPage>(modesBase, inventoryFetch)
const edit = ref<Row>()
const value = ref(0)
const tabs = computed(() => [
  ...(can('admin.setting.view') ? [{ label: 'Informasi & Operasional', value: 'informasi', icon: 'i-lucide-store', slot: 'informasi' as const }] : []),
  ...(can('geography.unit.view') ? [{ label: 'Satuan', value: 'satuan', icon: 'i-lucide-ruler', slot: 'satuan' as const }] : []),
  ...(can('geography.tax.view') ? [{ label: 'Konfigurasi Pajak', value: 'pajak', icon: 'i-lucide-receipt-percent', slot: 'pajak' as const }] : [])
])
const tab = useRouteTab(() => tabs.value.map(item => item.value))
const modeAreas = ['payment'] as const
const modeAction = ref<{ url: string, method: 'PUT', body: Record<string, unknown>, label: string }>()
const { action, ask, finish } = useCaseAction(base, async () => {
  edit.value = undefined
  await refresh()
})
const reviewModeKey = 'payment.verification_unlimited'
const rules: Record<string, { title: string, description: string, unit?: string }> = {
  'inventory.reservation_ttl_minutes': { title: 'Reservasi stok siap kirim', description: 'Berapa lama stok Ready to Ship ditahan untuk pembeli yang belum menyelesaikan pembayaran.', unit: 'menit' },
  'payment.verification_unlimited': { title: 'Mode pemeriksaan pembayaran', description: 'Tentukan apakah Finance memiliki tenggat untuk memeriksa bukti pembayaran.' },
  'payment.verification_hold_hours': { title: 'Durasi pemeriksaan', description: 'Waktu yang tersedia bagi Finance untuk memeriksa pembayaran saat mode pemeriksaan memakai tenggat.', unit: 'jam' },
  'payment.late_review_days': { title: 'Peninjauan pembayaran terlambat', description: 'Berapa lama setelah pembayaran kedaluwarsa Finance masih dapat memproses pemulihan dana masuk. Isi 0 untuk mengizinkan peninjauan kapan saja.', unit: 'hari' },
  'orders.dispatch_sla_hours': { title: 'Target pengiriman setelah lunas', description: 'Patokan bagi dispatcher untuk memantau pesanan lunas yang sudah melewati target pengiriman.', unit: 'jam' },
  'returns.window_hours': { title: 'Batas pengajuan retur', description: 'Waktu yang tersedia bagi pembeli untuk mengajukan retur setelah paket diterima.', unit: 'jam' },
  'orders.auto_complete_hours': { title: 'Penyelesaian pesanan otomatis', description: 'Waktu tunggu setelah paket diterima sebelum sistem menyelesaikan pesanan. Sistem juga menunggu masa pengajuan retur berakhir.', unit: 'jam' }
}
const reviewModes = [{ label: 'Tanpa tenggat', value: 1 }, { label: 'Gunakan durasi pemeriksaan', value: 0 }]
function displayValue(row: Row) {
  if (row.key === reviewModeKey) return reviewModes.find(mode => mode.value === row.value)?.label
  if (row.key === 'payment.late_review_days' && row.value === 0) return 'Tanpa batas waktu'
  return [row.value, rules[row.key]?.unit].filter(part => part !== undefined).join(' ')
}
function chooseMode(area: 'payment', option: ModeOption) {
  const current = providerModes.value?.data[area]
  if (!can('admin.setting.manage') || !current || !option.ready || current.value === option.value) return
  modeAction.value = {
    url: `${modesBase}/${area}`,
    method: 'PUT',
    body: { value: option.value, revision: current.revision },
    label: `Ubah mode ${area === 'payment' ? 'pembayaran' : 'pengiriman'} menjadi ${option.label}?`
  }
}
function activeModeLabel(area: 'payment') {
  const mode = providerModes.value?.data[area]
  return mode?.options.find(option => option.value === mode.value)?.label
}
async function savedMode() {
  modeAction.value = undefined
  await Promise.all([refreshModes(), refresh()])
  await refreshMe()
}
</script>

<template>
  <AdminPage
    title="Pengaturan Toko"
    description="Konfigurasi operasional toko: metode pembayaran dan kesiapan RajaOngkir, batas waktu, satuan produk, dan kelas pajak."
  >
    <UTabs
      v-model="tab"
      :items="tabs"
      :unmount-on-hide="true"
      class="w-full"
    >
      <template #informasi>
        <div class="space-y-5">
          <UCard>
            <template #header>
              <h2 class="font-semibold">
                Integrasi provider
              </h2>
            </template>
            <div class="grid gap-4 lg:grid-cols-2">
              <section class="space-y-2">
                <h3 class="font-medium">
                  Pengiriman · RajaOngkir
                </h3>
                <p class="text-sm">
                  Semua pengiriman baru menggunakan RajaOngkir. Tidak perlu memilih penyedia.
                </p>
                <p
                  v-if="providerModes?.data.shipping.options[0]?.ready"
                  class="text-sm"
                >
                  Konfigurasi pengiriman siap.
                </p>
                <p
                  v-for="reason in providerModes?.data.shipping.options[0]?.reasons"
                  :key="reason"
                  class="text-sm text-muted"
                >
                  {{ reason }}
                </p>
              </section>
              <div
                v-for="area in modeAreas"
                :key="area"
                class="space-y-3"
              >
                <div class="flex items-center justify-between gap-3">
                  <h3 class="font-medium">
                    {{ area === 'payment' ? 'Pembayaran' : 'Pengiriman' }}
                  </h3>
                  <UBadge
                    v-if="activeModeLabel(area)"
                    :label="activeModeLabel(area)"
                    color="primary"
                    variant="subtle"
                    class="rounded-full"
                  />
                </div>
                <p
                  v-if="modesStatus === 'pending'"
                  role="status"
                  class="text-sm text-muted"
                >
                  Memuat mode provider…
                </p>
                <div
                  v-else
                  role="radiogroup"
                  :aria-label="area === 'payment' ? 'Mode pembayaran' : 'Mode pengiriman'"
                  class="grid gap-2"
                >
                  <UButton
                    v-for="option in providerModes?.data[area].options ?? []"
                    :key="option.value"
                    :label="option.label"
                    :variant="providerModes?.data[area].value === option.value ? 'soft' : 'outline'"
                    color="neutral"
                    block
                    :disabled="!can('admin.setting.manage') || !option.ready || providerModes?.data[area].value === option.value"
                    @click="chooseMode(area, option)"
                  >
                    <template #leading>
                      <span
                        class="size-2 rounded-full"
                        :class="providerModes?.data[area].value === option.value ? 'bg-primary' : 'bg-muted'"
                      />
                    </template>
                  </UButton>
                  <p
                    v-for="option in (providerModes?.data[area].options ?? []).filter(item => !item.ready)"
                    :key="`${option.value}-reasons`"
                    class="text-xs text-muted"
                  >
                    {{ option.label }}: {{ option.reasons.join(' · ') }}
                  </p>
                </div>
              </div>
            </div>
          </UCard>
          <section
            aria-labelledby="operational-rules"
            class="space-y-3"
          >
            <h2
              id="operational-rules"
              class="font-semibold"
            >
              Aturan operasional
            </h2>
            <p
              v-if="status === 'pending'"
              role="status"
            >
              Memuat aturan operasional...
            </p>
            <div
              v-else-if="status === 'error'"
              role="alert"
            >
              Gagal memuat aturan operasional.
              <UButton
                label="Coba lagi"
                variant="outline"
                @click="refresh()"
              />
            </div>
            <p v-else-if="!data?.data.length">
              Belum ada aturan operasional.
            </p>
            <div
              v-else
              class="grid gap-4 lg:grid-cols-2"
            >
              <UCard
                v-for="row in data.data"
                :key="row.key"
              >
                <div class="space-y-3">
                  <h3 class="font-semibold">
                    {{ rules[row.key]?.title ?? row.key }}
                  </h3>
                  <p
                    v-if="rules[row.key]"
                    class="text-sm text-muted"
                  >
                    {{ rules[row.key]?.description }}
                  </p>
                  <form
                    v-if="edit?.key === row.key && can('admin.setting.manage')"
                    class="space-y-3"
                    @submit.prevent="ask('/' + row.key, { value, revision: edit.revision }, 'Simpan ' + (rules[row.key]?.title ?? row.key), 'PUT')"
                  >
                    <UFormField
                      v-if="row.key === reviewModeKey"
                      label="Mode pemeriksaan"
                    >
                      <USelect
                        v-model="value"
                        :items="reviewModes"
                        class="w-full"
                      />
                    </UFormField>
                    <UFormField
                      v-else
                      :label="rules[row.key]?.unit ?? 'Nilai'"
                      :hint="`Rentang ${row.minimum} sampai ${row.maximum}`"
                    >
                      <UInput
                        v-model="value"
                        type="number"
                        required
                        :min="row.minimum"
                        :max="row.maximum"
                      />
                    </UFormField>
                    <div class="flex gap-2">
                      <UButton
                        label="Simpan"
                        type="submit"
                      />
                      <UButton
                        label="Batal"
                        variant="outline"
                        @click="edit = undefined"
                      />
                    </div>
                  </form>
                  <div
                    v-else
                    class="flex flex-wrap items-center justify-between gap-2"
                  >
                    <span class="font-medium">{{ displayValue(row) }}</span>
                    <UButton
                      v-if="can('admin.setting.manage')"
                      label="Ubah"
                      :aria-label="`Ubah ${rules[row.key]?.title ?? row.key}`"
                      variant="outline"
                      color="neutral"
                      icon="i-lucide-pencil"
                      @click="edit = row; value = row.value"
                    />
                  </div>
                </div>
              </UCard>
            </div>
          </section>
          <ConfirmAdminAction
            v-if="action"
            :action="action"
            @cancel="action = undefined"
            @saved="finish"
          />
          <ConfirmAdminAction
            v-if="modeAction"
            :action="modeAction"
            @cancel="modeAction = undefined"
            @saved="savedMode"
          />
        </div>
      </template>
      <template #satuan>
        <ShopReferenceTable
          resource="units"
          grant="geography.unit"
          title="Satuan"
          description="Satuan jumlah produk (pcs, pak, gram, dan sebagainya) yang dipakai di varian dan stok."
        />
      </template>
      <template #pajak>
        <ShopReferenceTable
          resource="tax-classes"
          grant="geography.tax"
          title="Kelas pajak"
          rate
          description="Golongan tarif pajak yang ditempel ke produk. Isi tarif dalam persen; sistem menyimpannya sebagai basis poin (bps) — 1% sama dengan 100 bps."
        />
      </template>
    </UTabs>
  </AdminPage>
</template>
