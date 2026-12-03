<script setup lang="ts">
import { customerState } from '../utils/customerState'

defineProps<{ value?: string | null }>()
</script>

<template>
  <span
    class="ui-badge"
    :data-tone="customerState(value).tone"
  >{{ customerState(value).label }}</span>
</template>
