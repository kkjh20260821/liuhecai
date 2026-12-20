<script setup>
import SubscriptionView from './SubscriptionView.vue'
import DevicesView from './DevicesView.vue'
defineProps({ page: { type: String, default: 'subscription' } })
</script>

<template>
  <DevicesView v-if="page === 'devices'" />
  <SubscriptionView v-else />
</template>
