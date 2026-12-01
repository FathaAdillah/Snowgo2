<script setup lang="ts">
import { directorySources } from '~/composables/useDirectories'

definePageMeta({ name: 'admin-directory', key: route => route.path })
const { can } = useAdminAuth()
const route = useRoute()
const sources = computed(() => directorySources(route.params.group).filter(r => can(r.permission)))
</script>

<template>
  <section class="space-y-5">
    <h1 class="text-2xl font-bold">
      {{ sources.map(s => s.title).join(' · ') }}
    </h1>
    <template
      v-for="source in sources"
      :key="source.endpoint"
    >
      <PromotionManager v-if="source.endpoint === 'promotions'" />
      <CouponManager v-else-if="source.endpoint === 'coupons'" />
      <PreorderCampaignManager v-else-if="source.endpoint === 'preorder-campaigns'" />
      <DirectoryTable
        v-else
        :source="source"
      />
    </template>
  </section>
</template>
