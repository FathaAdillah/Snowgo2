<script setup lang="ts">
import type { paths } from '@snowego/api-types'
import type { InventoryAction } from '~/composables/useInventory'
import { statusMeta } from '~/utils/status'
import { formatDateTime, formatRupiah, localInputToIso } from '~/utils/format'

type Detail = paths['/admin/orders/{number}']['get']['responses'][200]['content']['application/json']
type Row = Detail['data']
type Item = Row['items'][number]
definePageMeta({ permission: 'orders.order.view', key: route => route.fullPath })
const { can } = useAdminAuth()
const number = String(useRoute().params.number)
const base = '/api/v1/admin/orders/' + encodeURIComponent(number)
const { data, status, refresh } = useFetch<Detail>(base, inventoryFetch)
const billingRevision = ref(0)
const row = computed(() => data.value?.data)

const timeline = computed(() => (row.value?.history ?? []).map(entry => ({
  title: `${dimensionLabel(entry.dimension)} → ${statusMeta(entry.to_status).label}`,
  date: formatDateTime(entry.occurred_at),
  icon: 'i-lucide-circle-dot'
})))
const dimensionLabel = (d: string) => ({ status: 'Status', payment_status: 'Pembayaran', fulfillment_status: 'Pengiriman' }[d] ?? d)
const batchStageLabel = (stage: string) => ({
  PENDING_PURCHASE: 'menunggu pembelian', PURCHASED: 'dibeli', SELLER_SHIPPED: 'dikirim penjual',
  AT_ORIGIN_WAREHOUSE: 'di gudang asal', INTERNATIONAL_TRANSIT: 'transit internasional',
  AT_DESTINATION_WAREHOUSE: 'tiba di gudang tujuan', IMPORT_FEE_ASSESSMENT: 'penilaian biaya impor',
  RECEIVED: 'diterima', FAILED: 'gagal'
} as Record<string, string>)[stage] ?? stage

const canCancel = computed(() => !!row.value && can('orders.order.manage') && can('orders.order.cancel') && row.value.status === 'PENDING_PAYMENT')
const canComplete = computed(() => !!row.value && can('orders.order.manage') && can('orders.order.complete') && row.value.status === 'CONFIRMED' && row.value.fulfillment_status === 'DELIVERED')
const balanceDue = ref('')
const balanceDueIso = computed(() => Date.parse(balanceDue.value) > Date.now() ? new Date(balanceDue.value).toISOString() : '')
const canIssueBalance = computed(() => can('invoicing.invoice.view') && can('invoicing.invoice.manage') && can('invoicing.invoice.issue'))
const canCharge = computed(() => !!row.value && row.value.status === 'CONFIRMED' && can('orders.order.manage') && can('orders.charge.propose'))

const action = ref<InventoryAction>()
const modal = ref<'cancel' | 'complete' | 'charge'>()
const reason = ref('')
const note = ref('')
const chargeType = ref('IMPORT_TAX')
const chargeTypes: Record<string, string> = { IMPORT_TAX: 'Pajak impor', INTERNATIONAL_SHIPPING: 'Ongkir internasional', SERVICE_FEE: 'Biaya layanan', DOMESTIC_SHIPPING: 'Ongkir domestik' }
const chargeItem = ref('')
const chargeQty = ref(1)
const chargeFee = ref<number>()
const chargeDesc = ref('')
const chargeQuote = ref('')
const chargeDue = ref('')
const itemChoices = computed(() => (row.value?.items ?? []).filter(i => i.id).map(i => ({ value: String(i.id), label: `${i.name}${i.variant ? ` · ${i.variant}` : ''}` })))
const chargePreview = computed(() => chargeType.value === 'DOMESTIC_SHIPPING' ? null : (chargeQty.value || 0) * (chargeFee.value || 0))
function open(which: 'cancel' | 'complete' | 'charge') {
  modal.value = which
  reason.value = note.value = chargeDesc.value = chargeQuote.value = chargeDue.value = chargeItem.value = ''
  chargeFee.value = undefined
  chargeQty.value = 1
}
const chargeValid = computed(() => Boolean(chargeDue.value && Date.parse(chargeDue.value)
  && (chargeType.value === 'DOMESTIC_SHIPPING' ? chargeQuote.value.trim() : chargeItem.value && chargeFee.value && chargeDesc.value.trim() && chargeQty.value >= 1)))
function submit() {
  if (!row.value) return
  if (modal.value === 'cancel' || modal.value === 'complete') {
    const next = modal.value === 'cancel' ? 'CANCEL' : 'COMPLETE'
    action.value = {
      url: `${base}/actions/${next}`, method: 'POST',
      body: { ...(reason.value && { reason_code: reason.value }), ...(note.value && { note: note.value }) },
      label: next === 'CANCEL' ? `Batalkan pesanan ${number} dan lepaskan stok yang ditahan?` : `Tandai pesanan ${number} selesai?`
    }
  } else if (modal.value === 'charge' && chargeValid.value) {
    action.value = {
      url: `${base}/charge-consents`, method: 'POST',
      body: {
        type: chargeType.value, expires_at: localInputToIso(chargeDue.value),
        ...(chargeType.value === 'DOMESTIC_SHIPPING'
          ? { quote_id: chargeQuote.value.trim() }
          : { order_item_id: chargeItem.value, qty: chargeQty.value, unit_amount: chargeFee.value, description: chargeDesc.value.trim() })
      },
      label: `Ajukan ${chargeTypes[chargeType.value]} ke pelanggan? Tagihan baru terbit hanya setelah pelanggan menyetujui.`
    }
  }
}
async function saved() {
  action.value = undefined
  modal.value = undefined
  billingRevision.value++
  await refresh()
}

const right = { class: { th: 'text-right', td: 'text-right' } }
const itemColumns = [
  { accessorKey: 'name', header: 'Produk' },
  { accessorKey: 'sku', header: 'SKU' },
  { accessorKey: 'qty', header: 'Jumlah', meta: right },
  { accessorKey: 'unit_amount', header: 'Harga', meta: right },
  { id: 'total', header: 'Total', meta: right }
]
const itemRows = computed(() => (row.value?.items ?? []).map((i, n) => ({ ...i, id: String(i.id ?? n) })))
</script>

<template>
  <AdminPage
    :title="`Pesanan ${number}`"
    :back="{ to: '/orders', label: 'Daftar pesanan' }"
  >
    <template #badges>
      <template v-if="row">
        <StatusBadge :value="row.method" />
        <StatusBadge :value="row.status" />
        <StatusBadge :value="row.payment_status" />
        <StatusBadge :value="row.fulfillment_status" />
      </template>
    </template>
    <template
      v-if="row"
      #description
    >
      Dibuat {{ formatDateTime(row.created_at) }} · {{ row.customer_name ?? 'Pelanggan' }} · Total {{ formatRupiah(row.total_amount) }}
    </template>
    <template
      v-if="canCancel || canComplete || canCharge"
      #actions
    >
      <UButton
        v-if="canCancel"
        color="error"
        variant="outline"
        label="Batalkan pesanan"
        icon="i-lucide-ban"
        @click="open('cancel')"
      />
      <UButton
        v-if="canComplete"
        label="Selesaikan pesanan"
        icon="i-lucide-circle-check"
        @click="open('complete')"
      />
      <UButton
        v-if="canCharge"
        variant="outline"
        label="Usulkan biaya tambahan"
        icon="i-lucide-receipt"
        @click="open('charge')"
      />
    </template>
    <UAlert
      v-if="status === 'error'"
      color="error"
      title="Detail pesanan tidak dapat dimuat."
      :actions="[{ label: 'Coba lagi', onClick: () => refresh() }]"
    />
    <p
      v-else-if="!row"
      role="status"
    >
      Memuat detail pesanan…
    </p>
    <template v-else>
      <div class="grid gap-6 lg:grid-cols-3">
        <div class="space-y-6 lg:col-span-2">
          <UCard>
            <template #header>
              <h2 class="font-semibold">
                Isi pesanan
              </h2>
            </template>
            <UTable
              :data="itemRows"
              :columns="itemColumns"
            >
              <template #name-cell="{ row: item }">
                <p class="font-medium">
                  {{ (item.original as Item).name ?? '—' }}
                </p>
                <p
                  v-if="(item.original as Item).variant"
                  class="text-xs text-muted"
                >
                  {{ (item.original as Item).variant }}
                </p>
              </template>
              <template #qty-cell="{ row: item }">
                {{ (item.original as Item).qty }}<span
                  v-if="(item.original as Item).cancelled_qty"
                  class="text-muted"
                > ({{ (item.original as Item).cancelled_qty }} dibatalkan)</span>
              </template>
              <template #unit_amount-cell="{ row: item }">
                {{ (item.original as Item).unit_amount == null ? '—' : formatRupiah((item.original as Item).unit_amount!) }}
              </template>
              <template #total-cell="{ row: item }">
                {{ (item.original as Item).unit_amount == null ? '—' : formatRupiah((item.original as Item).qty * (item.original as Item).unit_amount!) }}
              </template>
            </UTable>
          </UCard>
          <UCard v-if="row.charge_consents.length">
            <template #header>
              <h2 class="font-semibold">
                Persetujuan biaya tambahan
              </h2>
            </template>
            <p class="mb-3 text-sm text-muted">
              Biaya tambahan (misalnya pajak impor atau selisih ongkir) hanya ditagih setelah pelanggan menyetujuinya di etalase.
            </p>
            <ul class="space-y-3">
              <li
                v-for="consent in row.charge_consents"
                :key="consent.id"
              >
                <div class="flex flex-wrap items-center gap-2">
                  <StatusBadge :value="consent.status" />
                  <span class="text-sm font-medium">Revisi {{ consent.revision }} · {{ formatRupiah(consent.amount) }}</span>
                  <ULink
                    v-if="consent.invoice_number && can('invoicing.invoice.view')"
                    :to="`/invoices/${consent.invoice_number}`"
                    class="text-sm"
                  >
                    {{ consent.invoice_number }}
                  </ULink>
                </div>
                <p class="mt-1 text-xs text-muted">
                  Berlaku sampai {{ formatDateTime(consent.expires_at) }}
                </p>
                <ul class="mt-1 text-sm">
                  <li
                    v-for="(line, i) in consent.lines"
                    :key="i"
                  >
                    {{ line.description }} · {{ formatRupiah(line.amount) }}
                  </li>
                </ul>
              </li>
            </ul>
          </UCard>
          <UCard>
            <template #header>
              <h2 class="font-semibold">
                Riwayat status
              </h2>
            </template>
            <UTimeline
              :items="timeline"
              :ui="{ date: 'text-xs' }"
            />
          </UCard>
        </div>
        <div class="space-y-6">
          <UCard v-if="row.balance_preview">
            <template #header>
              <h2 class="font-semibold">
                Pelunasan setelah DP
              </h2>
            </template>
            <div class="space-y-3">
              <p class="text-sm">
                Sisa yang belum ditagih <strong>{{ formatRupiah(row.balance_preview.unbilled) }}</strong>
              </p>
              <div class="rounded-lg bg-elevated p-3">
                <p class="text-sm">
                  Dapat ditagih sekarang
                </p>
                <strong class="text-xl">{{ formatRupiah(row.balance_preview.billable) }}</strong>
              </div>
              <div
                v-if="row.balance_preview.unbilled > 0 && row.balance_preview.billable === 0"
                class="space-y-2 text-sm text-muted"
              >
                <p>
                  Pelunasan menunggu penerimaan unit lewat <strong>Batch Pengadaan</strong>. Penerimaan di menu Inventori tidak dihitung untuk order preorder.
                </p>
                <ul
                  v-if="row.balance_preview.pending_receipts?.length"
                  class="list-disc space-y-1 pl-5"
                >
                  <li
                    v-for="pending in row.balance_preview.pending_receipts"
                    :key="`${pending.sku}-${pending.batch_number ?? 'none'}`"
                  >
                    {{ pending.sku ?? 'Item' }} — sisa {{ pending.outstanding_qty }} unit belum diterima
                    <template v-if="pending.batch_number">
                      ·
                      <NuxtLink
                        :to="`/procurement/${pending.batch_number}`"
                        class="font-medium text-primary underline"
                      >Batch {{ pending.batch_number }}</NuxtLink>
                      <span v-if="pending.batch_stage"> (tahap {{ batchStageLabel(pending.batch_stage) }})</span>
                    </template>
                  </li>
                </ul>
                <p v-else>
                  Catat kedatangan dan penerimaan di Batch Pengadaan untuk membuka pelunasan.
                </p>
              </div>
              <p
                v-else
                class="text-sm text-muted"
              >
                Nominal dihitung dari unit yang diterima gudang, setelah memperhitungkan DP, diskon, pajak, dan pelunasan yang sudah ditagihkan.
              </p>
              <UFormField
                v-if="canIssueBalance && row.balance_preview.billable"
                label="Jatuh tempo pelunasan"
              >
                <UInput
                  v-model="balanceDue"
                  type="datetime-local"
                />
              </UFormField>
              <UButton
                v-if="canIssueBalance"
                label="Terbitkan invoice pelunasan"
                :disabled="!balanceDueIso || !row.balance_preview?.billable"
                @click="action = { method: 'POST', url: `${base}/invoices`, body: { purpose: 'BALANCE', due_at: balanceDueIso }, label: `Terbitkan pelunasan sebesar ${formatRupiah(row.balance_preview.billable)}?` }"
              />
            </div>
          </UCard>

          <UCard>
            <template #header>
              <h2 class="font-semibold">
                Pelanggan &amp; alamat
              </h2>
            </template>
            <template v-if="row.address">
              <DetailList
                :columns="1"
                :items="[
                  { label: 'Penerima', value: row.address.recipient },
                  { label: 'Telepon', value: row.address.phone },
                  { label: 'Alamat', value: [row.address.line1, row.address.line2, row.address.postal_code].filter(Boolean).join(', ') },
                  { label: 'Wilayah', value: [row.address.regions.district.name, row.address.regions.city.name, row.address.regions.province.name, row.address.regions.country.name].join(', ') }
                ]"
              />
            </template>
            <p
              v-else
              class="text-sm text-muted"
            >
              {{ row.customer_name ?? 'Pelanggan' }} · Alamat lengkap memerlukan izin akses data pelanggan (PII).
            </p>
          </UCard>
          <UCard>
            <template #header>
              <h2 class="font-semibold">
                Tagihan
              </h2>
            </template>
            <DetailList
              :columns="1"
              :items="[
                { label: 'Subtotal', value: row.subtotal_amount == null ? undefined : formatRupiah(row.subtotal_amount) },
                { label: 'Diskon', value: row.discount_amount == null ? undefined : formatRupiah(row.discount_amount) },
                { label: 'Pajak', value: row.tax_amount == null ? undefined : formatRupiah(row.tax_amount) },
                { label: 'Ongkir', value: row.shipping_amount == null ? undefined : formatRupiah(row.shipping_amount) },
                { label: 'Total', value: formatRupiah(row.total_amount) }
              ]"
            />
            <OrderBillingRecords
              v-if="can('invoicing.invoice.view')"
              kind="invoices"
              :order="number"
              :revision="billingRevision"
            />
            <OrderBillingRecords
              v-if="can('payments.payment.view')"
              kind="payments"
              :order="number"
              :revision="billingRevision"
            />
          </UCard>
          <UCard v-if="row.checkout_shipping || row.shipment_numbers.length">
            <template #header>
              <h2 class="font-semibold">
                Pengiriman
              </h2>
            </template>
            <DetailList
              v-if="row.checkout_shipping"
              :columns="1"
              :items="[
                { label: 'Layanan', value: `${row.checkout_shipping.carrier_label ?? '—'} · ${row.checkout_shipping.service_code ?? '—'}` },
                { label: 'Ongkir', value: formatRupiah(row.checkout_shipping.amount) },
                { label: 'Estimasi', value: `${row.checkout_shipping.estimated_days_from}–${row.checkout_shipping.estimated_days_to} hari` }
              ]"
            />
            <div
              v-if="can('shipping.shipment.view') && row.shipment_numbers.length"
              class="mt-3 flex flex-wrap gap-2"
            >
              <UButton
                v-for="shipment in row.shipment_numbers"
                :key="shipment"
                :label="shipment"
                size="xs"
                variant="outline"
                :to="{ path: '/shipping/packages', query: { shipment } }"
              />
            </div>
          </UCard>
        </div>
      </div>
    </template>
    <UModal
      v-if="modal === 'cancel' || modal === 'complete'"
      :open="true"
      :title="modal === 'cancel' ? 'Batalkan pesanan' : 'Selesaikan pesanan'"
      @update:open="open_ => { if (!open_) modal = undefined }"
    >
      <template #body>
        <form
          class="space-y-4"
          @submit.prevent="submit"
        >
          <UFormField
            label="Alasan"
            hint="Dicatat pada riwayat pesanan; wajib diisi bila diminta pelanggan."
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
              @click="modal = undefined"
            />
            <UButton
              type="submit"
              :color="modal === 'cancel' ? 'error' : 'primary'"
              :label="modal === 'cancel' ? 'Tinjau pembatalan' : 'Tinjau penyelesaian'"
            />
          </div>
        </form>
      </template>
    </UModal>
    <UModal
      v-if="modal === 'charge'"
      :open="true"
      title="Usulkan biaya tambahan"
      description="Biaya hanya ditagih ke pelanggan setelah pelanggan menyetujuinya di etalase — misalnya pajak impor atau selisih ongkir."
      @update:open="open_ => { if (!open_) modal = undefined }"
    >
      <template #body>
        <form
          class="space-y-4"
          @submit.prevent="submit"
        >
          <UFormField label="Jenis biaya">
            <USelect
              v-model="chargeType"
              :items="Object.entries(chargeTypes).map(([value, label]) => ({ value, label }))"
              class="w-full"
            />
          </UFormField>
          <template v-if="chargeType === 'DOMESTIC_SHIPPING'">
            <UFormField
              label="ID quote paket"
              required
              hint="Nominal mengikuti quote pengiriman yang sudah dihitung sistem."
            >
              <UInput
                v-model="chargeQuote"
                class="w-full"
              />
            </UFormField>
          </template>
          <template v-else>
            <UFormField
              label="Item pesanan"
              required
            >
              <USelect
                v-model="chargeItem"
                :items="itemChoices"
                class="w-full"
              />
            </UFormField>
            <div class="grid gap-3 sm:grid-cols-2">
              <UFormField label="Jumlah unit">
                <UInput
                  v-model.number="chargeQty"
                  type="number"
                  min="1"
                  class="w-full"
                />
              </UFormField>
              <UFormField label="Biaya per unit (Rp)">
                <UInput
                  v-model.number="chargeFee"
                  type="number"
                  min="1"
                  class="w-full"
                />
              </UFormField>
            </div>
            <UFormField label="Rincian biaya">
              <UInput
                v-model="chargeDesc"
                class="w-full"
              />
            </UFormField>
            <p
              v-if="chargePreview"
              class="text-sm text-muted"
            >
              Pratinjau total: {{ formatRupiah(chargePreview) }} (nominal akhir dihitung server).
            </p>
          </template>
          <UFormField
            label="Berlaku sampai"
            required
            hint="Pelanggan harus menyetujui sebelum tenggat ini."
          >
            <UInput
              v-model="chargeDue"
              type="datetime-local"
              class="w-full"
            />
          </UFormField>
          <div class="flex justify-end gap-2">
            <UButton
              variant="outline"
              color="neutral"
              label="Batal"
              @click="modal = undefined"
            />
            <UButton
              type="submit"
              label="Tinjau usulan"
              :disabled="!chargeValid"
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
