<script setup lang="ts">
import type { paths } from '@snowego/api-types'

definePageMeta({ permission: 'admin.setting.view' })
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
const modeAreas = ['payment', 'shipping'] as const
const modeAction = ref<{ url: string, method: 'PUT', body: Record<string, unknown>, label: string }>()
const { action, ask, finish } = useCaseAction(base, async () => {
  edit.value = undefined
  await refresh()
})
const labels: Record<string, string> = { 'inventory.reservation_ttl_minutes': 'Durasi reservasi RTS (menit)', 'payment.verification_unlimited': 'Pemeriksaan pembayaran tanpa batas (1 = ya, 0 = pakai durasi)', 'payment.verification_hold_hours': 'Durasi pemeriksaan pembayaran (jam)', 'payment.late_review_days': 'Batas review pembayaran terlambat (hari, 0 = tanpa batas)', 'orders.dispatch_sla_hours': 'SLA kirim setelah lunas (jam)', 'returns.window_hours': 'Jendela pengajuan retur (jam)', 'orders.auto_complete_hours': 'Penundaan pesanan selesai (jam)' }
const columns = [{ accessorKey: 'label', header: 'Pengaturan' }, { accessorKey: 'value', header: 'Nilai' }, { accessorKey: 'minimum', header: 'Minimum' }, { accessorKey: 'maximum', header: 'Maksimum' }, { id: 'actions', header: 'Aksi' }]
function chooseMode(area: 'payment' | 'shipping', option: ModeOption) {
  const current = providerModes.value?.data[area]
  if (!can('admin.setting.manage') || !current || !option.ready || current.value === option.value) return
  modeAction.value = {
    url: `${modesBase}/${area}`,
    method: 'PUT',
    body: { value: option.value, revision: current.revision },
    label: `Ubah mode ${area === 'payment' ? 'pembayaran' : 'pengiriman'} menjadi ${option.label}?`
  }
}
function activeModeLabel(area: 'payment' | 'shipping') {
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
  <section class="space-y-5">
    <h1 class="text-2xl font-bold">
      Pengaturan Toko
    </h1>
    <UCard>
      <template #header>
        <h2 class="font-semibold">
          Integrasi provider
        </h2>
      </template>
      <div class="grid gap-4 lg:grid-cols-2">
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
    <InventoryListTable
      title="Batas waktu operasional"
      :columns="columns"
      :rows="(data?.data ?? []).map(r => ({ ...r, id: r.key, label: labels[r.key] }))"
      :status="status"
      @retry="refresh()"
    >
      <template #actions="{ item }">
        <AdminRowAction
          v-if="can('admin.setting.manage')"
          :label="`Ubah ${item.label ?? item.key}`"
          icon="i-lucide-pencil"
          @click="edit = item; value = item.value"
        />
      </template>
    </InventoryListTable>
    <form
      v-if="edit && can('admin.setting.manage')"
      class="flex items-end gap-2"
      @submit.prevent="ask('/' + edit.key, { value, revision: edit.revision }, 'Simpan ' + labels[edit.key], 'PUT')"
    >
      <UFormField :label="labels[edit.key]">
        <UInput
          v-model="value"
          required
          type="number"
          :min="edit.minimum"
          :max="edit.maximum"
        />
      </UFormField>
      <UButton
        label="Simpan"
        type="submit"
      /><UButton
        variant="outline"
        label="Batal"
        @click="edit = undefined; refresh()"
      />
    </form>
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
  </section>
</template>
