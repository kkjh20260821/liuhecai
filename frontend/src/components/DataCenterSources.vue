<script setup>
import { nextTick, onBeforeUnmount, ref, watch } from 'vue'
import { api } from '../api'
import { waveColor } from '../domain/numbers'
import {identity} from '../state/account'
const emit = defineEmits(['closed','changed'])
const scope=ref(null), data=ref(null), loading=ref(false), error=ref(''), changed=ref(false), panel=ref(null)
let generation=0, trigger=null, oldOverflow='',controller,disposed=false
const money=value=>value==null?'—':Number(value).toLocaleString('zh-CN',{minimumFractionDigits:2,maximumFractionDigits:2})
const odds=value=>value==null?'—':Number(value).toFixed(2)
const rate=value=>value==null?'—':Number(value).toLocaleString('zh-CN',{maximumFractionDigits:2})+'%'
const time=value=>{if(!value)return '—';const date=new Date(value);return Number.isFinite(date.getTime())?new Intl.DateTimeFormat('zh-CN',{hour:'2-digit',minute:'2-digit',second:'2-digit',hour12:false}).format(date):'—'}
async function load(page=1) {
  if(!scope.value||disposed)return
  const own=++generation,owner=identity.account?.id;controller?.abort();const abort=new AbortController();controller=abort
  const timeout=setTimeout(()=>abort.abort(),15000)
  loading.value=true; error.value=''; data.value=null
  try {
    const response=await api.get('/api/data-center/play-bet-records?'+new URLSearchParams({...scope.value.query,page,pageSize:10}),{signal:abort.signal})
    if(own===generation&&!disposed&&owner===identity.account?.id)data.value=response
  } catch(e){if(own===generation&&!disposed){error.value=e.name==='AbortError'?'投注来源读取超时，请重试':e.message;changed.value=['DATA_CENTER_CHANGED','ISSUE_CHANGED'].includes(e.payload?.code)}}
  finally{clearTimeout(timeout);if(controller===abort)controller=undefined;if(own===generation&&!disposed)loading.value=false}
}
async function open(query,title) {
  trigger=document.activeElement;oldOverflow=document.body.style.overflow;document.body.style.overflow='hidden'
  scope.value={query,title};changed.value=false;await nextTick();panel.value?.focus();await load()
}
function close(){if(!scope.value)return;generation++;controller?.abort();loading.value=false;scope.value=null;data.value=null;document.body.style.overflow=oldOverflow;if(trigger?.isConnected)trigger.focus?.();emit('closed')}
function keys(event){
  if(event.key==='Escape'){event.preventDefault();close();return}
  if(event.key!=='Tab')return
  const controls=[...panel.value.querySelectorAll('button:not([disabled]),[tabindex="0"]')],first=controls[0],last=controls.at(-1)
  if(event.shiftKey&&(document.activeElement===first||document.activeElement===panel.value)){event.preventDefault();last?.focus()}
  else if(!event.shiftKey&&(document.activeElement===last||document.activeElement===panel.value)){event.preventDefault();first?.focus()}
}
onBeforeUnmount(()=>{disposed=true;generation++;controller?.abort();if(scope.value)document.body.style.overflow=oldOverflow})
watch(()=>identity.account?.id,close,{flush:'sync'})
defineExpose({open,close})
</script>
<template>
  <Teleport to="body"><div v-if="scope" class="dc-modal-mask" @click.self="close" @keydown="keys"><section ref="panel" class="dc-source-dialog" role="dialog" aria-modal="true" aria-label="投注来源列表" tabindex="-1">
    <header><h2>投注列表 - {{ scope.title }} / 期数 {{ scope.query.issueNumber }}</h2><button type="button" aria-label="关闭来源列表" @click="close">×</button></header>
    <div class="dc-source-content dc-source-scroll">
    <p v-if="loading" class="dc-source-state" role="status">正在加载投注明细...</p>
    <div v-else-if="error" class="dc-source-state error" role="alert">{{ error }} <button @click="changed?(close(),emit('changed')):load()">{{ changed?'关闭并刷新':'重试' }}</button></div>
    <p v-else-if="data&&!data.items.length" class="dc-source-state">暂无投注记录</p>
    <template v-else-if="data"><table class="dc-source-table"><colgroup><col class="source-issue-col"><col class="source-account-col"><col class="source-period-col"><col class="source-bet-col"><col class="source-money-col"><col class="source-share-col"><col class="source-rebate-col"><col class="source-type-col"></colgroup><thead><tr><th>期数/时间</th><th>账号</th><th>期数</th><th>下注内容@赔率</th><th>下注金额</th><th>占成金额</th><th>退水</th><th>类型</th></tr></thead><tbody><tr v-for="row in data.items" :key="row.itemId"><td><b>{{ row.issueNumber }}期</b><small>{{ time(row.createdAt) }}</small></td><td>{{ row.salesperson }}</td><td>{{ row.issueNumber }}</td><td><span :style="row.betNumber?{color:waveColor(row.betNumber)}:{}">{{ row.betNumber?String(row.betNumber).padStart(2,'0'):row.selection?.replaceAll(',',', ') }}</span><em>@{{ odds(row.odds) }}</em></td><td>{{ money(row.amount) }}</td><td>{{ money(row.shareAmount) }}</td><td>{{ rate(row.rebateRate) }}</td><td :title="row.rawText">下注</td></tr></tbody></table>
    <div class="dc-source-pagination"><span>第 {{ data.page }} / {{ Math.max(1,Math.ceil(data.total/data.pageSize)) }} 页，共 {{ data.total }} 条</span><div><button :disabled="loading||data.page<=1" @click="load(data.page-1)">上一页</button><button :disabled="loading||!data.hasMore" @click="load(data.page+1)">下一页</button></div></div></template>
    </div>
  </section></div></Teleport>
</template>
<style scoped>
.dc-modal-mask{display:grid;place-items:center;justify-content:normal;z-index:3250;background:#0f172a7a;padding:20px;backdrop-filter:blur(4px);overscroll-behavior:contain;overflow-y:auto}.dc-source-dialog{min-width:auto;color:#606266;background:#fff;border-radius:4px;width:min(800px,calc(100vw - 24px));max-width:calc(100vw - 16px);max-height:none;overflow:hidden;box-shadow:0 2px 12px #0003;display:block;font-family:-apple-system,BlinkMacSystemFont,"PingFang SC","Microsoft YaHei","Segoe UI",sans-serif;font-synthesis:none;font-size:12px;line-height:normal}.dc-source-dialog>header{justify-content:space-between;align-items:center;height:55px;padding:0 16px;display:flex;border:0;flex-shrink:0;gap:0}.dc-source-dialog h2{color:#303133;margin:0;font-size:18px;font-weight:400}.dc-source-dialog>header>button{color:#909399;cursor:pointer;background:none;border:0;width:32px;height:32px;padding:0;font-size:24px;line-height:30px;flex:none}.dc-source-dialog>header>button:hover{color:#409eff}.dc-source-content{min-height:220px;max-height:496px;padding:0 16px 16px;overflow:auto}.dc-source-state{color:#909399;justify-content:center;align-items:center;min-height:220px;display:flex;margin:0}.dc-source-state.error{color:#f56c6c;gap:8px}.dc-source-table{border-collapse:collapse;table-layout:fixed;color:#606266;width:100%;font-size:13px;min-width:0}.dc-source-table th,.dc-source-table td{border:1px solid #dcdfe6}.dc-source-table th{color:#303133;text-align:left;white-space:nowrap;background:#f5f7fa;height:40px;padding:0 10px;font-weight:500}.dc-source-table td{text-overflow:ellipsis;white-space:nowrap;background:#fff;height:51px;padding:5px 10px;overflow:hidden}.dc-source-table tbody tr:nth-child(2n) td{background:#fafafa}.dc-source-table th:nth-child(n+5),.dc-source-table td:nth-child(n+5){text-align:right}.dc-source-table th:last-child,.dc-source-table td:last-child{text-align:center}.dc-source-table td:first-child b,.dc-source-table td:first-child small{display:block}.dc-source-table td:first-child b{color:#606266;font-weight:400}.dc-source-table td:first-child small{color:#909399;margin-top:4px;font-size:11px}.dc-source-table td:nth-child(4) span{font-weight:500}.dc-source-table td:nth-child(4) em{color:#409eff;margin-left:3px;font-style:normal}.source-issue-col{width:116px}.source-account-col,.source-period-col{width:92px}.source-bet-col{width:132px}.source-money-col,.source-share-col{width:92px}.source-rebate-col{width:64px}.source-type-col{width:58px}.dc-source-table td:last-child{color:#606266;cursor:default}.dc-source-pagination{color:#909399;justify-content:space-between;align-items:center;min-height:48px;font-size:12px;display:flex}.dc-source-pagination>div{gap:8px;display:flex}.dc-source-pagination button{color:#606266;cursor:pointer;background:#fff;border:1px solid #dcdfe6;border-radius:4px;height:28px;padding:0 12px}.dc-source-pagination button:hover:not(:disabled){color:#409eff;border-color:#409eff}.dc-source-pagination button:disabled{opacity:.45;cursor:not-allowed}@media(max-width:760px){.dc-source-table{min-width:720px}.dc-source-dialog h2{font-size:18px}.dc-source-dialog>header{padding:0 16px}}
</style>
