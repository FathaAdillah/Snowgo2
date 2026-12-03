<script setup lang="ts">
import type { paths } from '@snowego/api-types'
import { formatDate, formatDateTime, formatRupiah } from '~/utils/format'
import { statusMeta } from '~/utils/status'

type Customer = paths['/admin/customers/{id}']['get']['responses'][200]['content']['application/json']['data']
type Orders = paths['/admin/orders']['get']['responses'][200]['content']['application/json']
type Payments = paths['/admin/payments']['get']['responses'][200]['content']['application/json']
type Returns = paths['/admin/returns']['get']['responses'][200]['content']['application/json']
type Addresses = paths['/admin/customers/{id}/addresses']['get']['responses'][200]['content']['application/json']
type Activity = paths['/admin/customers/{id}/activity']['get']['responses'][200]['content']['application/json']

definePageMeta({ permission: 'customers.customer.view', key: route => route.path })
const route = useRoute()
const id = String(route.params.id)
const { can } = useAdminAuth()
const { data, status, refresh } = useFetch<{ data: Customer }>(`/api/v1/admin/customers/${encodeURIComponent(id)}`, inventoryFetch)
const customer = computed(() => data.value?.data)
const tabs = computed(() => [
  { value: 'ringkasan', label: 'Ringkasan', permission: 'customers.customer.view' },
  { value: 'pesanan', label: 'Pesanan', permission: 'orders.order.view' },
  { value: 'alamat', label: 'Alamat', permission: 'customers.customer.pii_view' },
  { value: 'pembayaran', label: 'Pembayaran', permission: 'payments.payment.view' },
  { value: 'retur', label: 'Retur', permission: 'returns.return.view' },
  { value: 'aktivitas', label: 'Aktivitas', permission: 'customers.customer.view' }
].filter(tab => can(tab.permission)))
const active = useRouteTab(() => tabs.value.map(tab => tab.value))
const orderPage = ref(1)
const paymentPage = ref(1)
const returnPage = ref(1)
const addressPage = ref(1)
const cursors = ref<string[]>([])
const orders = useFetch<Orders>('/api/v1/admin/orders', { ...inventoryFetch, query: computed(() => ({ customer_id: id, page: orderPage.value })), immediate: can('orders.order.view') })
const payments = useFetch<Payments>('/api/v1/admin/payments', { ...inventoryFetch, query: computed(() => ({ customer_id: id, page: paymentPage.value })), immediate: can('payments.payment.view') })
const returns = useFetch<Returns>('/api/v1/admin/returns', { ...inventoryFetch, query: computed(() => ({ customer_id: id, page: returnPage.value })), immediate: can('returns.return.view') })
const addresses = useFetch<Addresses>(`/api/v1/admin/customers/${encodeURIComponent(id)}/addresses`, { ...inventoryFetch, query: computed(() => ({ page: addressPage.value })), immediate: can('customers.customer.pii_view') })
const activity = useFetch<Activity>(`/api/v1/admin/customers/${encodeURIComponent(id)}/activity`, { ...inventoryFetch, query: computed(() => ({ cursor: cursors.value.at(-1) })) })
const kpis = computed(() => customer.value
  ? [
      ['Total pesanan', customer.value.order_count],
      ['Total pembelian', formatRupiah(customer.value.paid_total_amount)],
      ['Pesanan aktif', customer.value.active_order_count]
    ]
  : [])
const orderColumns = [
  { accessorKey: 'number', header: 'Pesanan' },
  { accessorKey: 'method', header: 'Cara beli' },
  { accessorKey: 'total', header: 'Total', meta: { class: { th: 'text-right', td: 'text-right' } } },
  { accessorKey: 'status', header: 'Status' },
  { accessorKey: 'created', header: 'Dibuat' },
  { id: 'actions', header: 'Aksi' }
]
const paymentColumns = [
  { accessorKey: 'number', header: 'Pembayaran' },
  { accessorKey: 'method_label', header: 'Metode' },
  { accessorKey: 'amount_label', header: 'Jumlah', meta: { class: { th: 'text-right', td: 'text-right' } } },
  { accessorKey: 'status', header: 'Status' },
  { accessorKey: 'created', header: 'Dibuat' },
  { id: 'actions', header: 'Aksi' }
]
const returnColumns = [
  { accessorKey: 'number', header: 'Retur' },
  { accessorKey: 'order_number', header: 'Pesanan' },
  { accessorKey: 'reason_label', header: 'Alasan' },
  { accessorKey: 'status', header: 'Status' },
  { id: 'actions', header: 'Aksi' }
]
const addressColumns = [
  { accessorKey: 'recipient', header: 'Penerima' },
  { accessorKey: 'phone', header: 'Telepon' },
  { accessorKey: 'address', header: 'Alamat' },
  { accessorKey: 'is_default', header: 'Utama' }
]
const orderRows = computed(() => (orders.data.value?.data ?? []).map(row => ({ ...row, id: row.number, total: formatRupiah(row.total_amount), created: formatDateTime(row.created_at) })))
const paymentRows = computed(() => (payments.data.value?.data ?? []).map(row => ({ ...row, id: row.number, amount_label: formatRupiah(row.amount), method_label: row.provider === 'MANUAL' ? 'Transfer manual' : `${row.provider} ${row.channel ?? ''}`.trim(), created: formatDateTime(row.created_at) })))
const returnRows = computed(() => (returns.data.value?.data ?? []).map(row => ({ ...row, id: row.number, reason_label: row.reason_label ?? row.reason_code })))
const addressRows = computed(() => (addresses.data.value?.data ?? []).map(row => ({ ...row, id: row.id, address: [row.line1, row.line2, row.district_code, row.postal_code].filter(Boolean).join(', ') })))
const activityRows = computed(() => activity.data.value?.data ?? [])
</script>

<template>
  <AdminPage
    :title="customer?.display_name ?? 'Pelanggan'"
    description="Profil dan riwayat transaksi pelanggan. Data alamat hanya untuk staf berizin dan aksesnya dicatat."
    :back="{ to: '/customers', label: 'Daftar pelanggan' }"
  >
    <template #badges>
      <StatusBadge
        v-if="customer"
        :value="customer.active"
      />
    </template>
    <UAlert
      v-if="status === 'error'"
      color="error"
      title="Pelanggan tidak dapat dimuat"
      :actions="[{ label: 'Coba lagi', onClick: () => refresh() }]"
    />
    <template v-else-if="customer">
      <UCard>
        <div class="flex flex-wrap items-center justify-between gap-4">
          <div class="flex items-center gap-3">
            <UAvatar
              :alt="customer.display_name"
              size="xl"
            />
            <div>
              <h2 class="text-lg font-semibold">
                {{ customer.display_name }}
              </h2>
              <p class="text-sm text-muted">
                {{ customer.email }}<template v-if="customer.phone">
                  · {{ customer.phone }}
                </template>
              </p>
              <p class="text-xs text-muted">
                Bergabung {{ formatDate(customer.created_at) }}
              </p>
            </div>
          </div>
          <div class="grid gap-3 sm:grid-cols-3">
            <div
              v-for="[label, value] in kpis"
              :key="label"
              class="min-w-32"
            >
              <p class="text-xs text-muted">
                {{ label }}
              </p>
              <p class="text-xl font-bold">
                {{ value }}
              </p>
            </div>
          </div>
        </div>
      </UCard>
      <UTabs
        v-model="active"
        :items="tabs"
      />
      <section v-if="active === 'ringkasan'">
        <UCard>
          <DetailList
            :items="[
              { label: 'Nama', value: customer.display_name },
              { label: 'Email', value: customer.email },
              { label: 'Telepon', value: customer.phone ?? (can('customers.customer.pii_view') ? '—' : 'Butuh izin PII') },
              { label: 'Bergabung', value: formatDate(customer.created_at) },
              { label: 'Jumlah alamat', value: customer.address_count }
            ]"
          />
        </UCard>
      </section>
      <InventoryListTable
        v-else-if="active === 'pesanan'"
        title="Pesanan pelanggan"
        :rows="orderRows"
        :status="orders.status.value"
        :meta="orders.data.value?.meta"
        :columns="orderColumns"
        @retry="orders.refresh()"
        @page="orderPage = $event"
      >
        <template #actions="{ item }">
          <AdminRowAction
            :to="`/orders/${item.number}`"
            :label="`Lihat pesanan ${item.number}`"
            icon="i-lucide-eye"
          />
        </template>
      </InventoryListTable>
      <section v-else-if="active === 'alamat'">
        <UAlert
          color="neutral"
          icon="i-lucide-shield-check"
          title="Akses alamat dicatat"
          description="Membuka tab ini menulis catatan audit untuk kebutuhan layanan pelanggan."
        />
        <InventoryListTable
          title="Alamat pelanggan"
          :rows="addressRows"
          :status="addresses.status.value"
          :meta="addresses.data.value?.meta"
          :columns="addressColumns"
          @retry="addresses.refresh()"
          @page="addressPage = $event"
        >
          <template #is_default-cell="{ item }">
            <UBadge
              v-if="item.is_default"
              label="Utama"
              color="primary"
              variant="subtle"
            />
            <span v-else>—</span>
          </template>
        </InventoryListTable>
      </section>
      <InventoryListTable
        v-else-if="active === 'pembayaran'"
        title="Pembayaran pelanggan"
        :rows="paymentRows"
        :status="payments.status.value"
        :meta="payments.data.value?.meta"
        :columns="paymentColumns"
        @retry="payments.refresh()"
        @page="paymentPage = $event"
      >
        <template #actions="{ item }">
          <AdminRowAction
            :to="`/finance/payments/${item.number}`"
            :label="`Lihat pembayaran ${item.number}`"
            icon="i-lucide-eye"
          />
        </template>
      </InventoryListTable>
      <InventoryListTable
        v-else-if="active === 'retur'"
        title="Retur pelanggan"
        :rows="returnRows"
        :status="returns.status.value"
        :meta="returns.data.value?.meta"
        :columns="returnColumns"
        @retry="returns.refresh()"
        @page="returnPage = $event"
      >
        <template #actions="{ item }">
          <AdminRowAction
            :to="`/returns/${item.number}`"
            :label="`Lihat retur ${item.number}`"
            icon="i-lucide-eye"
          />
        </template>
      </InventoryListTable>
      <UCard v-else-if="active === 'aktivitas'">
        <div class="mb-3 flex items-center justify-between">
          <h2 class="font-semibold">
            Aktivitas pelanggan
          </h2>
          <UButton
            label="Muat ulang"
            variant="outline"
            size="sm"
            @click="activity.refresh()"
          />
        </div>
        <UTimeline
          v-if="activityRows.length"
          :items="activityRows.map(row => ({ title: row.kind === 'ORDER' ? 'Pesanan dibuat' : row.kind === 'ORDER_STATUS' ? 'Status pesanan berubah' : 'Akses dukungan', description: `${row.reference}${row.status ? ' · ' + statusMeta(row.status).label : ''}`, date: formatDateTime(row.occurred_at), icon: 'i-lucide-circle-dot' }))"
        />
        <p
          v-else
          class="text-sm text-muted"
        >
          Belum ada aktivitas.
        </p>
        <AdminCursorPagination
          v-if="activity.status.value === 'success'"
          title="aktivitas pelanggan"
          :page="cursors.length + 1"
          :count="activityRows.length"
          :has-next="!!activity.data.value?.meta.next_cursor"
          @previous="cursors.pop()"
          @next="activity.data.value?.meta.next_cursor && cursors.push(activity.data.value.meta.next_cursor)"
        />
      </UCard>
    </template>
    <p
      v-else
      role="status"
    >
      Memuat pelanggan…
    </p>
  </AdminPage>
</template>
