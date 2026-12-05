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
const due = ref('')
const dueIso = computed(() => due.value && Number.isFinite(Date.parse(due.value)) ? new Date(due.value).toISOString() : '')
const error = ref('')
const action = ref<{ method: 'POST', url: string, label: string, body?: Record<string, unknown> }>()
const purposeLabel = computed(() => invoice.value ? invoicePurpose[invoice.value.purpose] : '')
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
const whatsappLink = computed(() => {
  const bill = invoice.value
  if (!bill) return
  const summary = `Invoice ${bill.number} (${invoicePurpose[bill.purpose]}) untuk pesanan ${bill.order_number} sebesar ${invoiceMoney(bill.total_amount)}`
  const message = bill.status === 'PAID'
    ? `${summary} sudah lunas. Terima kasih. Bukti pembayaran tersedia di menu Tagihan pada akun Snowe GO Anda.`
    : `${summary} sudah terbit. Silakan buka menu Tagihan pada akun Snowe GO Anda dan lakukan pembayaran sebelum ${formatDateTime(bill.due_at)}.`
  return 'https://wa.me/?text=' + encodeURIComponent(message)
})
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
      v-if="invoice && ['ISSUED', 'PAID'].includes(invoice.status) && can('orders.order.manage')"
      #actions
    >
      <UButton
        label="Bagikan invoice via WhatsApp"
        icon="i-lucide-message-circle"
        :to="whatsappLink"
        target="_blank"
        rel="noopener noreferrer"
      />
    </template>
    <template
      v-if="invoice"
      #badges
    >
      <StatusBadge :value="invoice.status" />
      <UBadge
        variant="subtle"
        color="neutral"
      >
        {{ purposeLabel }}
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
                :hint="canRevise ? 'Pilih Permintaan pelanggan jika pelanggan menghubungi admin untuk meminta perpanjangan.' : undefined"
              >
                <ReasonSelect
                  v-model="reason"
                  require-active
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
                label="Perpanjang jatuh tempo"
                :disabled="!dueIso || !reason.trim()"
                @click="action = { method: 'POST', url: `${url}/due-date-revisions`, label: `Perpanjang jatuh tempo ${number} hingga ${formatDateTime(dueIso)} dengan menerbitkan invoice pengganti?`, body: { due_at: dueIso, reason_code: reason.trim() } }"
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
          <UCard v-if="invoice.order_status === 'CONFIRMED' && invoice.status === 'ISSUED' && invoice.purpose === 'BALANCE' && may('credit_adjust')">
            <template #header>
              <h2 class="font-semibold">
                Koreksi invoice pelunasan
              </h2>
            </template>
            <div class="space-y-3">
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
                    require-active
                    domain="invoicing"
                  />
                </UFormField>
                <UButton
                  label="Koreksi shortage"
                  :disabled="!itemRef || !reason"
                  @click="action = { method: 'POST', url: `/api/v1/admin/orders/${invoice.order_number}/credit-adjustments`, body: { invoice_number: invoice.number, order_item_id: itemRef, reason_code: reason }, label: 'Batalkan dan hitung ulang cakupan invoice akibat shortage' }"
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
