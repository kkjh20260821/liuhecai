<script setup>
import {computed} from 'vue'
import {waveColor} from '../domain/numbers'

const props=defineProps({
 play:{type:String,required:true},plays:{type:Array,required:true},size:{type:Number,required:true},
 mode:{type:String,required:true},selected:{type:Array,required:true},heads:{type:Array,required:true},tails:{type:Array,required:true},
 amount:{type:[String,Number],default:''},context:{type:Object,default:null},count:{type:Number,required:true},total:{type:Number,required:true},ready:Boolean,busy:Boolean
})
const emit=defineEmits(['play','mode','toggle','move','update:amount','submit','reset'])
const cards=Array.from({length:10},(_,tail)=>({tail,numbers:Array.from({length:49},(_,i)=>i+1).filter(n=>n%10===tail)}))
const format=(value,places)=>value==null?'—':Number(Number(value).toFixed(places)).toString()
const percent=value=>value==null?'—':`${format(value,2)}%`
const rebate=computed(()=>{
 const c=props.context
 if(c?.rebateEnabled===false)return ''
 return c?.rebateRateB==null||Number(c.rebateRateB)===Number(c.rebateRate)?`返水：${percent(c?.rebateRate)}`:`返水A：${percent(c?.rebateRate)}　返水B：${percent(c?.rebateRateB)}`
})
const selectedCount=computed(()=>props.mode==='drag'?props.heads.length+props.tails.length:props.selected.length)
const ballClass=n=>({'#cf5360':'ball-red','#3478cb':'ball-blue','#19a875':'ball-green'}[waveColor(n)])
</script>

<template>
 <div class="tail-entry" aria-label="尾数连选号">
  <section data-tail-panel class="combo-status category-combo-status">
   <div><span>{{context?.oddsB===null?'赔率：':'赔率A：'}}{{format(context?.oddsA,3)}}</span><span v-if="context?.oddsB!==null">赔率B：{{format(context?.oddsB,3)}}（含0尾）</span><span v-if="context">{{rebate}}</span><span>占成：{{percent(context?.shareRate)}}</span></div>
   <p>当前：{{play}}</p>
   <nav aria-label="尾数连玩法"><button v-for="item in plays" :key="item" :class="{active:play===item}" :aria-pressed="play===item" @click="emit('play',item)">{{item}}</button></nav>
  </section>
  <section data-tail-panel class="combo-toolbar">
   <div class="combo-mode-controls"><div class="combo-mode-switch" role="group" aria-label="选号模式"><button :class="{active:mode==='normal'}" :aria-pressed="mode==='normal'" @click="emit('mode','normal')">普通模式</button><button :class="{active:mode==='drag'}" :aria-pressed="mode==='drag'" @click="emit('mode','drag')">拖头模式</button></div><span class="combo-selection-hint">需选 {{size}} 个尾数</span></div>
   <div class="combo-entry-controls"><label for="combo-unit-amount">单注金额</label><input id="combo-unit-amount" :value="amount" type="number" min="0.01" step="0.01" placeholder="输入金额" inputmode="decimal" @input="emit('update:amount',$event.target.value)" /><button class="combo-submit" :disabled="!ready" @click="emit('submit')">下注</button><button :disabled="busy" @click="emit('reset')">重置</button></div>
  </section>
  <section v-if="mode==='drag'" data-tail-panel class="drag-panel category-drag">
   <div class="drag-columns"><div v-for="group in ['heads','tails']" :key="group" class="drag-group" :data-tail-group="group">
    <h3><span>{{group==='heads'?'胆码':'拖码'}}</span><small>已选 {{(group==='heads'?heads:tails).length}} 个</small></h3>
    <div class="drag-category-grid"><button v-for="card in cards" :key="card.tail" :aria-label="`${card.tail}尾`" :aria-pressed="(group==='heads'?heads:tails).includes(card.tail)" :title="(group==='heads'?tails:heads).includes(card.tail)?`已作为${group==='heads'?'拖码':'胆码'}，点击转为${group==='heads'?'胆码':'拖码'}`:`点击选择${group==='heads'?'胆码':'拖码'}`" :class="{selected:(group==='heads'?heads:tails).includes(card.tail),'assigned-elsewhere':(group==='heads'?tails:heads).includes(card.tail)}" @click="emit('move',group,card.tail)"><b>{{card.tail}} 尾</b><span class="play-number-balls" aria-hidden="true"><i v-for="n in card.numbers" :key="n" :class="ballClass(n)">{{String(n).padStart(2,'0')}}</i></span></button></div>
   </div></div>
   <p>提示：拖头模式记为包含所有胆码并从拖码补足到 {{size}} 个尾数的所有组合。</p>
  </section>
  <section v-else data-tail-panel class="combo-selection category-mode" aria-label="普通尾数选号"><button v-for="card in cards" :key="card.tail" :aria-label="`${card.tail}尾`" :aria-pressed="selected.includes(card.tail)" :class="{selected:selected.includes(card.tail)}" @click="emit('toggle',card.tail)"><b>{{card.tail}}尾</b><span class="play-number-balls" aria-hidden="true"><i v-for="n in card.numbers" :key="n" :class="ballClass(n)">{{String(n).padStart(2,'0')}}</i></span></button></section>
  <section data-tail-panel class="combo-footer" aria-label="当前选择汇总" aria-live="polite"><span>已选数量 <b>{{selectedCount}}</b><small>/ {{size}}</small></span><span>组合注数 <b>{{count}}</b></span><span>当前模式 <b>{{mode==='drag'?'拖头模式':'普通模式'}}</b></span><span class="combo-total">合计金额 <strong>{{total.toFixed(2)}}</strong><small>元</small></span></section>
 </div>
</template>
