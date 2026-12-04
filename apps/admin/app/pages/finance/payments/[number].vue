<script setup lang="ts">
import type { paths } from '@snowego/api-types'
import { invoiceMoney } from '~/composables/useInvoices'
import { formatDateTime } from '~/utils/format'
import { statusMeta } from '~/utils/status'

definePageMeta({ permission: 'payments.payment.view', key: r => r.path })
const route = useRoute()
const number = String(route.params.number)
const url = `/api/v1/admin/payments/${encodeURIComponent(number)}`
type Detail = paths['/admin/payments/{number}']['get']['responses'][200]['content']['application/json']
const { data, status, refresh } = useFetch<Detail>(url, inventoryFetch)
const p = computed(() => data.value?.data)
const { can } = useAdminAuth()
const reason = ref('')
const reference = ref('')
const received = ref<number>()
const decision = ref<'approve' | 'reject'>('approve')
const now = ref(Date.now())
let timer: ReturnType<typeof setInterval>
onMounted(() => {
  timer = setInterval(() => {
    now.value = Date.now()
  }, 1000)
})
onUnmounted(() => clearInterval(timer))
const expired = computed(() => !!p.value?.claim_until && Date.parse(p.value.claim_until) <= now.value)
const ownsReview = computed(() => p.value?.status === 'UNDER_REVIEW' && p.value.claimed_by_me && !expired.value)
const manualReview = computed(() => p.value && (!p.value.provider || p.value.provider === 'MANUAL')
  && ['WAITING_CONFIRMATION', 'UNDER_REVIEW'].includes(p.value.status)
  && (can('payments.payment.review') || can('payments.payment.verify')))
const action = ref<{ method: 'POST', url: string, body: Record<string, unknown>, label: string }>()
function confirm(path: string, body: Record<string, unknown>, label: string) {
  action.value = { method: 'POST', url: `${url}/${path}`, body, label }
}
async function saved() {
  action.value = undefined
  reference.value = ''
  received.value = undefined
  reason.value = ''
  decision.value = 'approve'
  await refresh()
}
const method = computed(() => !p.value ? '—' : p.value.provider === 'MANUAL' ? 'Transfer manual' : `${p.value.provider} ${p.value.channel ?? ''}`.trim())
const timeline = computed(() => (p.value?.history ?? []).map(event => ({
  title: statusMeta(event.to_status).label,
  description: [event.actor_name, event.reason_code].filter(Boolean).join(' · ') || undefined,
  date: formatDateTime(event.occurred_at),
  icon: 'i-lucide-circle-dot'
})))
const details = computed(() => p.value
  ? [
      { label: 'Pelanggan', value: p.value.customer_name },
      { label: 'Jumlah', value: invoiceMoney(p.value.amount) },
      { label: 'Metode', value: method.value },
      { label: 'Dibuat', value: formatDateTime(p.value.created_at) },
      { label: 'Batas bayar', value: formatDateTime(p.value.expires_at) },
      { label: 'Dikirim pembeli', value: formatDateTime(p.value.submitted_at) },
      { label: 'Terverifikasi', value: formatDateTime(p.value.verified_at) },
      { label: 'Referensi provider', value: p.value.external_ref },
      { label: 'Alasan', value: p.value.reason_code },
      { label: 'Klaim review sampai', value: formatDateTime(p.value.claim_until) }
    ]
  : [])
</script>

<template>
  <AdminPage
    :title="`Pembayaran ${number}`"
    description="Cocokkan bukti dan referensi bank. Verifikasi hanya bisa dilakukan staf yang memegang review."
    :back="{ to: { path: '/finance/payments', query: route.query }, label: 'Daftar pembayaran' }"
  >
    <template #badges>
      <StatusBadge
        v-if="p"
        :value="p.status"
      />
    </template>
    <UAlert
      v-if="status === 'error'"
      color="error"
      title="Pembayaran tidak dapat dimuat."
      :actions="[{ label: 'Coba lagi', onClick: () => refresh() }]"
    />
    <template v-else-if="p">
      <div class="grid gap-4 xl:grid-cols-[1fr_360px]">
        <div class="space-y-4">
          <UCard>
            <DetailList :items="details" />
            <div class="mt-4 flex flex-wrap gap-2">
              <UButton
                v-for="order in p.order_numbers"
                :key="order"
                :to="`/orders/${order}`"
                :label="`Pesanan ${order}`"
                variant="outline"
              />
              <UButton
                v-for="invoice in p.invoice_numbers"
                :key="invoice"
                :to="`/invoices/${invoice}`"
                :label="`Invoice ${invoice}`"
                variant="outline"
              />
            </div>
          </UCard>
          <UCard>
            <h2 class="mb-3 font-semibold">
              Bukti pembayaran
            </h2>
            <div
              v-if="can('payments.proof.view') && can('foundation.file.download') && p.proof_ids.length"
              class="space-y-2"
            >
              <FilePreview
                v-for="(id, i) in p.proof_ids"
                :id="id"
                :key="id"
                :label="`Bukti transfer ${i + 1}`"
              />
            </div>
            <p
              v-else
              class="text-sm text-muted"
            >
              {{ p.proof_ids.length ? 'Anda tidak memiliki izin melihat bukti pembayaran.' : 'Belum ada bukti pembayaran.' }}
            </p>
          </UCard>
          <UCard v-if="manualReview">
            <div class="flex flex-wrap items-start justify-between gap-3">
              <div>
                <h2 class="font-semibold">
                  Review pembayaran
                </h2>
                <p class="mt-1 text-sm text-muted">
                  {{ ownsReview ? 'Cocokkan bukti transfer dengan mutasi rekening tujuan.' : p.status === 'UNDER_REVIEW' && !expired ? 'Pembayaran sedang ditinjau oleh staf lain.' : 'Ambil review untuk memeriksa transfer dan mencatat keputusan.' }}
                </p>
              </div>
              <UButton
                v-if="can('payments.payment.review') && ownsReview"
                label="Lepas review"
                variant="ghost"
                color="neutral"
                @click="confirm('review-claims', { action: 'RELEASE' }, `Lepas review ${number}`)"
              />
              <UButton
                v-else-if="can('payments.payment.review') && (p.status === 'WAITING_CONFIRMATION' || expired)"
                label="Ambil review"
                @click="confirm('review-claims', { action: 'CLAIM' }, `Ambil review ${number}`)"
              />
            </div>
            <div
              v-if="ownsReview && can('payments.payment.verify')"
              class="mt-5 space-y-4 border-t border-default pt-4"
            >
              <fieldset>
                <legend class="mb-2 text-sm font-medium">
                  Keputusan verifikasi
                </legend>
                <div class="flex flex-wrap gap-4">
                  <label class="flex items-center gap-2 text-sm"><input
                    v-model="decision"
                    type="radio"
                    value="approve"
                  > Setujui pembayaran</label>
                  <label class="flex items-center gap-2 text-sm"><input
                    v-model="decision"
                    type="radio"
                    value="reject"
                  > Tolak pembayaran</label>
                </div>
              </fieldset>
              <template v-if="decision === 'approve'">
                <div class="rounded-lg bg-elevated p-3 text-sm">
                  Nominal yang harus dicocokkan <strong class="ml-2 tabular-nums">{{ invoiceMoney(p.amount) }}</strong>
                </div>
                <div class="grid gap-4 sm:grid-cols-2">
                  <UFormField
                    label="Referensi mutasi bank"
                    required
                  >
                    <UInput
                      v-model="reference"
                      class="w-full"
                      maxlength="160"
                      placeholder="Nomor referensi dari bank"
                    />
                  </UFormField>
                  <UFormField
                    label="Nominal masuk (Rp)"
                    required
                  >
                    <UInput
                      v-model.number="received"
                      class="w-full"
                      type="number"
                      min="1"
                      step="1"
                      placeholder="Masukkan nominal pada mutasi"
                    />
                  </UFormField>
                </div>
                <p
                  v-if="typeof received === 'number'"
                  role="status"
                  class="text-sm"
                  :class="received === p.amount ? 'text-success' : 'text-warning'"
                >
                  {{ received === p.amount ? 'Nominal sesuai dengan pembayaran.' : `Selisih ${invoiceMoney(Math.abs(p.amount - received))}. Periksa kembali mutasi bank.` }}
                </p>
                <UButton
                  label="Setujui pembayaran"
                  :disabled="!reference.trim() || received !== p.amount"
                  @click="confirm('decisions', { decision: 'APPROVE', bank_tx_ref: reference.trim(), received_amount: received }, `Setujui pembayaran ${invoiceMoney(p.amount)} dengan referensi ${reference.trim()}`)"
                />
              </template>
              <template v-else>
                <UFormField
                  label="Kode alasan penolakan"
                  required
                >
                  <UInput
                    v-model="reason"
                    class="w-full"
                    maxlength="48"
                    placeholder="Masukkan kode alasan"
                  />
                </UFormField>
                <UButton
                  label="Tolak pembayaran"
                  color="error"
                  :disabled="!reason.trim()"
                  @click="confirm('decisions', { decision: 'REJECT', reason_code: reason.trim() }, `Tolak ${number}: ${reason.trim()}`)"
                />
              </template>
            </div>
          </UCard>
        </div>
        <UCard class="self-start">
          <div class="mb-4 flex items-center justify-between gap-2">
            <h2 class="font-semibold">
              Riwayat verifikasi
            </h2>
            <UButton
              label="Perbarui"
              variant="ghost"
              icon="i-lucide-refresh-cw"
              :loading="status === 'pending'"
              @click="refresh()"
            />
          </div>
          <UTimeline
            v-if="timeline.length"
            :items="timeline"
          />
          <p
            v-else
            class="text-sm text-muted"
          >
            Belum ada perubahan status.
          </p>
        </UCard>
      </div>
      <div class="flex flex-wrap items-end gap-3">
        <template v-if="p.provider === 'KOMERCE' && (p.status === 'EXPIRED' || p.status === 'CANCELLED') && (p.latest_reconciliation_status === null || p.latest_reconciliation_status === 'REJECTED') && can('payments.payment.recover')">
          <UFormField label="Kode alasan rekonsiliasi">
            <UInput
              v-model="reason"
              maxlength="48"
            />
          </UFormField>
          <UButton
            :label="p.latest_reconciliation_status === 'REJECTED' ? 'Buka ulang rekonsiliasi' : 'Buka rekonsiliasi'"
            :disabled="!reason.trim()"
            @click="confirm('reconciliations', { reason_code: reason.trim() }, `${p.latest_reconciliation_status === 'REJECTED' ? 'Buka ulang' : 'Buka'} rekonsiliasi ${number}`)"
          />
        </template>
      </div>
    </template>
    <p
      v-else
      role="status"
    >
      Memuat pembayaran…
    </p>
    <ConfirmAdminAction
      v-if="action"
      :action="action"
      @saved="saved"
      @cancel="action = undefined"
    />
  </AdminPage>
</template>
