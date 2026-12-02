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
const error = ref('')
const action = ref<{ method: 'POST', url: string, body: Record<string, unknown>, label: string }>()
function confirm(path: string, body: Record<string, unknown>, label: string) {
  action.value = { method: 'POST', url: `${url}/${path}`, body, label }
}
async function saved() {
  action.value = undefined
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
                :label="`Unduh bukti ${i + 1}`"
              />
            </div>
            <p
              v-else
              class="text-sm text-muted"
            >
              {{ p.proof_ids.length ? 'Anda tidak memiliki izin melihat bukti pembayaran.' : 'Belum ada bukti pembayaran.' }}
            </p>
          </UCard>
        </div>
        <UCard>
          <h2 class="mb-3 font-semibold">
            Riwayat verifikasi
          </h2>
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
        <template v-if="(!p.provider || p.provider === 'MANUAL') && can('payments.payment.review')">
          <UButton
            v-if="p.status === 'WAITING_CONFIRMATION' || (p.claim_until && Date.parse(p.claim_until) <= Date.now())"
            label="Ambil review"
            @click="confirm('review-claims', { action: 'CLAIM' }, `Ambil review ${number}`)"
          />
          <UButton
            v-if="p.status === 'UNDER_REVIEW' && p.claimed_by_me"
            label="Lepas review"
            variant="outline"
            @click="confirm('review-claims', { action: 'RELEASE' }, `Lepas review ${number}`)"
          />
        </template>
        <template v-if="(!p.provider || p.provider === 'MANUAL') && p.status === 'UNDER_REVIEW' && p.claimed_by_me && can('payments.payment.verify')">
          <UFormField label="Referensi mutasi bank">
            <UInput
              v-model="reference"
              maxlength="160"
            />
          </UFormField>
          <UFormField label="Jumlah diterima (IDR)">
            <UInput
              v-model.number="received"
              type="number"
              min="1"
            />
          </UFormField>
          <UButton
            label="Setujui pembayaran"
            :disabled="!reference.trim() || received !== p.amount"
            @click="confirm('decisions', { decision: 'APPROVE', bank_tx_ref: reference, received_amount: received }, `Cocokkan ${reference} sebesar ${invoiceMoney(p.amount)} dan lunasi invoice`)"
          />
          <UFormField label="Kode alasan penolakan">
            <UInput
              v-model="reason"
              maxlength="48"
            />
          </UFormField>
          <UButton
            label="Tolak"
            color="error"
            :disabled="!reason.trim()"
            @click="confirm('decisions', { decision: 'REJECT', reason_code: reason.trim() }, `Tolak ${number}: ${reason}`)"
          />
        </template>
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
        <UButton
          variant="outline"
          label="Perbarui"
          @click="refresh()"
        />
      </div>
      <UAlert
        v-if="error"
        :title="error"
        color="error"
      />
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
