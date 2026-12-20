<script setup>
import {computed,ref} from 'vue'
import {resourcePaths,resourceClock} from '../domain/adminResources'
const props=defineProps({title:String,description:String,unit:String,series:Array,max:Number,selectedTime:String,gapMs:{type:Number,default:15000}})
const emit=defineEmits(['select','inspect'])
const hover=ref(null)
const times=computed(()=>[...new Set(props.series.flatMap(row=>row.values.map(point=>point.time)))].sort())
const scale=computed(()=>props.max||Math.max(1,...props.series.flatMap(row=>row.values.map(point=>point.value??0))))
const paths=computed(()=>props.series.map(row=>({...row,paths:resourcePaths(row.values,scale.value,props.gapMs)})))
const selected=computed(()=>hover.value||props.selectedTime||times.value.at(-1))
const at=(row,time)=>row.values.find(point=>point.time===time)?.value
const x=time=>44+(Date.parse(time)-Date.parse(times.value[0]))/Math.max(1,Date.parse(times.value.at(-1))-Date.parse(times.value[0]))*498
function point(event){const box=event.currentTarget.getBoundingClientRect();if(!times.value.length||!box.width)return;const fraction=Math.max(0,Math.min(1,((event.clientX-box.left)/box.width*560-44)/498)),first=Date.parse(times.value[0]),target=first+fraction*(Date.parse(times.value.at(-1))-first);hover.value=times.value.reduce((closest,time)=>Math.abs(Date.parse(time)-target)<Math.abs(Date.parse(closest)-target)?time:closest)}
</script>
<template>
 <article class="resource-trend-card"><header><div><h3>{{title}}</h3><p>{{description}}</p></div><span class="unit">{{unit}}</span></header><div class="trend-legend"><span v-for="row in series" :key="row.name"><i :style="{background:row.color}"/>{{row.name}} <b>{{at(row,selected)==null?'—':Number(at(row,selected)).toFixed(1)}}</b></span></div>
 <div class="trend-plot"><svg viewBox="0 0 560 190" :aria-label="title" role="img" @pointermove="point" @pointerleave="hover=null" @click="selected && emit('select',selected)"><g v-for="i in [0,1,2,3]" :key="i"><line x1="44" x2="542" :y1="25+i*45" :y2="25+i*45" stroke="#edf1f6"/><text x="4" :y="29+i*45">{{(scale*(1-i/3)).toFixed(scale>10?0:1)}}</text></g><g v-for="row in paths" :key="row.name"><path v-for="(line,i) in row.paths" :key="i" :d="line" :stroke="row.color" fill="none" stroke-width="2"/><circle v-for="point in row.values.filter(p=>p.value!==null)" :key="point.time" :cx="x(point.time)" :cy="160-Math.max(0,point.value)/scale*135" r="2.5" :fill="row.color"/></g><line v-if="selected && times.length" :x1="x(selected)" :x2="x(selected)" y1="20" y2="160" stroke="#94a3b8" stroke-dasharray="3 3"/><rect v-for="time in times" :key="time" :x="x(time)-5" y="22" width="10" height="140" fill="transparent" tabindex="0" role="button" :aria-label="title+' '+resourceClock(time)" @focus="hover=time" @keydown.enter.prevent="emit('inspect',time)" @keydown.space.prevent="emit('inspect',time)" @dblclick="emit('inspect',time)"><title>{{resourceClock(time)}}</title></rect><text x="44" y="181">{{times[0]?new Date(times[0]).toLocaleTimeString('zh-CN'):''}}</text><text x="542" y="181" text-anchor="end">{{times.at(-1)?new Date(times.at(-1)).toLocaleTimeString('zh-CN'):''}}</text></svg><p v-if="!series.some(row=>row.values.some(point=>point.value!==null))" class="chart-empty">暂无可用采样</p></div>
 <footer><span>{{selected?resourceClock(selected):'等待采样'}} · 缺失断开</span><button :disabled="!selected" @click="emit('inspect',selected)">查看选中采样</button></footer></article>
</template>
