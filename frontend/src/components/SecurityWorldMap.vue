<script setup>
import {computed,ref,shallowRef,onMounted} from 'vue'
import {countryLabel} from '../domain/adminSecurity'
const props=defineProps({counts:{type:Object,required:true},selected:{type:String,default:''}}),emit=defineEmits(['select'])
const zoom=ref('world'),countries=shallowRef([])
onMounted(async()=>{
  const src=await import('../data/securityWorldMap.json')
  countries.value=(src.default||src).map(c=>({...c,name:/^[A-Z]{2}$/.test(c.code)?countryLabel(c.code):c.name}))
})
const maximum=computed(()=>Math.max(1,...Object.values(props.counts))),markers=computed(()=>countries.value.filter(c=>props.counts[c.code]))
const fill=code=>props.counts[code]?`hsl(210 65% ${85-props.counts[code]/maximum.value*37}%)`:'#edf2f8'
</script>
<template>
 <div v-if="!countries.length" class="world-map" style="height:300px;display:flex;align-items:center;justify-content:center;color:#aaa;font-size:13px">地图加载中…</div>
 <div v-else class="world-map">
  <div class="world-controls"><span>点击国家 / 地区查看来源</span><button :aria-pressed="zoom==='world'" @click="zoom='world'">全球</button><button :aria-pressed="zoom==='asia'" @click="zoom='asia'">东南亚放大</button></div>
  <svg :viewBox="zoom==='asia'?'720 157 140 130':'0 0 1000 500'" role="group" aria-label="世界异常 IP 来源地图" :class="{zoomed:zoom==='asia'}">
   <g class="world-grid"><path v-for="n in 12" :key="n" :d="`M0 ${n*40}H1000 M${n*80} 0V500`"/></g>
   <g v-for="c in countries" :key="c.code"><path :d="c.path" :fill="fill(c.code)" :class="{selected:selected===c.code}" role="button" tabindex="0" :aria-label="`${c.name}，${counts[c.code]||0} 次命中`" :aria-pressed="selected===c.code" @click="emit('select',c.code)" @keydown.enter.prevent="emit('select',c.code)" @keydown.space.prevent="emit('select',c.code)"><title>{{c.name}} · {{counts[c.code]||0}} 次命中</title></path></g>
   <g v-for="c in markers" :key="'point-'+c.code" :transform="`translate(${c.center[0]},${c.center[1]})`" class="country-marker" role="button" tabindex="0" :aria-label="`${c.name}来源详情`" @click="emit('select',c.code)" @keydown.enter.prevent="emit('select',c.code)"><circle :r="zoom==='asia'?1.8:5" fill="#61e5d3" fill-opacity=".3"/><circle :r="zoom==='asia'?.65:2" fill="#8ffff0"/><title>{{c.name}} · {{counts[c.code]}} 次命中</title></g>
  </svg>
  <div class="world-summary"><div><small>GLOBAL NETWORK ORIGIN</small><strong>{{selected?countryLabel(selected):'全球来源概览'}}</strong><span>{{selected?`${counts[selected]||0} 次 IP 规则命中`:'涵盖境内外来源 · 小型地区可用下拉框或排行选择'}}</span></div><div class="world-legend">低 <i/> 高</div></div>
 </div>
</template>
