<script setup lang="ts">
import type { paths } from '@snowego/api-types'
import { statusMeta } from '~/utils/status'

type Detail = paths['/admin/returns/{number}']['get']['responses'][200]['content']['application/json']
definePageMeta({ permission: 'returns.return.view', key: route => route.fullPath })
const { can } = useAdminAuth()
const number = String(useRoute().params.number)
const base = '/api/v1/admin/returns/' + encodeURIComponent(number)
const { data, status, refresh } = useFetch<Detail>(base, inventoryFetch)
const row = computed(() => data.value?.data)
const { action, ask, finish } = useCaseAction(base, refresh)
const reason = ref('')
const instructions = ref('')
const note = ref('')
const refundDeclined = computed(() => row.value?.resolution === 'REFUND' && ['REJECTED', 'CANCELLED'].includes(row.value.refund_status ?? ''))
const resolution = ref('REPLACEMENT')
const outcome = ref('ACCEPT')
const done = ref(false)
const lines = ref<{ shipment_item_id: string, accepted_qty: number, disposition: string }[]>([])
watch(row, (value) => {
  if (!value) return
  lines.value = value.items.map(l => ({ shipment_item_id: l.shipment_item_id, accepted_qty: l.qty, disposition: 'NO_RECEIPT' }))
  resolution.value = refundDeclined.value ? 'REPLACEMENT' : value.resolution ?? (value.status === 'INSPECTION_FAILED' ? 'REJECTED' : 'REPLACEMENT')
}, { immediate: true })
const review = computed(() => can('returns.return.review'))
const inspect = computed(() => can('returns.return.inspect'))
const itemColumns = [
  { accessorKey: 'shipment_item_id', header: 'Unit kiriman' },
  { accessorKey: 'qty', header: 'Diklaim' },
  { accessorKey: 'accepted_qty', header: 'Diterima' },
  { accessorKey: 'disposition', header: 'Kondisi' }
]
</script>

<template>
  <AdminPage
    :title="`Retur ${number}`"
    :back="{ to: '/returns', label: 'Antrean retur' }"
    description="Alur retur: tinjau pengajuan, beri instruksi pengembalian, inspeksi barang, lalu tetapkan resolusi."
  >
    <template
      v-if="row"
      #badges
    >
      <StatusBadge :value="row.status" />
      <StatusBadge
        v-if="row.resolution"
        :value="row.resolution"
      />
    </template>
    <UAlert
      v-if="status === 'error'"
      color="error"
      title="Detail retur tidak dapat dimuat."
      :actions="[{ label: 'Coba lagi', onClick: () => refresh() }]"
    />
    <p
      v-else-if="status !== 'success' || !row"
      role="status"
    >
      Memuat detail…
    </p>
    <template v-else>
      <div class="grid gap-6 lg:grid-cols-3">
        <div class="space-y-6 lg:col-span-2">
          <UCard>
            <template #header>
              <h2 class="font-semibold">
                Unit yang diretur
              </h2>
            </template>
            <UTable
              :data="row.items"
              :columns="itemColumns"
              :get-row-id="item => item.shipment_item_id"
            >
              <template #disposition-cell="{ row: r }">
                {{ r.original.disposition ? statusMeta(r.original.disposition).label : '—' }}
              </template>
            </UTable>
          </UCard>
          <UCard>
            <template #header>
              <h2 class="font-semibold">
                Tindakan
              </h2>
            </template>
            <div class="flex flex-wrap items-end gap-3">
              <UButton
                v-if="review && row.status === 'REQUESTED'"
                label="Mulai review"
                @click="ask('/reviews', { decision: 'START' }, 'Mulai review retur')"
              />
              <UFormField
                v-if="review && ['UNDER_REVIEW', 'APPROVED'].includes(row.status)"
                label="Alasan"
              >
                <ReasonSelect
                  v-model="reason"
                  domain="returns"
                />
              </UFormField>
              <template v-if="review && row.status === 'UNDER_REVIEW'">
                <UButton
                  label="Setujui retur"
                  @click="ask('/reviews', { decision: 'APPROVE' }, 'Setujui permintaan retur')"
                />
                <UButton
                  label="Tolak retur"
                  color="error"
                  :disabled="!reason.trim()"
                  @click="ask('/reviews', { decision: 'REJECT', reason_code: reason }, 'Tolak permintaan retur')"
                />
              </template>
              <template v-if="review && row.status === 'APPROVED'">
                <UFormField label="Instruksi untuk pelanggan">
                  <UTextarea v-model="instructions" />
                </UFormField>
                <UButton
                  label="Kirim instruksi"
                  :disabled="!instructions.trim()"
                  @click="ask('/reviews', { decision: 'GIVE_INSTRUCTIONS', instructions }, 'Kirim instruksi pengembalian')"
                />
                <UButton
                  label="Bebaskan pengiriman"
                  :disabled="!reason.trim()"
                  @click="ask('/reviews', { decision: 'WAIVE_SHIPMENT', reason_code: reason }, 'Lanjutkan inspeksi tanpa pengiriman')"
                />
              </template>
              <UButton
                v-if="inspect && row.status === 'IN_TRANSIT'"
                label="Terima paket retur"
                @click="ask('/receipts', {}, 'Konfirmasi penerimaan fisik')"
              />
            </div>
            <template v-if="inspect && ['RECEIVED', 'INSPECTING'].includes(row.status)">
              <USeparator class="my-4" />
              <h3 class="mb-2 font-medium">
                Inspeksi barang
              </h3>
              <div class="flex flex-wrap items-end gap-3">
                <UFormField label="Hasil inspeksi">
                  <StatusSelect
                    v-model="outcome"
                    :items="['ACCEPT', 'FAIL'].map(value => ({ value, label: statusMeta(value).label }))"
                  />
                </UFormField>
                <UFormField label="Catatan inspeksi">
                  <UTextarea v-model="note" />
                </UFormField>
                <div
                  v-for="line in lines"
                  :key="line.shipment_item_id"
                  class="flex flex-wrap items-end gap-2"
                >
                  <UFormField :label="'Unit diterima ' + line.shipment_item_id">
                    <UInput
                      v-model="line.accepted_qty"
                      type="number"
                      min="0"
                    />
                  </UFormField>
                  <UFormField label="Kondisi">
                    <StatusSelect
                      v-model="line.disposition"
                      :items="['RESTOCK', 'DAMAGE', 'NO_RECEIPT'].map(value => ({ value, label: statusMeta(value).label }))"
                    />
                  </UFormField>
                </div>
                <UButton
                  label="Simpan inspeksi"
                  :disabled="!note.trim()"
                  @click="ask('/inspections', { result: outcome, note, items: lines }, 'Simpan inspeksi dan mutasi stok')"
                />
              </div>
            </template>
            <template v-if="review && can('returns.return.resolve') && ['ACCEPTED', 'INSPECTION_FAILED'].includes(row.status)">
              <USeparator class="my-4" />
              <h3 class="mb-2 font-medium">
                Resolusi akhir
              </h3>
              <div class="flex flex-wrap items-end gap-3">
                <UFormField label="Resolusi">
                  <StatusSelect
                    v-model="resolution"
                    :disabled="!!row.resolution && !refundDeclined"
                    :items="(row.status === 'INSPECTION_FAILED' ? ['REJECTED'] : refundDeclined ? ['REPLACEMENT', 'SHIP_MISSING_ITEM', 'REPAIR'] : ['REPLACEMENT', 'SHIP_MISSING_ITEM', 'REPAIR', 'REFUND']).map(value => ({ value, label: statusMeta(value).label }))"
                  />
                </UFormField>
                <UFormField label="Catatan hasil">
                  <UTextarea v-model="note" />
                </UFormField>
                <UCheckbox
                  v-if="row.resolution === 'REPAIR'"
                  v-model="done"
                  label="Pekerjaan perbaikan selesai"
                />
                <UButton
                  label="Catat hasil resolusi"
                  :disabled="!note.trim()"
                  @click="ask('/resolutions', { resolution, note, work_completed: done }, 'Catat hasil resolusi retur')"
                />
              </div>
            </template>
          </UCard>
          <CaseEvidence
            owner="return"
            :number="number"
            collection="return_evidence"
            :evidence="row.evidence"
            :upload-allowed="(review && ['REQUESTED', 'UNDER_REVIEW'].includes(row.status)) || (inspect && ['RECEIVED', 'INSPECTING'].includes(row.status))"
            @uploaded="refresh()"
          />
        </div>
        <div class="space-y-6">
          <UCard>
            <template #header>
              <h2 class="font-semibold">
                Detail retur
              </h2>
            </template>
            <DetailList
              :columns="1"
              :items="[
                { label: 'Pesanan', slot: 'order' },
                { label: 'Pengiriman', value: row.shipment_number },
                { label: 'Alasan pengajuan', value: row.reason_code },
                { label: 'Resolusi', value: row.resolution ? statusMeta(row.resolution).label : undefined },
                { label: 'Pesanan pengganti', value: row.replacement_number },
                { label: 'Refund', value: row.refund_number }
              ]"
            >
              <template #order>
                <ULink :to="`/orders/${row.order_number}`">
                  {{ row.order_number }}
                </ULink>
              </template>
            </DetailList>
          </UCard>
          <UCard>
            <template #header>
              <h2 class="font-semibold">
                Instruksi pengembalian
              </h2>
            </template>
            <DetailList
              :columns="1"
              :items="[
                { label: 'Instruksi', value: row.instructions },
                { label: 'Resi pelanggan', value: row.customer_tracking_number },
                { label: 'Catatan hasil', value: row.outcome_note }
              ]"
            />
          </UCard>
        </div>
      </div>
    </template>
    <ConfirmAdminAction
      v-if="action"
      :action="action"
      @saved="finish"
      @cancel="action = undefined"
    />
  </AdminPage>
</template>
