<script setup>
import {computed,nextTick,onBeforeUnmount,onMounted,ref,watch} from 'vue'
import {api} from '../api'
import {manualSeven,settlementContext,settlementPreview,centsLabel} from '../domain/referenceSettlement'
const props=defineProps({row:{type:Object,required:true},zIndex:{type:Number,default:1400}}),emit=defineEmits(['close'])
const context=ref(null),numbers=ref(Array(7).fill('')),drawMode=ref('MANUAL'),oddsMode=ref(''),result=ref(null),error=ref(''),loading=ref(false),busy=ref(false),dialog=ref(null),closeButton=ref(null)
const totals=[['stake','本金'],['payout','派奖'],['rebate','返水'],['playerNet','玩家净额'],['operatorNet','收单方净额'],['allocatedShare','占成分配'],['retained','保留净额']]
const savedText=computed(()=>context.value?.savedDraw?.numbers.map(n=>String(n).padStart(2,'0')).join(' · '))
let sequence=0,loadSequence=0,controller,disposed=false,trigger,oldOverflow
function invalidate(){sequence++;controller?.abort();result.value=null;busy.value=false;error.value=''}
watch([()=>numbers.value.join('|'),drawMode,oddsMode],invalidate,{flush:'sync'})
async function load(){
  invalidate();const own=sequence,loadId=++loadSequence;loading.value=true;context.value=null;const ownController=new AbortController();controller=ownController;const timeout=setTimeout(()=>ownController.abort(),15000)
  try{const data=settlementContext(await api.get(`/api/bets/tema/${encodeURIComponent(props.row.id)}/settlement-context`,{signal:ownController.signal}),props.row.id);if(disposed||own!==sequence)return;context.value=data;drawMode.value=data.savedDraw?'SAVED':'MANUAL'}
  catch(e){if(!disposed&&own===sequence)error.value=e.name==='AbortError'?'原单读取超时，请重试':e.message}
  finally{clearTimeout(timeout);if(!disposed&&loadId===loadSequence)loading.value=false}
}
async function calculate(){
  if(!context.value||busy.value||loading.value)return
  invalidate();let input
  try{if(!['GROSS','NET'].includes(oddsMode.value))throw new Error('请选择赔率含本或净利口径');input={expectedRevision:context.value.orderRevision,modelVersion:context.value.modelVersion,oddsMode:oddsMode.value,drawMode:drawMode.value,...(drawMode.value==='MANUAL'?{numbers:manualSeven(numbers.value)}:{expectedDrawCheck:context.value.drawCheck})}}
  catch(e){error.value=e.message;return}
  const own=sequence,snapshot=context.value;busy.value=true;const ownController=new AbortController();controller=ownController;const timeout=setTimeout(()=>ownController.abort(),15000)
  try{const raw=await api.post(`/api/bets/tema/${encodeURIComponent(props.row.id)}/settlement-preview`,input,{signal:ownController.signal});if(disposed||own!==sequence||snapshot!==context.value)return;result.value=settlementPreview(raw,snapshot,input)}
  catch(e){if(!disposed&&own===sequence)error.value=e.name==='AbortError'?'试算超时，输入已保留，可重试':e.message}
  finally{clearTimeout(timeout);if(!disposed&&own===sequence)busy.value=false}
}
function close(){emit('close')}
function keys(e){
  if(e.key==='Escape'){e.preventDefault();e.stopPropagation();close();return}
  if(e.key!=='Tab')return
  const controls=[...dialog.value.querySelectorAll('button:not([disabled]),input:not([disabled]),select:not([disabled]),summary')].filter(n=>n.getClientRects().length),first=controls[0],last=controls.at(-1)
  if(e.shiftKey&&document.activeElement===first){e.preventDefault();last?.focus()}else if(!e.shiftKey&&document.activeElement===last){e.preventDefault();first?.focus()}
}
onMounted(async()=>{trigger=document.activeElement;oldOverflow=document.body.style.overflow;document.body.style.overflow='hidden';await nextTick();closeButton.value?.focus();load()})
onBeforeUnmount(()=>{disposed=true;sequence++;controller?.abort();document.body.style.overflow=oldOverflow;if(trigger?.isConnected)trigger.focus()})
</script>
<template>
 <Teleport to="body"><div class="settlement-mask" :style="{zIndex}" @click.self="close" @keydown="keys"><section ref="dialog" class="settlement-dialog" role="dialog" aria-modal="true" aria-label="结算试算">
  <header><div><h2>结算试算</h2><small>依据原单快照逐注计算</small></div><button ref="closeButton" aria-label="关闭结算试算" @click="close">×</button></header>
  <div class="settlement-body">
   <p class="settlement-note">使用参考规则试算，不会改变订单状态或账户余额。</p>
   <p v-if="loading" role="status">正在读取原单…</p>
   <template v-if="context">
    <div class="settlement-context"><b>{{context.playName}}</b><span>{{context.lotteryCode==='MACAU'?'澳门':'香港'}} · {{context.issueNumber}}期</span><span>{{context.salespersonName}}</span><span>本金 {{context.totalAmount}}</span></div>
    <details class="settlement-terms"><summary>原单赔率、返水与占成</summary><dl><dt>赔率A / B</dt><dd>{{context.terms.oddsA??'未配置'}} / {{context.terms.oddsB??'—'}}</dd><dt>返水A / B</dt><dd>{{context.terms.rebateEnabled===false?'已关闭':`${context.terms.rebateRate??'未配置'}% / ${context.terms.rebateRateB??'—'}%`}}</dd><dt>占成</dt><dd>{{context.terms.shareRate??'未配置'}}%</dd><dt>原生肖</dt><dd>{{context.terms.zodiacConfig?.yearZodiac??'—'}}</dd></dl></details>
    <form @submit.prevent="calculate">
     <div class="settlement-controls"><label>赔率口径<select v-model="oddsMode" aria-label="赔率口径"><option value="">请选择</option><option value="GROSS">含本金（本金 × 赔率）</option><option value="NET">净利润（本金 × 赔率 ＋ 本金）</option></select></label><label>开奖号码来源<select v-model="drawMode" aria-label="开奖号码来源"><option value="SAVED" :disabled="!context.savedDraw">已保存开奖结果</option><option value="MANUAL">手动输入，仅用于试算</option></select></label></div>
     <p v-if="drawMode==='SAVED'" class="settlement-draw">{{savedText}} <small>末球为特码</small></p>
     <div v-else class="settlement-seven"><label v-for="(_,i) in numbers" :key="i">{{i===6?'特码':`正码${i+1}`}}<input v-model="numbers[i]" :aria-label="`试算${i===6?'特码':`正码${i+1}`}`" inputmode="numeric" maxlength="2" autocomplete="off"></label></div>
     <p v-if="!context.savedDraw" class="settlement-hint">此期尚无已保存七球，可手动输入用于试算。</p>
     <div class="settlement-actions"><button type="button" :disabled="loading||busy" @click="load">重新读取原单</button><button type="submit" class="primary" :disabled="loading||busy">{{busy?'正在试算…':'开始试算'}}</button></div>
    </form>
   </template>
   <p v-if="error" class="settlement-error" role="alert">{{error}}</p><button v-if="!context&&!loading" @click="load">重试读取</button>
   <section v-if="result" class="settlement-result" aria-label="试算结果"><h3>{{result.betCount}} 注 · {{result.winCount}} 注命中</h3><div class="settlement-totals"><div v-for="[key,label] in totals" :key="key"><small>{{label}}</small><b>{{result.money[key]}}</b></div></div><div class="settlement-table"><table><thead><tr><th>选号</th><th>判定 / 档位</th><th>本金</th><th>派奖</th><th>返水</th><th>玩家净额</th></tr></thead><tbody><tr v-for="item in result.items" :key="item.itemId"><td>{{item.label}}</td><td>{{item.outcome==='WIN'?'命中':'未中'}} · {{item.variantCode}}</td><td>{{centsLabel(item.stakeCents)}}</td><td>{{centsLabel(item.payoutCents)}}</td><td>{{centsLabel(item.rebateCents)}}</td><td>{{centsLabel(item.playerNetCents)}}</td></tr></tbody></table></div><p class="settlement-hint">返水按有效本金逐注计算。玩家净额＝派奖＋返水－本金；收单方净额与其相反。占成按收单方净额分配。</p></section>
  </div><footer><button @click="close">返回明细</button></footer>
 </section></div></Teleport>
</template>
<style scoped>
.settlement-mask{position:fixed;inset:0;z-index:1400;background:#15243c70;display:grid;place-items:center;padding:20px}.settlement-dialog{width:min(920px,100%);max-height:calc(100dvh - 40px);background:#fff;border:1px solid #dce5ef;border-radius:16px;box-shadow:0 24px 70px #15243c40;display:flex;flex-direction:column;color:#263548;font-size:13px;line-height:1.5;overflow:hidden}.settlement-dialog>header{display:flex;justify-content:space-between;align-items:center;padding:16px 20px;border-bottom:1px solid #e5ebf3}.settlement-dialog h2{font-size:19px;margin:0}.settlement-dialog header small,.settlement-hint{font-size:12px;color:#77879c}.settlement-dialog header button{border:0;background:transparent;font-size:25px;padding:0 5px;color:#74849a}.settlement-body{padding:18px 20px;overflow:auto;overscroll-behavior:contain}.settlement-note{margin:0 0 16px;padding:10px 12px;background:#f0f6ff;border-radius:8px;color:#496889}.settlement-context{display:flex;flex-wrap:wrap;gap:8px 18px;margin-bottom:12px}.settlement-terms{border:1px solid #e0e8f2;border-radius:9px;padding:10px 12px;margin-bottom:16px}.settlement-terms summary{cursor:pointer}.settlement-terms dl{display:grid;grid-template-columns:110px 1fr;gap:5px 12px;margin:10px 0 0}.settlement-terms dt{color:#7b879a}.settlement-terms dd{margin:0;overflow-wrap:anywhere}.settlement-controls{display:grid;grid-template-columns:1fr 1fr;gap:12px}.settlement-controls label,.settlement-seven label{display:grid;gap:6px;font-size:12px;color:#52667e}.settlement-dialog select,.settlement-seven input{height:37px;min-width:0;width:100%;border:1px solid #d9e3ef;border-radius:7px;padding:0 9px;background:#fff;color:#273b53;font:inherit}.settlement-seven{display:grid;grid-template-columns:repeat(7,minmax(0,1fr));gap:8px;margin-top:16px}.settlement-seven input{text-align:center;padding:0 3px}.settlement-seven label:last-child{color:#c14b5d}.settlement-draw{padding:14px;background:#f7faff;border-radius:8px;word-break:break-word}.settlement-draw small{margin-left:10px;color:#7b879a}.settlement-actions{display:flex;justify-content:flex-end;flex-wrap:wrap;gap:8px;margin-top:14px}.settlement-dialog button:not(header button){padding:7px 12px;border:1px solid #d8e2ee;border-radius:7px;background:#fff;color:#425e80;font:inherit;cursor:pointer}.settlement-dialog button.primary{background:#2475db;border-color:#2475db;color:#fff}.settlement-dialog button:disabled{opacity:.55;cursor:default}.settlement-error{color:#bc3e4c;background:#fff0f2;border:1px solid #f2d3d9;padding:10px;border-radius:8px;overflow-wrap:anywhere}.settlement-result{margin-top:20px;border-top:1px solid #e5ebf3;padding-top:12px}.settlement-result h3{font-size:15px}.settlement-totals{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:9px}.settlement-totals>div{display:grid;gap:4px;background:#f5f8fc;border-radius:8px;padding:10px;min-width:0}.settlement-totals small{color:#7a889b}.settlement-totals b{font-size:16px;font-variant-numeric:tabular-nums;overflow-wrap:anywhere}.settlement-table{overflow:auto;margin-top:14px}.settlement-table table{width:100%;border-collapse:collapse;white-space:nowrap;font-variant-numeric:tabular-nums}.settlement-table td,.settlement-table th{text-align:left;padding:9px 11px;border-bottom:1px solid #e5ecf4}.settlement-table th{color:#75849a;font-size:12px;background:#f6f9fd}.settlement-dialog>footer{border-top:1px solid #e5ebf3;padding:12px 20px;display:flex;justify-content:flex-end}@media(max-width:600px){.settlement-mask{padding:10px}.settlement-dialog{max-height:calc(100dvh - 20px)}.settlement-body{padding:14px}.settlement-controls{grid-template-columns:1fr}.settlement-seven{gap:4px}.settlement-totals{grid-template-columns:repeat(2,minmax(0,1fr))}.settlement-seven label{font-size:10px}}
</style>
