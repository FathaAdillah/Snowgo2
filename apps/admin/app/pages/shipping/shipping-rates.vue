<script setup lang="ts">
import type { RemoteChoice } from '~/utils/labels'
import { formatRupiah } from '~/utils/format'

definePageMeta({ permission: 'shipping.rate.view' })
const { user } = useAdminAuth()
type Service = { id: number, name: string, courier_name?: string | null }
type Region = { id: number, code: string, name: string }
const serviceChoice = (row: Service): RemoteChoice => ({ value: row.id, label: row.name, description: row.courier_name ?? undefined })
const regionChoice = (row: Region): RemoteChoice => ({ value: row.id, label: row.name, description: row.code })
const regionField = (label: string, idKey: string, nameKey: string) => ({
  label, kind: 'remote' as const, resource: 'regions', query: { kind: 'DISTRICT', active: '1' }, choice: regionChoice,
  initial: (row: Record<string, unknown>) => ({ value: row[idKey] as number, label: String(row[nameKey] ?? row[idKey]) }),
  hint: 'Kecamatan sesuai daftar wilayah di Pengiriman → Wilayah & Pemetaan.',
  createOnly: true
})
const fields = {
  service_id: {
    label: 'Layanan kurir', kind: 'remote' as const, resource: 'courier-services', query: { active: '1' }, choice: serviceChoice,
    initial: (row: Record<string, unknown>) => ({ value: row.service_id as number, label: String(row.service_name ?? row.service_id) }),
    hint: 'Tarif tidak bisa dipindah ke layanan lain; arsipkan lalu buat baru bila layanan salah.',
    createOnly: true
  },
  origin_region_id: regionField('Kecamatan asal', 'origin_region_id', 'origin_name'),
  destination_region_id: regionField('Kecamatan tujuan', 'destination_region_id', 'destination_name'),
  base_amount: { label: 'Tarif dasar (Rp)', kind: 'money' as const, hint: 'Biaya tetap per paket untuk rute ini.' },
  amount_per_kg: { label: 'Tarif per kg (Rp)', kind: 'money' as const, hint: 'Ditambahkan per kilogram berat paket.' },
  eta_min_days: { label: 'Estimasi tercepat (hari)', kind: 'number' as const },
  eta_max_days: { label: 'Estimasi terlama (hari)', kind: 'number' as const }
}
const fmt = (format: (row: Record<string, unknown>) => string) => format
const columns = [
  { key: 'service', header: 'Layanan', format: fmt(row => `${row.courier_name ?? '—'} · ${row.service_name ?? '—'}`) },
  { key: 'origin_name', header: 'Asal', format: fmt(row => String(row.origin_name ?? '—')) },
  { key: 'destination_name', header: 'Tujuan', format: fmt(row => String(row.destination_name ?? '—')) },
  { key: 'base_amount', header: 'Tarif dasar', format: fmt(row => formatRupiah(Number(row.base_amount))), align: 'right' as const },
  { key: 'amount_per_kg', header: 'Per kg', format: fmt(row => formatRupiah(Number(row.amount_per_kg))), align: 'right' as const },
  { key: 'eta', header: 'Estimasi', format: fmt(row => `${row.eta_min_days}–${row.eta_max_days} hari`), align: 'right' as const }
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
    title="Tarif Kirim"
    description="Tarif manual per rute kecamatan untuk layanan kurir. Dipakai untuk cek ongkir pesanan preorder dan request order saat tarif provider tidak tersedia."
  >
    <ShippingMasterTable
      resource="shipping-rates"
      grant="shipping.rate"
      title="Tarif Kirim"
      :fields="fields"
      :columns="columns"
      search-placeholder="Cari ID tarif"
    />
  </AdminPage>
</template>
