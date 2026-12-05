<script setup lang="ts">
const route = useRoute()
const accountSection = computed(() => typeof route.meta.accountSection === 'string' ? route.meta.accountSection : null)
</script>

<template>
  <div>
    <a
      class="skip-link"
      href="#main"
    >Langsung ke isi</a>
    <StoreHeader />
    <PageContainer>
      <div
        v-if="accountSection"
        class="account-shell"
      >
        <CustomerLinks :section="accountSection" />
        <div class="account-content">
          <slot />
        </div>
      </div>
      <slot v-else />
    </PageContainer>
    <StoreFooter />
  </div>
</template>
