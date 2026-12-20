<script setup>
import { computed } from 'vue'
import { waveColor } from '../domain/numbers'
const props = defineProps({ value: { type: [String, Number], required: true }, zodiac: { type: String, default: '' }, active: Boolean })
const ballStyle = computed(() => ({ '--ball-color': waveColor(props.value) }))
</script>
<template><span class="number-ball" :class="{ active }" :style="ballStyle"><b>{{ String(value).padStart(2, '0') }}</b><small v-if="zodiac">{{ zodiac }}</small></span></template>
