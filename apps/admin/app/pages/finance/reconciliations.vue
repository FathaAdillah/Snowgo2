<script setup lang="ts">
import type { paths } from '@snowego/api-types'
import { invoiceMoney } from '~/composables/useInvoices'
import { formatDateTime, formatSigned } from '~/utils/format'
import { statusMeta } from '~/utils/status'
import type { RemoteChoice } from '~/utils/labels'

type Page = paths['/admin/payment-reconciliations']['get']['responses'][200]['content']['application/json']
type Receipt = Page['data'][number]
type PaymentRow = paths['/admin/payments']['get']['responses'][200]['content']['application/json']['data'][number]
definePageMeta({ permission: 'payments.reconciliation.view' })
const { can, csrf, stepUp } = useAdminAuth()
const { filters, params, changePage, reset, dirty } = useListFilters(
  { status: 'all', from: '', to: '' },
  f => ({ status: f.status === 'all' ? undefined : f.status, from: f.from || undefined, to: f.to || undefined })
)
const base = '/api/v1/admin/payment-reconciliations'
const { data, status, refresh } = useFetch<Page>(base, { ...inventoryFetch, query: params })
const selected = ref<Receipt>()
const creating = ref(false)
const payment = ref('')
const reference = ref('')
const amount = ref<number>()
const reason = ref('')
const note = ref('')
const proof = ref('')
const uploadError = ref('')
const password = ref('')
const totp = ref('')
const paymentChoice = computed<RemoteChoice | undefined>({
  get: () => payment.value
    ? { value: payment.value, label: payment.value }
    : undefined,
  set: choice => payment.value = typeof choice?.value === 'string'
    ? choice.value
    : String(choice?.value ?? '')
})
const paymentOption = (row: PaymentRow): RemoteChoice => ({
  value: row.number,
  label: `${row.number} · ${row.customer_name ?? 'Pelanggan'} · ${invoiceMoney(row.amount)}`
})
const gatewayHintPayment = ref('')
const gatewayHint = computed(() => gatewayHintPayment.value
  ? {
      label: 'Pembayaran gateway Komerce dibuka dari halaman detail pembayaran.',
      to: `/finance/payments/${encodeURIComponent(gatewayHintPayment.value)}`
    }
  : undefined)
async function upload(event: Event) {
  const file = (event.target as HTMLInputElement).files?.[0]
  if (!selected.value || !file) return
  const form = new FormData()
  form.set('file', file)
  form.set('owner_type', 'payment_reconciliation')
  form.set('owner_ref', String(selected.value.id))
  form.set('collection', 'reconciliation_proof')
  const id = selected.value.id
  try {
    await stepUp(password.value, totp.value)
    const result = await $fetch<{ data: { id: string } }>('/api/v1/admin/files', { method: 'POST', body: form, headers: { 'X-XSRF-TOKEN': await csrf(), 'Idempotency-Key': crypto.randomUUID() } })
    if (selected.value?.id === id) proof.value = result.data.id
    uploadError.value = ''
  } catch (e) {
    uploadError.value = authErrorMessage(e)
  } finally {
    password.value = totp.value = ''
    const input = event.target as HTMLInputElement
    input.value = ''
  }
}
const action = ref<{ url: string, method: 'POST', body: Record<string, unknown>, label: string }>()
function ask(url: string, body: Record<string, unknown>, label: string) {
  gatewayHintPayment.value = ''
  action.value = { url, method: 'POST', body, label }
}
function actionFailed(error: unknown) {
  const errors = (error as { data?: { errors?: Record<string, unknown> } }).data?.errors
  gatewayHintPayment.value = errors?.bank_tx_ref && action.value?.url.endsWith('/reconciliations')
    ? payment.value.trim()
    : ''
}
function select(row: Receipt) {
  selected.value = row
  reference.value = reason.value = note.value = proof.value = ''
}
async function saved() {
  action.value = selected.value = undefined
  creating.value = false
  gatewayHintPayment.value = ''
  await refresh()
}
const columns = [
  { accessorKey: 'payment_number', header: 'Pembayaran' },
  { accessorKey: 'customer_name', header: 'Pelanggan' },
  { accessorKey: 'expected', header: 'Seharusnya', meta: { class: { th: 'text-right', td: 'text-right' } } },
  { accessorKey: 'received', header: 'Diterima', meta: { class: { th: 'text-right', td: 'text-right' } } },
  { accessorKey: 'difference', header: 'Selisih', meta: { class: { th: 'text-right', td: 'text-right' } } },
  { accessorKey: 'bank_tx_ref', header: 'Mutasi' },
  { accessorKey: 'status', header: 'Status' },
  { accessorKey: 'created_at', header: 'Dibuat' },
  { id: 'actions', header: 'Aksi' }
]
const rows = computed(() => (data.value?.data ?? []).map(row => ({
  ...row,
  expected: invoiceMoney(row.expected_amount),
  received: invoiceMoney(row.amount),
  difference: formatSigned(row.difference_amount),
  created: formatDateTime(row.created_at)
})))
const detail = computed(() => selected.value
  ? [
      { label: 'Pembayaran', value: selected.value.payment_number },
      { label: 'Pesanan', value: selected.value.order_number },
      { label: 'Pelanggan', value: selected.value.customer_name },
      { label: 'Seharusnya', value: invoiceMoney(selected.value.expected_amount) },
      { label: 'Diterima', value: invoiceMoney(selected.value.amount) },
      { label: 'Selisih', value: formatSigned(selected.value.difference_amount) },
      { label: 'Referensi bank', value: selected.value.bank_tx_ref },
      { label: 'Alasan', value: selected.value.reason_label ?? selected.value.reason_code },
      { label: 'Provider', value: selected.value.provider },
      { label: 'Catatan review', value: selected.value.review_note },
      { label: 'Catatan keputusan', value: selected.value.decision_note },
      { label: 'Transfer balik', value: selected.value.refund_transfer_ref }
    ]
  : [])
const history = computed(() => (selected.value?.history ?? []).map(event => ({
  title: statusMeta(event.to_status).label,
  description: event.actor_name ?? undefined,
  date: formatDateTime(event.occurred_at),
  icon: 'i-lucide-circle-dot'
})))
</script>

<template>
  <AdminPage
    title="Rekonsiliasi pembayaran"
    description="Selesaikan selisih antara tagihan dan dana yang benar-benar masuk. Pemeriksa harus berbeda dari staf yang membuka kasus."
  >
    <template #actions>
      <UButton
        v-if="can('payments.payment.recover')"
        label="Buka rekonsiliasi"
        icon="i-lucide-plus"
        @click="creating = true"
      />
    </template>
    <InventoryListTable
      title="Mutasi pengecualian"
      :rows="rows"
      :status="status"
      :meta="data?.meta"
      :columns="columns"
      :resettable="dirty"
      @page="changePage"
      @retry="refresh()"
      @reset="reset"
    >
      <template #filters>
        <UFormField
          label="Status"
          class="shrink-0"
        >
          <StatusSelect
            v-model="filters.status"
            :items="[{ label: 'Semua status', value: 'all' }, ...['OPEN', 'APPROVED', 'REJECTED', 'APPLIED', 'RETURNED'].map(value => ({ label: statusMeta(value).label, value }))]"
          />
        </UFormField>
        <UFormField label="Dari tanggal">
          <UInput
            v-model="filters.from"
            type="date"
          />
        </UFormField>
        <UFormField label="Sampai tanggal">
          <UInput
            v-model="filters.to"
            type="date"
          />
        </UFormField>
      </template>
      <template #difference-cell="{ item }">
        <span :class="item.difference_amount < 0 ? 'text-error' : item.difference_amount > 0 ? 'text-success' : undefined">{{ item.difference }}</span>
      </template>
      <template #created_at-cell="{ item }">
        {{ item.created }}
      </template>
      <template #actions="{ item }">
        <AdminRowAction
          :label="`Lihat rekonsiliasi ${item.bank_tx_ref}`"
          icon="i-lucide-eye"
          @click="select(item)"
        />
      </template>
    </InventoryListTable>
    <UAlert
      v-if="gatewayHint"
      color="neutral"
      title="Kasus gateway perlu dibuka dari pembayaran terkait"
      :description="gatewayHint.label"
    />
    <UButton
      v-if="gatewayHint && can('payments.payment.view')"
      variant="link"
      :to="gatewayHint.to"
      :label="gatewayHint.label"
    />
    <UButton
      v-if="gatewayHint"
      label="Buka rekonsiliasi gateway"
      @click="ask(`/api/v1/admin/payments/${encodeURIComponent(payment.trim())}/reconciliations`, { reason_code: reason }, 'Buka rekonsiliasi gateway Komerce')"
    />
    <UModal
      v-if="creating"
      v-model:open="creating"
      title="Buka rekonsiliasi"
      description="Pilih pembayaran yang dananya masuk tetapi tidak otomatis cocok."
    >
      <template #body>
        <form
          class="space-y-4"
          @submit.prevent="ask(`/api/v1/admin/payments/${encodeURIComponent(payment.trim())}/reconciliations`, { bank_tx_ref: reference, received_amount: amount, reason_code: reason }, 'Buka kasus tanpa mengakui pembayaran')"
        >
          <UFormField
            label="Pembayaran"
            help="Cari nomor pembayaran, pesanan, atau nama pelanggan."
          >
            <RemoteSelect
              v-model="paymentChoice"
              resource="payments"
              :choice="paymentOption"
            />
          </UFormField>
          <UFormField label="Referensi bank">
            <UInput
              v-model="reference"
              required
            />
          </UFormField>
          <UFormField label="Dana diterima (IDR)">
            <UInput
              v-model.number="amount"
              required
              type="number"
              min="1"
            />
          </UFormField>
          <UFormField label="Kode alasan">
            <UInput
              v-model="reason"
              required
            />
          </UFormField>
          <div class="flex justify-end gap-2">
            <UButton
              label="Batal"
              variant="outline"
              @click="creating = false"
            />
            <UButton
              type="submit"
              label="Buka rekonsiliasi"
              :disabled="!payment.trim()"
            />
          </div>
        </form>
      </template>
    </UModal>
    <USlideover
      :open="!!selected"
      title="Detail rekonsiliasi"
      description="Periksa selisih dana, lalu setujui atau tolak sesuai alur maker-checker."
      @update:open="open => { if (!open) selected = undefined }"
    >
      <template
        v-if="selected"
        #body
      >
        <div class="space-y-4">
          <DetailList :items="detail" />
          <div class="space-y-2">
            <UButton
              :to="`/finance/payments/${selected.payment_number}`"
              label="Lihat pembayaran"
              variant="outline"
              size="sm"
            />
            <UButton
              :to="`/orders/${selected.order_number}`"
              label="Lihat pesanan"
              variant="outline"
              size="sm"
            />
            <UButton
              v-for="invoice in selected.invoice_numbers"
              :key="invoice"
              :to="`/invoices/${invoice}`"
              :label="`Invoice ${invoice}`"
              variant="link"
              size="sm"
            />
            <FilePreview
              v-if="selected.proof_file_id"
              :id="selected.proof_file_id"
              label="Bukti transfer balik"
            />
          </div>
          <UCard>
            <h2 class="mb-3 font-semibold">
              Riwayat kasus
            </h2>
            <UTimeline
              v-if="history.length"
              :items="history"
            />
            <p
              v-else
              class="text-sm text-muted"
            >
              Belum ada riwayat.
            </p>
          </UCard>
          <div class="space-y-3">
            <template v-if="selected.status === 'OPEN' && can('payments.reconciliation.review')">
              <UAlert
                v-if="selected.opened_by_me"
                color="warning"
                title="Anda membuka kasus ini"
                description="Maker-checker: pemeriksa harus staf lain, jadi Anda tidak bisa menyetujui kasus ini."
              />
              <template v-else>
                <UFormField label="Catatan pemeriksa">
                  <UTextarea v-model="note" />
                </UFormField>
                <div class="flex gap-2">
                  <UButton
                    label="Setujui kasus"
                    :disabled="!note.trim()"
                    @click="ask(`${base}/${selected.id}/reviews`, { decision: 'APPROVE', note }, 'Setujui hasil pencocokan bank')"
                  />
                  <UFormField label="Kode alasan penolakan">
                    <UInput v-model="reason" />
                  </UFormField>
                  <UButton
                    label="Tolak kasus"
                    :disabled="!note.trim() || !reason.trim()"
                    color="error"
                    @click="ask(`${base}/${selected.id}/reviews`, { decision: 'REJECT', reason_code: reason, note }, 'Tolak rekonsiliasi')"
                  />
                </div>
              </template>
            </template>
            <template v-if="selected.status === 'APPROVED' && can('payments.payment.recover')">
              <UAlert
                v-if="selected.reviewed_by_me"
                color="warning"
                title="Anda pemeriksa kasus ini"
                description="Keputusan akhir harus dilakukan staf lain."
              />
              <template v-else>
                <UFormField label="Catatan keputusan">
                  <UTextarea v-model="note" />
                </UFormField>
                <UButton
                  label="Terapkan dana"
                  :disabled="!note.trim()"
                  @click="ask(`${base}/${selected.id}/decisions`, { decision: 'APPLY', note }, 'Pulihkan dan lunasi seluruh invoice terkait')"
                />
                <UFormField label="Referensi transfer balik">
                  <UInput v-model="reference" />
                </UFormField>
                <template v-if="can('foundation.file.create')">
                  <UFormField label="Password untuk konfirmasi unggah">
                    <UInput
                      v-model="password"
                      type="password"
                      autocomplete="current-password"
                    />
                  </UFormField>
                  <UFormField label="Kode authenticator">
                    <UInput
                      v-model="totp"
                      inputmode="numeric"
                      maxlength="6"
                      autocomplete="one-time-code"
                    />
                  </UFormField>
                  <UFormField
                    label="Unggah bukti, tunggu pemindaian sebelum mencatat transfer"
                  >
                    <input
                      :disabled="!password || totp.length !== 6"
                      type="file"
                      accept="image/png,image/jpeg,application/pdf"
                      @change="upload"
                    >
                  </UFormField>
                </template>
                <UAlert
                  v-if="uploadError"
                  :title="uploadError"
                  color="error"
                />
                <UButton
                  label="Catat transfer balik"
                  :disabled="!note.trim() || !reference.trim() || !proof.trim()"
                  @click="ask(`${base}/${selected.id}/decisions`, { decision: 'RETURN', note, refund_transfer_ref: reference, proof_file_id: proof }, 'Catat dana dikembalikan tanpa capture')"
                />
              </template>
            </template>
          </div>
        </div>
      </template>
    </USlideover>
    <ConfirmAdminAction
      v-if="action"
      :action="action"
      @saved="saved"
      @cancel="action = undefined"
      @failed="actionFailed"
    />
  </AdminPage>
</template>
