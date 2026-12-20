<script setup>
import HelpIcon from './HelpIcon.vue'
defineProps({ title: String, description: String, icon: { type: String, default: 'diamond' }, loading: Boolean })
defineEmits(['refresh'])
</script>

<template>
  <header class="account-center-heading">
    <span class="account-center-icon"><svg v-if="icon==='shield'" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="m12 3 8 3v6c0 5-8 9-8 9s-8-4-8-9V6l8-3Z"/><path d="m8 12 3 3 5-6"/></svg><HelpIcon v-else :name="icon" /></span>
    <div><small>ACCOUNT CENTER</small><h1>{{ title }}</h1><p>{{ description }}</p></div>
    <button class="account-center-refresh" :disabled="loading" aria-label="刷新数据" :aria-busy="loading" @click="$emit('refresh')"><HelpIcon name="refresh" /><span>{{ loading?'刷新中…':'刷新数据' }}</span></button>
  </header>
</template>
