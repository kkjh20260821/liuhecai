<script setup>
defineProps({ name: String })
</script>
<template>
  <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
    <path v-if="name==='book'" d="M4 3h16v18H4zM4 17h16"/>
    <template v-else-if="name==='screen'"><rect x="3" y="4" width="18" height="13" rx="2"/><path d="M8 21h8m-4-4v4"/></template>
    <path v-else-if="name==='wallet'" d="M4 6h14a2 2 0 0 1 2 2v11H4a2 2 0 0 1-2-2V6a3 3 0 0 1 3-3h12v3M16 11h6v4h-6a2 2 0 0 1 0-4Z"/>
    <path v-else-if="name==='chart'" d="M4 20V10m6 10V4m6 16v-7m5 7H2"/>
    <template v-else-if="name==='gift'"><rect x="3" y="9" width="18" height="12" rx="2"/><path d="M12 9v12M3 13h18M7.5 9C4 9 4 4 7 4c2 0 5 5 5 5s3-5 5-5c3 0 3 5-.5 5"/></template>
    <path v-else-if="name==='check'" d="m5 12 4 4L19 6"/>
    <template v-else-if="name==='settings'"><path d="m9 3-1 3-3 1-2 5 2 5 3 1 1 3h6l1-3 3-1 2-5-2-5-3-1-1-3Z"/><circle cx="12" cy="12" r="3"/></template>
    <path v-else-if="name==='refresh'" d="M20 8a8 8 0 0 0-14-2L3 9m0-5v5h5m-4 7a8 8 0 0 0 14 2l3-3m0 5v-5h-5"/>
    <path v-else-if="name==='logout'" d="M10 4H4v16h6m4-12 4 4-4 4M8 12h12"/>
    <path v-else-if="name==='download'" d="M12 3v12m-4-4 4 4 4-4M4 16v5h16v-5"/>
    <template v-else-if="name==='key'"><circle cx="8" cy="16" r="4"/><path d="m11 13 9-9m-4 4 3 3m-1-5 3 3"/></template>
    <path v-else-if="name==='diamond'" d="M3 8 7 3h10l4 5-9 13Zm0 0h18M7 3l5 18 5-18"/>
    <path v-else-if="name==='chevron-down'" d="m6 9 6 6 6-6"/>
    <path v-else d="m9 18 6-6-6-6"/>
  </svg>
</template>
