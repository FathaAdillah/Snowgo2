<script setup lang="ts">
import type { paths } from '@snowego/api-types'
import { invoiceMoney } from '~/composables/useInvoices'
import { inventoryTime } from '~/composables/useInventory'
import type { FileDownload } from '~/composables/useRequestOrders'

definePageMeta({ permission: 'payments.payment.view', key: r => r.path })
const number = String(useRoute().params.number)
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
async function download(id: string) {
  try {
    const response = await $fetch<FileDownload>(`/api/v1/admin/files/${id}/download`, { cache: 'no-store' })
    window.location.assign(response.data.url)
  } catch (e) { error.value = authErrorMessage(e) }
}
async function saved() {
  action.value = undefined
  await refresh()
}
</script>

<template>
  <section class="space-y-5">
    <UButton
      to="/finance/payments"
      variant="link"
      label="Daftar pembayaran"
    />
    <h1 class="text-2xl font-bold">
      Pembayaran {{ number }}
    </h1>
    <UAlert
      v-if="status === 'error'"
      color="error"
      title="Pembayaran tidak dapat dimuat."
      :actions="[{ label: 'Coba lagi', onClick: () => refresh() }]"
    />
    <template v-else-if="p">
      <UCard>
        <div class="flex flex-wrap items-center gap-2">
          <StatusBadge :value="p.status" />
          <span>{{ invoiceMoney(p.amount) }}</span>
        </div>
        <p>Invoice: {{ p.invoice_numbers.join(', ') }} · Batas: {{ inventoryTime(p.expires_at) }}</p>
        <p v-if="p.provider !== 'MANUAL'">
          Provider: {{ p.provider }} · Kanal: {{ p.channel?.toUpperCase() || 'QRIS' }} · Referensi: {{ p.external_ref || 'Belum tersedia' }}
        </p>
        <p v-if="p.claim_until">
          Klaim sampai {{ inventoryTime(p.claim_until) }}
        </p>
        <p v-if="p.reason_code">
          Alasan: {{ p.reason_code }}
        </p>
        <template v-if="can('payments.proof.view') && can('foundation.file.view') && can('foundation.file.download')">
          <AdminRowAction
            v-for="(id, i) in p.proof_ids"
            :key="id"
            :label="`Unduh bukti ${i + 1}`"
            icon="i-lucide-download"
            @click="download(id)"
          />
        </template>
        <UAlert
          v-if="error"
          :title="error"
          color="error"
        />
      </UCard>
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
  </section>
</template>
