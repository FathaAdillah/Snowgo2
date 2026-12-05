<script setup lang="ts">
import { Icon, map, marker, tileLayer } from 'leaflet'
import type { LatLngTuple, Map, Marker } from 'leaflet'
import 'leaflet/dist/leaflet.css'
import markerIcon from 'leaflet/dist/images/marker-icon.png'
import markerShadow from 'leaflet/dist/images/marker-shadow.png'

const props = defineProps<{ latitude: string, longitude: string }>()
const emit = defineEmits<{ select: [latitude: string, longitude: string] }>()
const container = useTemplateRef('container')
const tileFailed = ref(false)
const coordinates = computed<LatLngTuple | null>(() => {
  const latitude = Number(props.latitude)
  const longitude = Number(props.longitude)
  return props.latitude.trim() && props.longitude.trim() && Math.abs(latitude) <= 90 && Math.abs(longitude) <= 180
    ? [latitude, longitude]
    : null
})
let view: Map | undefined
let pin: Marker | undefined
const icon = new Icon({ iconUrl: markerIcon, shadowUrl: markerShadow, iconSize: [25, 41], iconAnchor: [12, 41], shadowSize: [41, 41] })

function select(latitude: number, longitude: number) {
  emit('select', latitude.toFixed(7), longitude.toFixed(7))
}

function showPin(point: LatLngTuple | null) {
  if (!view) return
  if (!point) {
    pin?.remove()
    pin = undefined
    return
  }
  if (pin) {
    pin.setLatLng(point)
    return
  }
  pin = marker(point, { icon, draggable: true, autoPan: true, alt: 'Pin lokasi gudang' }).addTo(view)
  pin.on('dragend', () => {
    const position = pin?.getLatLng().wrap()
    if (position) select(position.lat, position.lng)
  })
}

onMounted(() => {
  if (!container.value) return
  view = map(container.value, { scrollWheelZoom: false }).setView(coordinates.value ?? [-2.5, 118], coordinates.value ? 16 : 5)
  tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
    attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors',
    maxZoom: 19,
    referrerPolicy: 'strict-origin-when-cross-origin'
  }).on('tileerror', () => {
    tileFailed.value = true
  }).on('tileload', () => {
    tileFailed.value = false
  }).addTo(view)
  view.on('click', ({ latlng }) => {
    const point = latlng.wrap()
    select(point.lat, point.lng)
  })
  showPin(coordinates.value)
})

watch(coordinates, (point) => {
  showPin(point)
  if (point && view && !view.getBounds().contains(point)) view.panTo(point)
})
onBeforeUnmount(() => view?.remove())
</script>

<template>
  <div class="space-y-2">
    <div
      ref="container"
      class="isolate h-64 w-full rounded-lg border border-default sm:h-80"
      role="region"
      aria-label="Peta lokasi gudang"
    />
    <p
      v-if="tileFailed"
      class="text-sm text-muted"
      role="status"
    >
      Peta dasar gagal dimuat. Koordinat tetap bisa diisi secara manual.
    </p>
  </div>
</template>
