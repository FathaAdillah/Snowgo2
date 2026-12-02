<script setup lang="ts">
import type { InvoiceDetail } from '~/composables/useInvoices'
import { invoiceMoney, invoicePurpose, invoicesApi } from '~/composables/useInvoices'
import { formatDateTime } from '~/utils/format'
import type { FileDownload } from '~/composables/useRequestOrders'

definePageMeta({ permission: 'invoicing.invoice.view', key: route => route.path })
const number = String(useRoute().params.number)
const url = `${invoicesApi}/${encodeURIComponent(number)}`
useHead({ title: `${number} · Invoice` })
const { data, status, refresh } = useFetch<InvoiceDetail>(url, inventoryFetch)
const invoice = computed(() => data.value?.data)
const { can } = useAdminAuth()
const may = (action: string) => can('invoicing.invoice.manage') && can(`invoicing.invoice.${action}`)
const mutable = computed(() => !!invoice.value && ['PENDING_PAYMENT', 'CONFIRMED'].includes(invoice.value.order_status))
const canVoid = computed(() => mutable.value && invoice.value?.status === 'ISSUED' && may('void'))
const canIssue = computed(() => mutable.value && invoice.value?.status === 'VOID' && !invoice.value.replaced_by_invoice_number && may('issue'))
const canRevise = computed(() => invoice.value?.order_status === 'CONFIRMED' && invoice.value.status === 'ISSUED' && Date.parse(invoice.value.due_at) < Date.now() && may('revise_due'))
const reason = ref('')
const itemRef = ref('')
const chargeType = ref('IMPORT_TAX')
const qty = ref(1)
const fee = ref<number>()
const description = ref('')
const quote = ref('')
const due = ref('')
const dueIso = computed(() => due.value && Number.isFinite(Date.parse(due.value)) ? new Date(due.value).toISOString() : '')
const error = ref('')
const action = ref<{ method: 'POST', url: string, label: string, body?: Record<string, unknown> }>()
const chargeLabels: Record<string, string> = { IMPORT_TAX: 'Pajak impor', INTERNATIONAL_SHIPPING: 'Ongkir internasional', SERVICE_FEE: 'Biaya layanan', DOMESTIC_SHIPPING: 'Ongkir domestik' }
const chargePreview = computed(() => chargeType.value === 'DOMESTIC_SHIPPING' ? undefined : (qty.value > 0 && fee.value ? formatRupiah(qty.value * fee.value) : undefined))
async function download() {
  error.value = ''
  try {
    const response = await $fetch<FileDownload>(`${url}/pdf`, { cache: 'no-store' })
    window.location.assign(response.data.url)
  } catch (err) { error.value = authErrorMessage(err) }
}
async function saved() {
  action.value = undefined
  reason.value = due.value = ''
  await refresh()
}
const right = { class: { th: 'text-right', td: 'text-right' } }
const itemColumns = [
  { accessorKey: 'description', header: 'Uraian' },
  { accessorKey: 'qty', header: 'Jumlah', meta: right },
  { accessorKey: 'amount', header: 'Nilai', meta: right }
]
</script>

<template>
  <AdminPage
    :title="`Invoice ${number}`"
    :back="{ to: '/invoices', label: 'Daftar invoice' }"
    description="Invoice void tidak dihapus: terbitkan invoice pengganti agar riwayat tagihan tetap tercatat."
  >
    <template
      v-if="invoice"
      #badges
    >
      <StatusBadge :value="invoice.status" />
      <UBadge
        variant="subtle"
        color="neutral"
      >
        {{ invoicePurpose[invoice.purpose] }}
      </UBadge>
    </template>
    <UAlert
      v-if="status === 'error'"
      color="error"
      title="Invoice tidak dapat dimuat."
      :actions="[{ label: 'Coba lagi', onClick: () => refresh() }]"
    />
    <p
      v-else-if="!invoice"
      role="status"
    >
      Memuat tagihan…
    </p>
    <template v-else>
      <div class="grid gap-6 lg:grid-cols-3">
        <div class="space-y-6 lg:col-span-2">
          <UCard>
            <template #header>
              <div class="flex items-center justify-between">
                <h2 class="font-semibold">
                  Dokumen tagihan
                </h2>
                <ULink
                  :to="`/orders/${invoice.order_number}`"
                  class="text-sm"
                >
                  Pesanan {{ invoice.order_number }}
                </ULink>
              </div>
            </template>
            <DetailList
              :items="[
                { label: 'Diterbitkan', value: formatDateTime(invoice.issued_at) },
                { label: 'Jatuh tempo', value: formatDateTime(invoice.due_at) }
              ]"
            />
            <UTable
              class="mt-4"
              :data="invoice.items"
              :columns="itemColumns"
              :get-row-id="item => `${item.description}-${item.order_item_id ?? ''}`"
            >
              <template #amount-cell="{ row }">
                {{ invoiceMoney(row.original.amount) }}
              </template>
            </UTable>
            <div class="mt-4 flex justify-end">
              <DetailList
                :columns="1"
                :items="[
                  { label: 'Subtotal', value: invoiceMoney(invoice.subtotal_amount) },
                  { label: 'Diskon', value: invoiceMoney(invoice.discount_amount) },
                  { label: 'Pajak', value: invoiceMoney(invoice.tax_amount) },
                  { label: 'Ongkir', value: invoiceMoney(invoice.shipping_amount) },
                  { label: 'Total tagihan', value: invoiceMoney(invoice.total_amount) }
                ]"
              />
            </div>
            <div class="mt-2 flex flex-wrap gap-2">
              <UButton
                v-if="invoice.replaces_invoice_number"
                variant="link"
                :to="`/invoices/${invoice.replaces_invoice_number}`"
                :label="`Menggantikan ${invoice.replaces_invoice_number}`"
              />
              <UButton
                v-if="invoice.replaced_by_invoice_number"
                variant="link"
                :to="`/invoices/${invoice.replaced_by_invoice_number}`"
                :label="`Lihat invoice pengganti ${invoice.replaced_by_invoice_number}`"
              />
            </div>
          </UCard>
          <UCard>
            <template #header>
              <h2 class="font-semibold">
                Dokumen PDF
              </h2>
            </template>
            <div class="flex flex-wrap items-center gap-3">
              <StatusBadge :value="invoice.pdf_status" />
              <UButton
                v-if="invoice.pdf_ready && can('invoicing.invoice.download') && can('foundation.file.view') && can('foundation.file.download')"
                label="Unduh PDF privat"
                icon="i-lucide-download"
                @click="download"
              />
              <UButton
                v-if="!invoice.pdf_ready"
                variant="outline"
                label="Perbarui status"
                @click="refresh()"
              />
              <UButton
                v-if="invoice.pdf_status === 'FAILED' && may('retry_pdf')"
                label="Ulangi pembuatan PDF"
                @click="action = { method: 'POST', url: `${url}/pdf-requests`, label: `Buat ulang PDF ${number}` }"
              />
            </div>
            <UAlert
              v-if="error"
              class="mt-3"
              color="error"
              :title="error"
            />
          </UCard>
          <UCard v-if="canVoid || canRevise || canIssue">
            <template #header>
              <h2 class="font-semibold">
                Pembatalan dan penggantian
              </h2>
            </template>
            <div class="flex flex-wrap items-end gap-3">
              <UFormField
                v-if="invoice.status === 'ISSUED'"
                label="Alasan"
              >
                <ReasonSelect
                  v-model="reason"
                  domain="invoicing"
                />
              </UFormField>
              <UFormField
                v-if="canIssue || canRevise"
                label="Jatuh tempo baru (waktu perangkat)"
              >
                <UInput
                  v-model="due"
                  type="datetime-local"
                />
              </UFormField>
              <UButton
                v-if="canVoid"
                color="error"
                label="Batalkan invoice (void)"
                :disabled="!reason.trim()"
                @click="action = { method: 'POST', url: `${url}/voids`, label: `Batalkan ${number} dengan alasan ${reason}`, body: { reason_code: reason.trim() } }"
              />
              <UButton
                v-if="canRevise"
                label="Revisi jatuh tempo"
                :disabled="!dueIso || !reason.trim()"
                @click="action = { method: 'POST', url: `${url}/due-date-revisions`, label: `Ganti ${number} dengan tagihan jatuh tempo ${due}`, body: { due_at: dueIso, reason_code: reason.trim() } }"
              />
              <UButton
                v-if="canIssue"
                label="Terbitkan pengganti"
                :disabled="!dueIso"
                @click="action = { method: 'POST', url: `/api/v1/admin/orders/${invoice.order_number}/invoices`, label: `Terbitkan pengganti ${number} dengan nominal yang sama, jatuh tempo ${due}`, body: { purpose: invoice.purpose, due_at: dueIso, replaces_invoice_number: number } }"
              />
            </div>
          </UCard>
        </div>
        <div class="space-y-6">
          <UCard v-if="invoice.order_status === 'CONFIRMED' && (may('issue') || may('credit_adjust') || (can('orders.order.view') && can('orders.order.manage') && can('orders.charge.propose')))">
            <template #header>
              <h2 class="font-semibold">
                Termin dan biaya tambahan
              </h2>
            </template>
            <p class="mb-3 text-sm text-muted">
              Biaya tambahan diajukan sebagai persetujuan biaya: pelanggan menyetujui dulu, lalu tagihan baru terbit otomatis.
            </p>
            <div class="flex flex-col gap-3">
              <UFormField
                label="Batas waktu persetujuan"
                hint="Batas waktu pelanggan merespons usulan biaya (waktu perangkat)."
              >
                <UInput
                  v-model="due"
                  type="datetime-local"
                />
              </UFormField>
              <UButton
                v-if="invoice.purpose === 'DEPOSIT' && invoice.status === 'PAID' && may('issue')"
                label="Tagih saldo barang diterima"
                :disabled="!dueIso"
                @click="action = { method: 'POST', url: `/api/v1/admin/orders/${invoice.order_number}/invoices`, body: { purpose: 'BALANCE', due_at: dueIso }, label: 'Hitung sisa setelah DP untuk unit diterima yang belum ditagih' }"
              />
              <UFormField label="Item pesanan">
                <USelect
                  v-model="itemRef"
                  :items="invoice.items.filter(x => x.order_item_id).map(x => ({ label: x.description, value: x.order_item_id! }))"
                  class="w-full"
                />
              </UFormField>
              <template v-if="invoice.status === 'ISSUED' && invoice.purpose === 'BALANCE' && may('credit_adjust')">
                <UFormField label="Alasan koreksi">
                  <ReasonSelect
                    v-model="reason"
                    domain="invoicing"
                  />
                </UFormField>
                <UButton
                  label="Koreksi shortage"
                  :disabled="!itemRef || !reason"
                  @click="action = { method: 'POST', url: `/api/v1/admin/orders/${invoice.order_number}/credit-adjustments`, body: { invoice_number: invoice.number, order_item_id: itemRef, reason_code: reason }, label: 'Batalkan dan hitung ulang cakupan invoice akibat shortage' }"
                />
              </template>
              <template v-if="can('orders.order.view') && can('orders.order.manage') && can('orders.charge.propose')">
                <UFormField label="Jenis biaya">
                  <USelect
                    v-model="chargeType"
                    :items="Object.entries(chargeLabels).map(([value, label]) => ({ label, value }))"
                    class="w-full"
                  />
                </UFormField>
                <UFormField
                  v-if="chargeType === 'DOMESTIC_SHIPPING'"
                  label="ID quote paket"
                >
                  <UInput v-model="quote" />
                </UFormField>
                <template v-else>
                  <UFormField label="Jumlah unit">
                    <UInput
                      v-model.number="qty"
                      type="number"
                      min="1"
                    />
                  </UFormField>
                  <UFormField label="Biaya per unit (IDR)">
                    <UInput
                      v-model.number="fee"
                      type="number"
                      min="1"
                    />
                  </UFormField>
                  <UFormField label="Rincian biaya">
                    <UInput v-model="description" />
                  </UFormField>
                  <p
                    v-if="chargePreview"
                    class="text-sm text-muted"
                  >
                    Perkiraan total: {{ chargePreview }} (pratinjau; server menghitung ulang)
                  </p>
                </template>
                <UButton
                  label="Ajukan biaya ke pelanggan"
                  :disabled="!dueIso || (chargeType === 'DOMESTIC_SHIPPING' ? !quote : !itemRef || !fee || !description || qty < 1)"
                  @click="action = { method: 'POST', url: `/api/v1/admin/orders/${invoice.order_number}/charge-consents`, body: { type: chargeType, expires_at: dueIso, ...(chargeType === 'DOMESTIC_SHIPPING' ? { quote_id: quote } : { order_item_id: itemRef, qty, unit_amount: fee, description }) }, label: 'Kirim usulan; tagihan baru terbit setelah diterima pelanggan' }"
                />
              </template>
            </div>
          </UCard>
        </div>
      </div>
    </template>
    <ConfirmAdminAction
      v-if="action"
      :action="action"
      @cancel="action = undefined"
      @saved="saved"
    />
  </AdminPage>
</template>
