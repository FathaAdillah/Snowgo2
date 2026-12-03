<script setup lang="ts">
type Address = StoreRead<'/addresses'>['data'][number]
defineProps<{ address: Address }>()
defineEmits<{ edit: [], remove: [] }>()
</script>

<template>
  <article class="list-row">
    <div>
      <h3>
        {{ address.recipient }} <small
          v-if="address.is_default"
          class="ui-badge"
        >Utama</small>
      </h3>
      <p>{{ address.line1 }} {{ address.line2 }}, {{ address.postal_code }}</p>
      <small>{{ address.location_label }} · {{ address.scope === 'international' ? 'Internasional' : 'Indonesia' }}</small>
    </div>
    <AddressEstimate
      :id="address.id"
      :key="address.location_label"
    />
    <div class="actions">
      <BaseButton
        tone="secondary"
        @click="$emit('edit')"
      >
        Ubah
      </BaseButton>
      <BaseButton
        tone="ghost"
        @click="$emit('remove')"
      >
        Hapus
      </BaseButton>
    </div>
  </article>
</template>
