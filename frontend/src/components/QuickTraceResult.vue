<script setup>
import {computed} from 'vue'
import {waveColor} from '../domain/numbers'
import {traceMoney,tracePlayLabel,traceRuleVersion,traceSelectors,traceFormula,traceDeclaredTotal,traceStatus,traceStatusClass,traceScope,traceSource,traceWarning,traceNormalization,traceSummary} from '../domain/quickTraceDisplay'
const props=defineProps({result:{type:Object,required:true},regionName:{type:Function,required:true},busy:Boolean})
defineEmits(['interpretation'])
const parsed=computed(()=>props.result.parseResult)
// Local executable can describe a confirmed subset; saveable is the whole-order gate.
const approved=computed(()=>props.result.executable&&props.result.saveable===true)
const summary=computed(()=>traceSummary({...props.result,executable:approved.value}))
const ballClass=value=>({'#cf5360':'ball-red','#3478cb':'ball-blue','#19a875':'ball-green'})[waveColor(value)]
const comparison=clause=>traceDeclaredTotal(parsed.value.clauses,clause)
const warning=w=>traceWarning(w.type,w.sourceSpan,parsed.value.tokens)
const fixed=value=>Number(value).toFixed(2)
</script>
<template>
 <section class="result-section">
  <div class="section-heading"><div><small>第 2 步</small><h2>拆分并识别</h2></div><span>{{regionName('DEFAULT')}} {{result.issueNumber}} · {{traceRuleVersion(result)}}</span></div>
  <div class="result-list"><article v-for="(clause,index) in parsed.clauses" :key="clause.order" class="result-card" :class="traceStatusClass(clause.status)">
   <header><div><i>{{index+1}}</i><span><b>{{tracePlayLabel(clause.play)}}</b><small>{{regionName(clause.region)}} · {{traceScope(clause.amountScope)}}</small></span></div><mark>{{traceStatus(clause.status)}}</mark></header>
   <div class="embedded-clause-summary"><p><b>投注内容</b><span>{{traceSelectors(clause.selectors)}}</span></p><footer><span>{{traceScope(clause.amountScope)}} · {{traceFormula(clause).explanation}}</span><strong>{{traceFormula(clause).formula}}</strong></footer></div>
   <details v-if="clause.expandedNumbers.length>1" class="compact-expanded"><summary><span>展开号码（{{clause.expandedNumbers.length}} 个）</span><small>{{traceFormula(clause).explanation}}</small></summary><div class="number-flow"><i v-for="(entry,i) in clause.expandedNumbers" :key="i" class="number-ball" :class="ballClass(entry.number)" :title="`来源：${entry.sourceSelector}`">{{String(entry.number).padStart(2,'0')}}</i></div></details>
   <section v-if="comparison(clause)" class="total-comparison" :class="{mismatch:!comparison(clause).matched}"><div><span>{{comparison(clause).label}} <b>¥{{fixed(comparison(clause).calculated)}}</b></span><span>声明合计 <b>¥{{fixed(comparison(clause).declared)}}</b></span></div><p v-if="comparison(clause).matched">声明金额与正文一致。</p><p v-else><strong>金额不一致</strong> · 声明比正文{{comparison(clause).difference>=0?'多':'少'}} ¥{{fixed(Math.abs(comparison(clause).difference))}}，请核对。</p><small>系统金额按正文计算，原文及声明金额保留供核对。</small></section>
   <div v-if="clause.warnings.length" class="warning-list"><p v-for="(w,i) in clause.warnings" :key="i"><b>{{warning(w)}}</b><span>{{w.message}}</span></p></div>
  </article></div>
  <article v-for="(block,index) in parsed.unresolvedBlocks||[]" :key="index" class="result-card is-warning review-block"><header><b>{{block.reason==='UNCLASSIFIED_BOUNDARY_TEXT'?'待确认文字':'待复核分组'}}</b><mark>需要人工确认</mark></header><div class="source-text"><small>原文片段</small><span>{{traceSource(block.sourceSpan)}}</span></div><div v-if="block.reason!=='UNCLASSIFIED_BOUNDARY_TEXT'" class="money-row"><span><small>原文单价</small><b>¥{{traceMoney(block.statedAmount)}}</b></span><span><small>待复核金额</small><b>¥{{traceMoney(block.knownTotal)}}</b></span></div><div class="warning-list"><p>{{block.reason==='UNCLASSIFIED_BOUNDARY_TEXT'?'已保留完整业务明细；请核对这段文字是否只是称呼或附言。':['INVALID_SELECTION_GROUP','EXCESS_COMBINATION_ARITY'].includes(block.reason)?'本组不计入金额，保留原文供核对。':'金额已保留，玩法或选择内容尚待确认。'}}</p></div></article>
  <p v-if="!parsed.clauses.length&&!parsed.unresolvedBlocks?.length" class="empty-result">没有识别出可核对的投注内容。</p>
 </section>
 <section v-if="parsed.interpretations?.length||parsed.interpretationSearchComplete===false" class="annotation-review"><h3>可核对的完整解释</h3><p>以下解释已通过整单计算校验。请核对改字和附言含义；原单仍保留原来的状态。</p><p v-if="parsed.interpretationSearchComplete===false">解释结果待核对，搜索未穷尽，请分段核对。</p><article v-for="(candidate,index) in parsed.interpretations||[]" :key="index" class="result-card"><p v-for="(correction,i) in candidate.corrections" :key="i">“{{traceSource(correction.sourceSpan)}}” → {{correction.replacement?`“${correction.replacement}”`:'附言'}}（{{correction.reason}}）</p><div class="source-text"><span>{{candidate.interpretedText}}</span></div><p v-for="(clause,i) in candidate.clauses" :key="i">{{tracePlayLabel(clause.play)}} · {{clause.betCount}} 注 · ¥{{traceMoney(clause.totalAmount)}}</p><p><b>合计 {{candidate.betCount}} 注，¥{{traceMoney(candidate.totalAmount)}}</b></p><button type="button" :disabled="busy" @click="$emit('interpretation',candidate.interpretedText)">载入此解释重新试算</button></article></section>
 <slot/>
 <section class="gate-card" :class="approved?'passed':'blocked'"><span class="gate-step">第 3 步　金额汇总</span><div><i>{{approved?'✓':'!'}}</i><span><b>{{approved?'核对通过，可以进入正式流程':'核对未通过，正式入单会阻断'}}</b><small>{{summary.message}}</small></span></div><dl><div><dt>识别段数</dt><dd>{{parsed.clauses.length}}</dd></div><div><dt>{{approved?'总注数':'已识别注数'}}</dt><dd>{{summary.count}}</dd></div><div><dt>{{summary.label}}</dt><dd>¥ {{traceMoney(summary.amount)}}</dd></div></dl></section>
 <section v-if="parsed.warnings.length" class="global-warnings"><h3>整单提醒</h3><p v-for="(w,i) in parsed.warnings" :key="i"><b>{{warning(w)}}</b><span>{{w.message}}</span></p></section>
 <section v-if="parsed.normalizationEdits?.length" class="global-warnings normalization-evidence"><h3>自动兼容记录</h3><p v-for="(edit,i) in parsed.normalizationEdits" :key="i"><b>{{traceNormalization(edit.type)}}</b><span>“{{edit.originalText}}”按“{{edit.normalizedText}}”识别，原文位置 [{{edit.sourceSpan.start}}, {{edit.sourceSpan.end}})</span></p></section>
</template>
