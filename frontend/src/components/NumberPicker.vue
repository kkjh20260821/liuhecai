<script setup>
import { computed } from 'vue'
import { zodiacs } from '../domain/plays'
const props = defineProps({ modelValue: { type: Array, default: () => [] }, max: { type: Number, default: 49 }, mode: { type: String, default: 'normal' }, label: { type: String, default: '号码' } })
const emit = defineEmits(['update:modelValue'])
const selected = computed(() => new Set(props.modelValue))
const options = computed(() => props.mode === 'zodiac' ? zodiacs : Array.from({length:props.mode==='tail'?10:49},(_,i)=>props.mode==='tail'?i:i+1))
function toggle(n) { const next = new Set(props.modelValue); if (next.has(n)) next.delete(n); else if (next.size < props.max) next.add(n); else return; emit('update:modelValue', [...next].sort((a,b) => a-b)) }
</script>
<template><div class="number-picker"><button v-for="n in options" :key="n" class="pick-number" :class="{ picked: selected.has(n) }" @click="toggle(n)"><span>{{ mode==='zodiac' ? n : mode==='tail' ? `${n}尾` : String(n).padStart(2,'0') }}</span></button></div></template>
