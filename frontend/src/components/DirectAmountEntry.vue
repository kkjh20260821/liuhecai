<script setup>
import {computed} from 'vue'
import {waveColor} from '../domain/numbers'
import {zodiacGroups} from '../domain/zodiac'
import {zodiacs} from '../domain/plays'

const props=defineProps({play:{type:String,required:true},amounts:{type:Object,required:true},context:{type:Object,default:null},yearZodiac:{type:String,default:''},ready:Boolean,busy:Boolean})
const emit=defineEmits(['update:amounts','submit','reset'])
const plain=computed(()=>props.play==='平码')
const numbers=Array.from({length:49},(_,i)=>i+1)
const rows=computed(()=>props.play==='平特尾'?Array.from({length:10},(_,i)=>({key:String(i),name:`${i}尾`,numbers:numbers.filter(n=>n%10===i)})):zodiacs.includes(props.yearZodiac)?zodiacGroups(props.yearZodiac).map(row=>({key:row.zodiac,name:row.zodiac,numbers:row.numbers})):[])
const format=(value,places=3)=>value==null?'—':Number(Number(value).toFixed(places)).toString()
const percent=value=>value==null?'—':`${format(value,2)}%`
const rebate=computed(()=>{
 const c=props.context;if(c?.rebateEnabled===false)return ''
 return c?.rebateRateB==null||Number(c.rebateRateB)===Number(c.rebateRate)?`返水：${percent(c?.rebateRate)}`:`返水A：${percent(c?.rebateRate)}　返水B：${percent(c?.rebateRateB)}`
})
const ballClass=n=>({'#cf5360':'ball-red','#3478cb':'ball-blue','#19a875':'ball-green'}[waveColor(n)])
const isB=row=>props.play==='平特尾'?row.key==='0':row.key===props.yearZodiac
function update(key,value){emit('update:amounts',{...props.amounts,[key]:value})}
</script>

<template>
 <div class="direct-entry" :aria-label="`${play}金额录入`">
  <section class="simple-status" aria-label="当前玩法参数"><template v-if="plain"><span>赔率：{{format(context?.oddsA)}}</span></template><template v-else><span>赔率A：{{format(context?.oddsA)}}</span><span>赔率B：{{format(context?.oddsB)}}{{play==='平特尾'?'（0尾）':`（本年：${yearZodiac||'—'}）`}}</span></template><span v-if="context">{{rebate}}</span><span>占成：{{percent(context?.shareRate)}}</span></section>
  <section v-if="plain" class="plain-number-grid" aria-label="平码号码金额"><div v-for="n in numbers" :key="n"><i :class="ballClass(n)">{{String(n).padStart(2,'0')}}</i><input :value="amounts[n]??''" :aria-label="`号码 ${n} 金额`" type="number" min="0" step="1" placeholder="金额" @input="update(n,$event.target.value)" /></div></section>
  <section v-else class="category-table" role="table" :aria-label="`${play}分类金额`"><header role="row"><b role="columnheader">{{play==='平特尾'?'尾数':'正肖'}}</b><b role="columnheader">号码</b><b role="columnheader">赔率</b><b role="columnheader">金额</b></header><div v-for="row in rows" :key="row.key" role="row" :data-selection="row.key"><b role="rowheader">{{row.name}}</b><span role="cell"><i v-for="n in row.numbers" :key="n" :class="ballClass(n)">{{String(n).padStart(2,'0')}}</i></span><em role="cell">{{format(isB(row)?context?.oddsB:context?.oddsA)}}</em><input :value="amounts[row.key]??''" :aria-label="`${row.key} 金额`" type="number" min="0" step="1" placeholder="金额" @input="update(row.key,$event.target.value)" /></div></section>
  <section class="simple-actions"><button :disabled="!ready" @click="emit('submit')">{{busy?'提交中...':'下注'}}</button><button :disabled="busy" @click="emit('reset')">重置</button></section>
 </div>
</template>
