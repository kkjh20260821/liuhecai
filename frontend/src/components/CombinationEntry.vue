<script setup>
import {computed} from 'vue'
import {waveColor} from '../domain/numbers'
import {zodiacs} from '../domain/plays'
import {zodiacGroups} from '../domain/zodiac'

const props=defineProps({
 group:{type:String,required:true},play:{type:String,required:true},plays:{type:Array,required:true},size:{type:Number,required:true},
 mode:{type:String,required:true},selected:{type:Array,required:true},heads:{type:Array,required:true},tails:{type:Array,required:true},
 amount:{type:[String,Number],default:''},context:{type:Object,default:null},count:{type:Number,required:true},ready:Boolean,busy:Boolean,yearZodiac:{type:String,default:''}
})
const emit=defineEmits(['play','mode','toggle','move','update:amount','submit','reset'])
const category=computed(()=>props.group==='生肖连'),single=computed(()=>props.group==='不中')
const options=Array.from({length:49},(_,i)=>i+1),columns=Array.from({length:5},(_,i)=>options.slice(i*10,i===4?49:(i+1)*10))
const zodiacCards=computed(()=>{
 if(!zodiacs.includes(props.yearZodiac))return zodiacs.map(name=>({name,numbers:[]}))
 return zodiacGroups(props.yearZodiac).map(row=>({name:row.zodiac,numbers:row.numbers}))
})
const format=(value,places)=>value==null?'—':Number(Number(value).toFixed(places)).toString()
const percent=value=>value==null?'—':`${format(value,2)}%`
const rebate=computed(()=>{
 const c=props.context;if(c?.rebateEnabled===false)return ''
 return c?.rebateRateB==null||Number(c.rebateRateB)===Number(c.rebateRate)?`返水：${percent(c?.rebateRate)}`:`返水A：${percent(c?.rebateRate)}　返水B：${percent(c?.rebateRateB)}`
})
const selectedCount=computed(()=>props.mode==='drag'?props.heads.length+props.tails.length:props.selected.length)
const ballClass=n=>({'#cf5360':'ball-red','#3478cb':'ball-blue','#19a875':'ball-green'}[waveColor(n)])
const dragHint=computed(()=>single.value?`提示：拖头模式将以"胆码 ∪ 拖码"的并集记为一条 ${props.play} 组合（共 ${props.size} 个号码）。`:`提示：拖头模式记为包含所有胆码并从拖码补足到 ${props.size} 个${category.value?'生肖':'号码'}的所有组合。`)
</script>

<template>
 <div class="combination-entry" :aria-label="`${group}选号`">
  <section class="combo-status" :class="{'category-combo-status':category}">
   <div><span>{{context?.oddsB===null?'赔率：':'赔率A：'}}{{format(context?.oddsA,3)}}</span><span v-if="context?.oddsB!==null">赔率B：{{format(context?.oddsB,3)}}{{category?`（含本年：${yearZodiac||'—'}）`:''}}</span><span v-if="context">{{rebate}}</span><span>占成：{{percent(context?.shareRate)}}</span></div>
   <p v-if="category||single">当前：{{play}}</p>
   <nav :aria-label="`${group}玩法`"><button v-for="(item,index) in plays" :key="item" :class="{active:play===item}" :aria-pressed="play===item" @click="emit('play',item)">{{single?`${index+4}不中`:item}}</button></nav>
  </section>
  <section class="combo-toolbar"><div><button :class="{active:mode==='normal'}" :aria-pressed="mode==='normal'" @click="emit('mode','normal')">普通模式</button><button :class="{active:mode==='drag'}" :aria-pressed="mode==='drag'" @click="emit('mode','drag')">拖头模式</button><span>{{category||single?`需选 ${size} 个${category?'生肖':'号码'}`:`当前玩法：${play}（选${size}个）`}}</span></div><div>单注金额　<input :value="amount" aria-label="单注金额" type="number" min="0.01" step="0.01" placeholder="金额" @input="emit('update:amount',$event.target.value)" /><button :disabled="!ready" @click="emit('submit')">{{busy?'提交中...':'下注'}}</button><button :disabled="busy" @click="emit('reset')">重置</button></div></section>
  <section v-if="mode==='drag'" class="drag-panel" :class="{'category-drag':category}">
   <div class="drag-columns"><div v-for="groupKey in ['heads','tails']" :key="groupKey" class="drag-group" :data-combination-group="groupKey"><h3>{{groupKey==='heads'?'胆码':'拖码'}}</h3>
    <div v-if="category" class="drag-category-grid"><button v-for="card in zodiacCards" :key="card.name" :aria-label="card.name" :aria-pressed="(groupKey==='heads'?heads:tails).includes(card.name)" :class="{selected:(groupKey==='heads'?heads:tails).includes(card.name),disabled:(groupKey==='heads'?tails:heads).includes(card.name)}" @click="emit('move',groupKey,card.name)"><b>{{card.name}}</b><span aria-hidden="true"><i v-for="n in card.numbers" :key="n" :class="ballClass(n)">{{String(n).padStart(2,'0')}}</i></span></button></div>
    <div v-else class="drag-number-grid"><div v-for="(column,index) in columns" :key="index" class="drag-number-column"><button v-for="n in column" :key="n" :aria-label="String(n).padStart(2,'0')" :aria-pressed="(groupKey==='heads'?heads:tails).includes(n)" :class="{selected:(groupKey==='heads'?heads:tails).includes(n),disabled:(groupKey==='heads'?tails:heads).includes(n)}" @click="emit('move',groupKey,n)"><i :class="ballClass(n)">{{String(n).padStart(2,'0')}}</i><span>{{(groupKey==='heads'?heads:tails).includes(n)?'已加入':'点击加入'}}{{groupKey==='heads'?'胆码':'拖码'}}</span></button></div></div>
   </div></div><p>{{dragHint}}</p>
  </section>
  <section v-else class="combo-selection" :class="{'category-mode':category}" :aria-label="`${group}普通选号`">
   <template v-if="category"><button v-for="card in zodiacCards" :key="card.name" :aria-label="card.name" :aria-pressed="selected.includes(card.name)" :class="{selected:selected.includes(card.name)}" @click="emit('toggle',card.name)"><b>{{card.name}}</b><span aria-hidden="true"><i v-for="n in card.numbers" :key="n" :class="ballClass(n)">{{String(n).padStart(2,'0')}}</i></span></button></template>
   <template v-else><button v-for="n in options" :key="n" :aria-label="String(n).padStart(2,'0')" :aria-pressed="selected.includes(n)" :class="{selected:selected.includes(n)}" @click="emit('toggle',n)"><i :class="ballClass(n)">{{String(n).padStart(2,'0')}}</i><span>{{selected.includes(n)?'已选择':'点击选择'}}</span></button></template>
  </section>
  <section class="combo-footer" aria-label="当前选择汇总" aria-live="polite">已选数量：<b>{{selectedCount}}</b> / {{size}}　　<template v-if="!single">组合注数：<b>{{count}}</b>　　</template>当前模式：<b>{{mode==='drag'?'拖头模式':'普通模式'}}</b></section>
 </div>
</template>
