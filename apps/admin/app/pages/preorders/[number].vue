<script setup lang="ts">
import type { paths } from '@snowego/api-types'
import type { InventoryAction } from '~/composables/useInventory'
import { formatDateTime, formatRupiah } from '~/utils/format'

type Detail = paths['/admin/preorder-campaigns/{number}']['get']['responses'][200]['content']['application/json']
type AllocPage = paths['/admin/preorder-campaigns/{number}/allocations']['get']['responses'][200]['content']['application/json']
type Step = { action: string, from: string[], label: string, icon: string }
definePageMeta({ permission: 'preorders.campaign.view', key: route => route.fullPath })
const { can } = useAdminAuth()
const { may } = useProcurement()
const route = useRoute()
const number = String(route.params.number)
const base = `${inventoryApi}/preorder-campaigns/${encodeURIComponent(number)}`
const { data, status, refresh } = useFetch<Detail>(base, inventoryFetch)
const row = computed(() => data.value?.data)
const allocPage = ref(1)
const { data: allocations, status: allocStatus } = useFetch<AllocPage>(`${base}/allocations`, { ...inventoryFetch, query: { page: allocPage } })

const customerPage = ref(1)
type Customers = paths['/admin/preorder-campaigns/{number}/customers']['get']['responses'][200]['content']['application/json']
const { data: customers, status: customerStatus, refresh: reloadCustomers } = useFetch<Customers>(`${base}/customers`, {
  ...inventoryFetch, immediate: can('orders.order.view'), query: { page: customerPage }
})

const steps: Step[] = [
  { action: 'SCHEDULE', from: ['DRAFT'], label: 'Jadwalkan', icon: 'i-lucide-calendar-clock' },
  { action: 'OPEN', from: ['SCHEDULED'], label: 'Buka', icon: 'i-lucide-door-open' },
  { action: 'CLOSE', from: ['OPEN'], label: 'Tutup', icon: 'i-lucide-lock' },
  { action: 'START_PROCUREMENT', from: ['CLOSED'], label: 'Mulai pengadaan', icon: 'i-lucide-shopping-bag' },
  { action: 'FULFILL', from: ['IN_PROCUREMENT'], label: 'Mulai pemenuhan', icon: 'i-lucide-package-check' },
  { action: 'COMPLETE', from: ['FULFILLING'], label: 'Selesaikan', icon: 'i-lucide-circle-check' },
  { action: 'CANCEL', from: ['DRAFT', 'SCHEDULED', 'OPEN', 'CLOSED', 'IN_PROCUREMENT', 'FULFILLING'], label: 'Batalkan', icon: 'i-lucide-ban' }
]
const total = (key: 'reserved_qty' | 'confirmed_qty') => (row.value?.variants ?? []).reduce((sum, v) => sum + v[key], 0)
function ready(action: string) {
  if (!row.value) return false
  const reserved = total('reserved_qty')
  const confirmed = total('confirmed_qty')
  if (action === 'START_PROCUREMENT') return reserved === 0 && confirmed > 0
  if (action === 'COMPLETE') return row.value.has_open_allocations === false
  if (action === 'CANCEL') return confirmed === 0 || row.value.status === 'IN_PROCUREMENT'
  return true
}
const available = computed(() => row.value ? steps.filter(s => s.from.includes(row.value!.status) && can('preorders.campaign.manage') && can(`preorders.campaign.${s.action.toLowerCase()}`) && ready(s.action)) : [])
const canEdit = computed(() => !!row.value && ['DRAFT', 'SCHEDULED'].includes(row.value.status) && can('preorders.campaign.manage') && can('preorders.campaign.update'))

const editing = ref(false)
watch(canEdit, (allowed) => {
  if (allowed && route.query.edit === '1') editing.value = true
}, { immediate: true })
const pending = ref<Step>()
const reason = ref('')
const note = ref('')
const action = ref<InventoryAction>()
function confirm() {
  if (!pending.value || !row.value) return
  const step = pending.value
  action.value = {
    url: `${base}/actions/${step.action}`, method: 'POST',
    body: { ...(reason.value && { reason_code: reason.value }), ...(note.value && { note: note.value }) },
    label: `${step.label} kampanye ${row.value.name}?`
  }
}
async function saved() {
  action.value = pending.value = undefined
  reason.value = note.value = ''
  await refresh()
}

const right = { class: { th: 'text-right', td: 'text-right' } }
const variantColumns = [
  { accessorKey: 'sku', header: 'Varian' },
  { accessorKey: 'unit_amount', header: 'Harga PO', meta: right },
  { accessorKey: 'deposit_unit_amount', header: 'DP/unit', meta: right },
  { accessorKey: 'quota', header: 'Kuota', meta: right },
  { accessorKey: 'reserved_qty', header: 'Ditahan', meta: right },
  { accessorKey: 'confirmed_qty', header: 'Terkonfirmasi', meta: right },
  { accessorKey: 'available_qty', header: 'Sisa', meta: right }
]
const allocColumns = [
  { accessorKey: 'order_number', header: 'Pesanan' },
  { accessorKey: 'name', header: 'Produk' },
  { accessorKey: 'qty', header: 'Jumlah', meta: right },
  { accessorKey: 'failed_qty', header: 'Gagal', meta: right },
  { accessorKey: 'status', header: 'Status' },
  { accessorKey: 'expires_at', header: 'Berlaku sampai' }
]
</script>

<template>
  <AdminPage
    :title="row ? `Kampanye ${row.name}` : `Kampanye ${number}`"
    :back="{ to: '/preorders', label: 'Daftar preorder' }"
  >
    <template
      v-if="row"
      #badges
    >
      <StatusBadge :value="row.status" />
    </template>
    <template
      v-if="row"
      #description
    >
      {{ row.number }} · {{ formatDateTime(row.starts_at) }} → {{ formatDateTime(row.ends_at) }}
    </template>
    <template
      v-if="canEdit || available.length || (row && ['IN_PROCUREMENT', 'FULFILLING'].includes(row.status) && may('create'))"
      #actions
    >
      <UButton
        v-if="row && ['IN_PROCUREMENT', 'FULFILLING'].includes(row.status) && may('create')"
        :to="{ path: '/procurement', query: { source: number } }"
        label="Buat batch dari kampanye ini"
      />
      <UButton
        v-if="canEdit"
        variant="outline"
        icon="i-lucide-pencil"
        label="Ubah kampanye"
        @click="editing = true"
      />
      <UButton
        v-for="step in available"
        :key="step.action"
        :icon="step.icon"
        :label="`${step.label} kampanye`"
        :color="step.action === 'CANCEL' ? 'error' : 'primary'"
        :variant="step.action === 'CANCEL' ? 'outline' : 'solid'"
        @click="pending = step; reason = note = ''"
      />
    </template>
    <UAlert
      v-if="status === 'error'"
      color="error"
      title="Kampanye tidak dapat dimuat."
      :actions="[{ label: 'Coba lagi', onClick: () => refresh() }]"
    />
    <p
      v-else-if="!row"
      role="status"
    >
      Memuat kampanye…
    </p>
    <template v-else>
      <UAlert
        v-if="row.status === 'FULFILLING' && row.has_open_allocations"
        color="info"
        variant="subtle"
        title="Pemenuhan pesanan masih berjalan"
        description="Kampanye dapat diselesaikan setelah seluruh alokasi pesanan selesai atau dilepas."
      />
      <div class="grid gap-6 lg:grid-cols-3">
        <div class="space-y-6 lg:col-span-2">
          <UCard>
            <template #header>
              <h2 class="font-semibold">
                Varian &amp; kuota
              </h2>
            </template>
            <UTable
              :data="row.variants"
              :columns="variantColumns"
            >
              <template #sku-cell="{ row: v }">
                <p class="font-medium">
                  {{ v.original.product ?? '—' }}{{ v.original.variant ? ` · ${v.original.variant}` : '' }}
                </p>
                <p class="text-xs text-muted">
                  {{ v.original.sku }}
                </p>
              </template>
              <template #unit_amount-cell="{ row: v }">
                {{ formatRupiah(v.original.unit_amount) }}
              </template>
              <template #deposit_unit_amount-cell="{ row: v }">
                {{ v.original.deposit_unit_amount == null ? '—' : formatRupiah(v.original.deposit_unit_amount) }}
              </template>
              <template #reserved_qty-header>
                <span class="inline-flex items-center justify-end gap-1">
                  Ditahan
                  <UTooltip text="Unit yang sudah masuk pesanan pelanggan tapi pembayarannya belum terkonfirmasi (alokasi).">
                    <UIcon
                      name="i-lucide-info"
                      class="size-4 text-muted"
                    />
                  </UTooltip>
                </span>
              </template>
            </UTable>
          </UCard>
          <UCard v-if="can('orders.order.view')">
            <template #header>
              <h2 class="font-semibold">
                Rekap pelanggan
              </h2>
            </template>
            <p
              v-if="customerStatus === 'pending'"
              role="status"
            >
              Memuat pelanggan...
            </p>
            <UButton
              v-else-if="customerStatus === 'error'"
              label="Coba muat ulang rekap"
              @click="reloadCustomers()"
            />
            <p
              v-else-if="!customers?.data.length"
              class="text-muted"
            >
              Belum ada pelanggan yang checkout.
            </p>
            <article
              v-for="(customer, index) in customers?.data"
              :key="index"
              class="space-y-3 border-b border-default py-4"
            >
              <h3 class="font-semibold">
                {{ customer.name || 'Pelanggan tanpa nama profil' }}
              </h3>
              <div
                v-for="order in customer.orders"
                :key="order.number"
                class="space-y-2 rounded-lg bg-elevated p-3"
              >
                <div class="flex flex-wrap items-center justify-between gap-2">
                  <NuxtLink
                    :to="`/orders/${order.number}`"
                    class="text-primary"
                  >{{ order.number }}</NuxtLink>
                  <span class="text-xs">Pembayaran <StatusBadge :value="order.payment_status" /></span>
                </div>
                <div
                  v-for="(item, n) in order.items"
                  :key="n"
                  class="flex items-center justify-between gap-3 text-sm"
                >
                  <div>
                    {{ item.name }}<p class="text-xs text-muted">
                      {{ [item.variant, item.sku].filter(Boolean).join(' / ') }}
                    </p>
                  </div>
                  <span class="shrink-0">{{ item.qty }} unit</span>
                </div>
              </div>
            </article>
            <UPagination
              v-if="customers && customers.meta.last_page > 1"
              v-model:page="customerPage"
              :total="customers.meta.total"
              :items-per-page="customers.meta.per_page"
            />
          </UCard>
          <UCard>
            <template #header>
              <h2 class="font-semibold">
                Alokasi pesanan
              </h2>
            </template>
            <p class="mb-3 text-sm text-muted">
              Alokasi adalah penjatahan kuota per pesanan pelanggan — ditahan saat checkout, terkonfirmasi setelah pembayaran diverifikasi.
            </p>
            <UTable
              :data="allocations?.data ?? []"
              :columns="allocColumns"
              :loading="allocStatus === 'pending'"
            >
              <template #name-cell="{ row: a }">
                {{ a.original.name ?? '—' }}<span
                  v-if="a.original.variant"
                  class="text-muted"
                > · {{ a.original.variant }}</span>
                <p class="text-xs text-muted">
                  {{ a.original.sku }}
                </p>
              </template>
              <template #status-cell="{ row: a }">
                <StatusBadge :value="a.original.status" />
              </template>
              <template #expires_at-cell="{ row: a }">
                {{ a.original.expires_at ? formatDateTime(a.original.expires_at) : '—' }}
              </template>
            </UTable>
            <div
              v-if="allocations && allocations.meta.last_page > 1"
              class="mt-3 flex justify-end"
            >
              <UPagination
                :page="allocPage"
                :total="allocations.meta.total"
                :items-per-page="allocations.meta.per_page"
                show-edges
                @update:page="allocPage = $event"
              />
            </div>
          </UCard>
        </div>
        <div class="space-y-6">
          <UCard>
            <template #header>
              <h2 class="font-semibold">
                Detail kampanye
              </h2>
            </template>
            <DetailList
              :columns="1"
              :items="[
                { label: 'Slug publik', value: row.slug },
                { label: 'Periode pesan', value: `${formatDateTime(row.starts_at)} → ${formatDateTime(row.ends_at)}` },
                { label: 'Estimasi siap', value: `${row.ready_eta_from} → ${row.ready_eta_to}` },
                { label: 'Estimasi kirim', value: `${row.ship_eta_from} → ${row.ship_eta_to}` },
                { label: 'Asal', value: row.origin },
                { label: 'Moda kirim', value: { AIR: 'Udara', SEA: 'Laut', OTHER: 'Lainnya' }[row.transport_mode] ?? row.transport_mode },
                { label: 'Skema bayar', value: { FULL_ONLY: 'Bayar penuh', DEPOSIT_ONLY: 'Wajib DP', FULL_OR_DEPOSIT: 'Penuh atau DP' }[row.payment_scheme] ?? row.payment_scheme }
              ]"
            />
          </UCard>
          <UCard>
            <template #header>
              <h2 class="font-semibold">
                Syarat &amp; ketentuan
              </h2>
            </template>
            <p class="whitespace-pre-wrap text-sm">
              {{ row.terms }}
            </p>
          </UCard>
        </div>
      </div>
    </template>
    <USlideover
      v-if="editing && row"
      :open="true"
      :title="`Ubah kampanye ${row.name}`"
      :ui="{ content: 'sm:max-w-3xl' }"
      @update:open="open => { if (!open) editing = false }"
    >
      <template #body>
        <PreorderCampaignForm
          :campaign="row"
          @cancel="editing = false"
          @saved="editing = false; refresh()"
        />
      </template>
    </USlideover>
    <UModal
      v-if="pending"
      :open="true"
      :title="`${pending.label} kampanye`"
      @update:open="open => { if (!open) pending = undefined }"
    >
      <template #body>
        <form
          class="space-y-4"
          @submit.prevent="confirm"
        >
          <UFormField
            v-if="pending.action === 'CANCEL'"
            label="Alasan pembatalan"
          >
            <ReasonSelect
              v-model="reason"
              domain="orders"
            />
          </UFormField>
          <UFormField label="Catatan (opsional)">
            <UTextarea
              v-model="note"
              maxlength="1000"
              class="w-full"
            />
          </UFormField>
          <div class="flex justify-end gap-2">
            <UButton
              variant="outline"
              color="neutral"
              label="Batal"
              @click="pending = undefined"
            />
            <UButton
              type="submit"
              :color="pending.action === 'CANCEL' ? 'error' : 'primary'"
              label="Tinjau tindakan"
            />
          </div>
        </form>
      </template>
    </UModal>
    <ConfirmAdminAction
      v-if="action"
      :action="action"
      @saved="saved"
      @cancel="action = undefined"
    />
  </AdminPage>
</template>
