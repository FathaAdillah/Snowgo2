<script setup lang="ts">
import type { RequestDetail } from '~/composables/useRequestOrders'
import { formatDateTime, formatRupiah } from '~/utils/format'

definePageMeta({ permission: 'request_orders.request.view', key: route => route.fullPath })
const number = String(useRoute().params.number)
const { data, status, refresh } = useFetch<RequestDetail>(`${caseApi}/${encodeURIComponent(number)}`, inventoryFetch)
const record = computed(() => data.value?.data)
const { can } = useAdminAuth()
const { may } = useProcurement()
const tabs = [
  { label: 'Permintaan', slot: 'permintaan', value: 'permintaan' },
  { label: 'Percakapan', slot: 'percakapan', value: 'percakapan' },
  { label: 'Penawaran', slot: 'penawaran', value: 'penawaran' }
]
const tab = useRouteTab(() => tabs.map(t => t.value))
const itemColumns = [
  { accessorKey: 'name', header: 'Barang' },
  { accessorKey: 'qty', header: 'Jumlah' },
  { accessorKey: 'options', header: 'Opsi' },
  { accessorKey: 'source_url', header: 'Sumber' },
  { accessorKey: 'notes', header: 'Catatan' }
]
</script>

<template>
  <AdminPage
    :title="record ? `Request ${record.title}` : `Request ${number}`"
    :back="{ to: '/request-orders', label: 'Antrean request' }"
    description="Tinjau spesifikasi, diskusikan dengan pelanggan, lalu kirim penawaran harga."
  >
    <template
      v-if="record?.status === 'CONVERTED_TO_ORDER' && may('create')"
      #actions
    >
      <UButton
        :to="{ path: '/procurement', query: { source: number } }"
        label="Buat pengadaan privat"
      />
    </template>
    <template
      v-if="record"
      #badges
    >
      <StatusBadge :value="record.status" />
    </template>
    <UAlert
      v-if="status === 'error'"
      title="Detail request tidak dapat dimuat."
      color="error"
      :actions="[{ label: 'Coba lagi', onClick: () => refresh() }]"
    />
    <p
      v-else-if="status !== 'success' || !record"
      role="status"
    >
      Memuat detail…
    </p>
    <template v-else>
      <UTabs
        v-model="tab"
        :items="tabs"
        variant="link"
      >
        <template #permintaan>
          <div class="mt-4 grid gap-6 lg:grid-cols-3">
            <div class="space-y-6 lg:col-span-2">
              <UCard>
                <p class="whitespace-pre-wrap break-words text-sm">
                  {{ record.description }}
                </p>
              </UCard>
              <UCard>
                <template #header>
                  <h2 class="font-semibold">
                    Barang yang diminta
                  </h2>
                </template>
                <UTable
                  :data="record.items"
                  :columns="itemColumns"
                  :get-row-id="item => item.id"
                >
                  <template #source_url-cell="{ row }">
                    <ULink
                      v-if="row.original.source_url"
                      :to="row.original.source_url"
                      target="_blank"
                      class="break-all text-sm"
                    >
                      Tautan sumber
                    </ULink>
                    <template v-else>
                      —
                    </template>
                  </template>
                  <template #options-cell="{ row }">
                    {{ row.original.options ?? '—' }}
                  </template>
                  <template #notes-cell="{ row }">
                    {{ row.original.notes ?? '—' }}
                  </template>
                </UTable>
              </UCard>
              <UCard v-if="can('foundation.file.view')">
                <template #header>
                  <h2 class="font-semibold">
                    Lampiran pelanggan
                  </h2>
                </template>
                <p
                  v-if="!record.files.length"
                  class="text-sm text-muted"
                >
                  Belum ada lampiran.
                </p>
                <div class="space-y-2">
                  <FilePreview
                    v-for="(file, i) in record.files"
                    :id="file.id"
                    :key="file.id"
                    :label="`Lampiran ${i + 1} · ${file.mime}`"
                    :status="file.status"
                    :mime="file.mime"
                  />
                </div>
              </UCard>
            </div>
            <div class="space-y-6">
              <UCard>
                <template #header>
                  <h2 class="font-semibold">
                    Detail permintaan
                  </h2>
                </template>
                <DetailList
                  :columns="1"
                  :items="[
                    { label: 'Anggaran pelanggan', value: record.budget_amount === null ? 'Tidak ditentukan' : formatRupiah(record.budget_amount) },
                    { label: 'Target tanggal', value: record.target_date },
                    { label: 'Penanggung jawab', value: record.assigned_to ? `Staf #${record.assigned_to}` : 'Belum ditugaskan' },
                    { label: 'Diajukan', value: formatDateTime(record.created_at) }
                  ]"
                />
              </UCard>
              <RequestCaseActions
                :record="record"
                @saved="refresh()"
              />
            </div>
          </div>
        </template>
        <template #percakapan>
          <UCard class="mt-4">
            <template #header>
              <h2 class="font-semibold">
                Percakapan dan catatan
              </h2>
            </template>
            <p class="mb-3 text-sm text-muted">
              Balasan bertanda biru terlihat oleh pelanggan; catatan bertanda kuning hanya untuk staf.
            </p>
            <p
              v-if="!record.messages.length"
              class="text-sm text-muted"
            >
              Belum ada pesan.
            </p>
            <ol class="space-y-3">
              <li
                v-for="(m, i) in record.messages"
                :key="i"
                class="rounded-lg border border-default p-3"
              >
                <UBadge
                  :color="m.visibility === 'STAFF' ? 'warning' : 'primary'"
                  variant="subtle"
                >
                  {{ m.visibility === 'STAFF' ? 'Internal — hanya staf' : 'Terlihat oleh pelanggan' }}
                </UBadge>
                <span class="ml-2 text-sm text-muted">{{ m.author_label }} · {{ formatDateTime(m.created_at) }}</span>
                <p class="mt-1 whitespace-pre-wrap break-words text-sm">
                  {{ m.body }}
                </p>
              </li>
            </ol>
          </UCard>
        </template>
        <template #penawaran>
          <div class="mt-4">
            <p class="mb-3 text-sm text-muted">
              Penawaran adalah proposal harga bertahap yang dikirim ke pelanggan; versi yang sudah dikirim tidak bisa diubah, buat versi baru untuk revisi.
            </p>
            <RequestQuotations
              v-if="can('request_orders.quotation.view')"
              :record="record"
              @saved="refresh()"
            />
            <UAlert
              v-else
              color="info"
              variant="subtle"
              title="Anda tidak memiliki izin melihat penawaran."
            />
          </div>
        </template>
      </UTabs>
    </template>
  </AdminPage>
</template>
