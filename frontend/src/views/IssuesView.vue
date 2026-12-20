<script setup>
import { computed, onMounted, onUnmounted, ref, watch } from 'vue'
import { api } from '../api'
import IssueSalesSidebar from '../components/IssueSalesSidebar.vue'
import '../issues.css'

// History selection is independent of the active intake market in the header.
const lottery=ref('MACAU'),loadedLottery=ref('MACAU'),page=ref(1),pageSize=20,rows=ref([]),total=ref(0)
const settings=ref(null),openTime=ref(''),loading=ref(false),saving=ref(false),error=ref(''),notice=ref('')
const normalizeTime=value=>value?.length===5?value+':00':value
const name=computed(()=>lottery.value==='MACAU'?'澳门':'香港')
const historyName=computed(()=>loadedLottery.value==='MACAU'?'澳门':'香港')
const dirty=computed(()=>!!settings.value&&normalizeTime(openTime.value)!==settings.value.openTime)
const validTime=computed(()=>/^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/.test(openTime.value))
const canSave=computed(()=>lottery.value==='MACAU'&&settings.value&&!loading.value&&!saving.value&&validTime.value&&(dirty.value||settings.value.pending))
const statusNames={OPEN:'开盘',CLOSED:'关盘',SETTLED:'已结算'},colors={red:'#e36170',blue:'#5d8fdb',green:'#29bc80'}
let generation=0,polling=false,timer,lastFull=0,controller=null,timeout=null,disposed=false
const displayDate=value=>value?value.replace('T',' ').slice(5,19):'—'
const signature=items=>JSON.stringify(items.map(r=>[r.lotteryCode,r.issueNumber,r.current,r.status,r.openAt,r.drawAt,r.winningNumbers]))
const scopeQuery=()=>new URLSearchParams({lotteryCode:lottery.value,page:page.value,pageSize})
function requestScope(){controller?.abort();clearTimeout(timeout);controller=new AbortController();timeout=setTimeout(()=>controller.abort(),15000);return controller.signal}
function message(e){return e.name==='AbortError'?'读取超时，请重试':e.message}
function applySettings(value,preserveDraft,acceptRevision=false){
  const keep=preserveDraft&&dirty.value,previous=settings.value
  settings.value=keep&&!acceptRevision?{...value,openTime:previous.openTime,revision:previous.revision}:value
  if(!keep)openTime.value=value.openTime
}
async function getSettings(code,signal){
  const current=await api.get(`/api/issue-settings/${code}`,{signal})
  if(code==='MACAU')return current
  const macau=await api.get('/api/issue-settings/MACAU',{signal})
  return {...current,openTime:macau.openTime}
}
async function load(preserveDraft=true){
  const own=++generation,code=lottery.value,signal=requestScope();loading.value=true;error.value=''
  try{
    const [data,config]=await Promise.all([api.get('/api/issues?'+scopeQuery(),{signal}),getSettings(code,signal)])
    if(own!==generation||disposed)return
    const last=Math.max(1,Math.ceil(data.total/pageSize))
    if(page.value>last){page.value=last;return}
    rows.value=data.items;total.value=data.total;loadedLottery.value=code;applySettings(config,preserveDraft);lastFull=Date.now()
  }catch(e){if(own===generation&&!disposed)error.value=message(e)}
  finally{if(own===generation){loading.value=false;clearTimeout(timeout)}}
}
async function poll(){
  if(disposed||document.hidden||loading.value||saving.value||polling||!settings.value||error.value)return
  polling=true;const own=++generation,code=lottery.value,signal=requestScope()
  try{
    const [status,config]=await Promise.all([api.get('/api/issues/status?'+scopeQuery(),{signal}),getSettings(code,signal)])
    if(own!==generation||disposed)return
    applySettings(config,true)
    // Status responses omit counts; only a full read may replace them.
    if(signature(status)!==signature(rows.value)||Date.now()-lastFull>=30000)await load(true)
  }catch(e){if(own===generation&&!disposed)error.value=message(e)}
  finally{polling=false;if(own===generation)clearTimeout(timeout)}
}
function savedMessage(result){
  if(typeof result.message==='string'&&result.message)return result.message
  if(result.schedulingAvailable===false)return result.message||'个人开盘时间已保存；自动开盘尚未接入，当前期安排仍以导入目录为准。'
  if(result.currentScheduleUsesPersonalOpening===false)return '个人开盘时间已保存；本期按管理员单独安排，个人设置用于后续按账户时间开盘的期次。'
  if(result.pending)return result.effectiveIssueNumber?`开盘时间已保存，${result.effectiveIssueNumber} 期起生效`:`开盘时间已保存，${result.effectiveAfterIssue} 期之后的下一期起生效`
  return '开盘时间已保存，已立即对本期生效'
}
async function saveTime(){
  if(!canSave.value)return
  const code=lottery.value,wanted=normalizeTime(openTime.value),expectedRevision=settings.value.revision,own=++generation,signal=requestScope()
  saving.value=true;error.value='';notice.value=''
  try{
    const result=await api.put(`/api/issue-settings/${code}`,{openTime:wanted,expectedRevision},{signal})
    if(own!==generation||disposed)return
    applySettings(result,false);notice.value=savedMessage(result)
  }catch(e){
    if(own!==generation||disposed)return
    if(!e.status||e.status>=500){
      try{const current=await getSettings(code,requestScope());if(own!==generation||disposed)return
        if(current.openTime===wanted){applySettings(current,false);notice.value=savedMessage(current);return}
      }catch(_){}
    }
    if(own!==generation||disposed)return
    error.value=e.status===403?'当前账户没有修改开盘时间的权限，请联系管理员':message(e)
    if(e.payload?.code==='ISSUE_SETTINGS_CHANGED'){
      try{const current=await getSettings(code,requestScope());if(own===generation&&!disposed)applySettings(current,true,true)}catch(_){}
    }
  }finally{if(own===generation){saving.value=false;clearTimeout(timeout)}}
}
function changeLottery(code){if(saving.value||code===lottery.value)return;lottery.value=code}
watch([lottery,page],([next],[previous])=>{if(next!==previous){page.value=1;settings.value=null;openTime.value=''}notice.value='';load(next===previous)})
function refresh(){if(!saving.value)return load(true)}
onMounted(()=>{load(false);timer=setInterval(poll,5000);document.addEventListener('visibilitychange',poll);window.addEventListener('dfh:refresh',refresh)})
onUnmounted(()=>{disposed=true;generation++;controller?.abort();clearTimeout(timeout);clearInterval(timer);document.removeEventListener('visibilitychange',poll);window.removeEventListener('dfh:refresh',refresh)})
</script>

<template>
  <div class="issues-page">
    <IssueSalesSidebar />
    <section class="issues-main">
      <p v-if="settings?.continuousIntake" class="issues-success" role="status">全天可录单，不受每日开盘时间限制；开奖截止后，新订单归入下一期。</p>
      <section class="issues-command panel">
        <div class="issues-selector"><small>彩种切换</small><div class="issues-tabs" role="group" aria-label="选择开奖彩种"><button v-for="(label,code) in {MACAU:'澳门',HONGKONG:'香港'}" :key="code" :disabled="saving" :class="{active:lottery===code}" :aria-pressed="lottery===code" @click="changeLottery(code)">{{ label }}</button></div></div>
        <div class="issues-schedule"><div v-if="!settings?.continuousIntake" class="issues-opening"><label><span>每日开盘</span><input v-model="openTime" type="time" step="1" aria-label="我的每日开盘时间" :disabled="loading||saving||!settings||lottery!=='MACAU'" /></label><button v-if="lottery==='MACAU'" class="button button-primary" :disabled="!canSave" @click="saveTime">{{ saving?'保存中…':'保存时间' }}</button></div><div class="issues-draw-time"><span>每日开奖</span><b>{{ settings?.drawTime||'—' }}</b></div></div>
      </section>
      <p v-if="notice" role="status" class="issues-success">{{ notice }}</p>
      <p v-if="error" role="alert" class="issues-error">{{ error }} <button class="button" :disabled="loading||saving" @click="refresh">重新加载</button></p>
      <section class="issues-history panel" :aria-busy="loading">
        <header><div><h1>{{ historyName }}开奖记录</h1><p>{{ settings?.continuousIntake?'录单期按开奖截止时间自动切换，开奖结果与结算状态由后台统一维护':'开盘时间与本期标记按当前账户显示，开奖结果与结算状态由后台统一维护' }}</p></div><div class="issues-legend" aria-label="状态说明"><span v-for="(label,code) in statusNames" :key="code"><i :class="code"/>{{ label }}</span></div></header>
        <div v-if="!rows.length" class="issues-empty" role="status"><b>{{ loading?'正在读取开奖记录':error?'开奖记录读取失败':'暂无开奖记录' }}</b><span>{{ loading?'请稍候':error?'请重新加载后查看':'当前目录没有可显示的期次' }}</span></div>
        <div v-else class="issues-table-scroll" :class="{refreshing:loading}"><div v-if="loading" class="issues-refreshing" role="status">正在更新 {{ name }} 数据…</div><table class="issues-table"><colgroup><col style="width:16%"/><col style="width:10%"/><col style="width:12%"/><col style="width:24%"/><col style="width:38%"/></colgroup><thead><tr><th>期号</th><th>注单</th><th>状态</th><th>时间安排</th><th>开奖结果</th></tr></thead><tbody><tr v-for="row in rows" :key="row.lotteryCode+':'+row.issueNumber" :data-issue="row.issueNumber" :class="{current:row.current}">
          <td data-label="期号"><div class="issues-identity"><strong>{{ row.issueNumber }}</strong><span><small>{{ historyName }}</small><em v-if="row.current">本期</em></span></div></td>
          <td data-label="注单" class="issues-count"><b>{{ row.betCount }}</b><small>注</small></td>
          <td data-label="状态"><span class="issues-status" :class="row.status">{{ statusNames[row.status]||'未知' }}</span></td>
          <td data-label="时间安排"><div class="issues-times"><span><small>开盘</small>{{ displayDate(row.openAt) }}</span><span><small>开奖</small>{{ displayDate(row.drawAt) }}</span></div></td>
          <td data-label="开奖结果"><div v-if="row.winningNumbers?.length" class="issues-results"><template v-for="(ball,index) in row.winningNumbers" :key="index"><em v-if="index===6">+</em><span class="issues-ball" :class="{special:index===6}"><b :style="{background:colors[ball.color]||'#7d8da3'}">{{ String(ball.number).padStart(2,'0') }}</b><small>{{ ball.zodiac||'—' }}</small></span></template></div><span v-else class="issues-waiting">等待开奖</span></td>
        </tr></tbody></table></div>
        <footer><span>第 {{ page }} 页 · 共 {{ total }} 条记录</span><div><button class="button" :disabled="loading||saving||page<=1" @click="page--">上一页</button><b aria-label="当前页">{{ page }}</b><button class="button" :disabled="loading||saving||page*pageSize>=total" @click="page++">下一页</button></div></footer>
      </section>
    </section>
  </div>
</template>
