<script setup>
import { waveColor } from '../domain/numbers'
import {persistedMoney} from '../domain/dataCenterSettlement'
defineProps({ rows: Array, mode: String, layout: String })
defineEmits(['source'])
const money = value => value == null ? '—' : Number(value).toFixed(2)
</script>
<template>
  <div class="dc-table-scroll"><table class="dc-table"><thead><tr><th>{{ layout==='COMBINATION'?'号码组合':layout==='SELECTION'?'名称':'号码' }}</th><th>赔率</th><th>已录金额<span v-if="mode==='金额'">↓</span></th><th>输赢</th><th v-if="mode==='次数'">次数↓</th><th>补货</th></tr></thead><tbody>
    <tr v-for="row in rows" :key="row.key" :data-selection="row.selection" :data-play="row.playCode"><td><b :style="row.number?{color:waveColor(row.number)}:{}">{{ row.number?String(row.number).padStart(2,'0'):row.selection }}</b><small v-if="row.zodiac">{{ row.zodiac }}</small></td><td>{{ Number(row.amount)>0?money(row.averageOdds):'-' }}</td><td><button v-if="Number(row.amount)>0" class="dc-source-amount" :aria-label="`查看 ${row.selection} 来源`" @click="$emit('source',row)">{{ money(row.amount) }}</button><span v-else>{{ money(row.amount) }}</span></td><td :class="{'dc-settled-positive':row.settlement?.status==='SETTLED'&&row.profitLoss&&!row.profitLoss.startsWith('-'),'dc-settled-negative':row.settlement?.status==='SETTLED'&&row.profitLoss?.startsWith('-')}" :title="row.settlement?.status==='SETTLED'?'已保存收单方净额':'尚无完整结算回执'">{{ row.settlement?persistedMoney(row.profitLoss):money(row.profitLoss) }}</td><td v-if="mode==='次数'">{{ row.betCount }}</td><td class="dc-supply">— <i>|</i> {{ money(row.replenishmentAmount) }}</td></tr>
  </tbody></table></div>
</template>
