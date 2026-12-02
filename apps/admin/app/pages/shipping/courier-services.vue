<script setup lang="ts">
import type { RemoteChoice } from '~/utils/labels'

definePageMeta({ permission: 'shipping.service.view' })
const { user } = useAdminAuth()
type Courier = { id: number, name: string }
const courierChoice = (row: Courier): RemoteChoice => ({ value: row.id, label: row.name })
const fields = {
  courier_id: {
    label: 'Kurir', kind: 'remote' as const, resource: 'couriers', query: { active: '1' }, choice: courierChoice,
    initial: (row: Record<string, unknown>) => ({ value: row.courier_id as number, label: String(row.courier_name ?? row.courier_id) }),
    hint: 'Layanan tidak bisa dipindah ke kurir lain; arsipkan lalu buat baru bila kurir salah.',
    createOnly: true
  },
  code: 'Kode',
  name: 'Nama layanan'
}
const columns = [
  { key: 'courier_name', header: 'Kurir', format: (row: Record<string, unknown>) => String(row.courier_name ?? '—') },
  { key: 'code', header: 'Kode' },
  { key: 'name', header: 'Layanan' }
]
</script>

<template>
  <UAlert
    v-if="user?.modes.shipping === 'rajaongkir'"
    color="info"
    title="Menu ini tidak dipakai pada mode RajaOngkir"
  />
  <AdminPage
    v-else
    title="Layanan Kurir"
    description="Jenis layanan tiap kurir (REG, YES, kargo, dan sebagainya) yang bisa dipilih saat merencanakan paket."
  >
    <ShippingMasterTable
      resource="courier-services"
      grant="shipping.service"
      title="Layanan Kurir"
      :fields="fields"
      :columns="columns"
    />
  </AdminPage>
</template>
