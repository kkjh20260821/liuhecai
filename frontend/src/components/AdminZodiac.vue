<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { api } from '../api'
import { zodiacs } from '../domain/plays'
import { waveColor } from '../domain/numbers'
import { zodiacChoices, zodiacColors, zodiacGroups, validateZodiac } from '../domain/zodiac'
import { boundedAdminMemberRequest } from '../domain/adminMembers'
import '../admin-zodiac.css'

const props = defineProps({ sessionKey: String })
const emit = defineEmits(['busy-change','session-expired'])
const year = new Date().getFullYear(), path = `/api/admin/zodiac-configs/${year}`
const saved=ref(null), selected=ref(zodiacs[((year-2020)%12+12)%12]), loading=ref(false), busy=ref(false), uncertain=ref(false), error=ref(''), notice=ref('')
const dirty=computed(()=>!!saved.value && selected.value!==saved.value.yearZodiac), groups=computed(()=>zodiacGroups(selected.value))
const canSave=computed(()=>!!saved.value && (!saved.value.persisted || dirty.value) && !loading.value && !busy.value && !uncertain.value)
let request, generation=0, disposed=false
const color=name=>zodiacColors[zodiacs.indexOf(name)]
async function refresh() {
  if(busy.value)return
  request?.cancel();const seq=++generation, keep=dirty.value||uncertain.value, wanted=selected.value
  loading.value=true;error.value='';notice.value=''
  request=boundedAdminMemberRequest(signal=>api.get(path,{signal}))
  try {
    const value=validateZodiac(await request.promise,year)
    if(disposed||seq!==generation)return
    saved.value=value;selected.value=keep?wanted:value.yearZodiac
    if(uncertain.value)notice.value=value.yearZodiac===wanted?'已从服务器核对，当前配置与本次选择一致。':'服务器配置与本次选择不同，请核对后决定是否保存。'
    else if(keep)notice.value=`已读取服务器当前配置：${value.yearZodiac}年；保留你的选择。`
    uncertain.value=false
  }catch(e){if(!disposed&&seq===generation){error.value=e.message;if(e.status===401)emit('session-expired')}}
  finally{if(!disposed&&seq===generation)loading.value=false}
}
async function save() {
  if(!canSave.value)return
  const wanted=selected.value, revision=saved.value.revision, seq=++generation
  request?.cancel();busy.value=true;emit('busy-change',true);error.value='';notice.value=''
  request=boundedAdminMemberRequest(signal=>api.put(path,{yearZodiac:wanted,expectedRevision:revision},{signal}))
  try {
    const value=validateZodiac(await request.promise,year)
    if(value.yearZodiac!==wanted||value.revision<revision)throw new Error('保存结果不一致')
    if(disposed||seq!==generation)return
    saved.value=value;notice.value=`${year} 年已保存为${wanted}年，新的号码解析和统计使用此配置。`
  }catch(e){
    if(disposed||seq!==generation)return
    if(e.status===401){emit('session-expired');return}
    uncertain.value=!e.status||e.status>=500
    if(e.status===409)uncertain.value=true
    error.value=uncertain.value?'保存结果需要核对，请重新读取服务器配置后再操作。':e.message
  }finally{if(!disposed&&seq===generation){busy.value=false;emit('busy-change',false)}}
}
function select(name){if(busy.value||uncertain.value)return;selected.value=name;notice.value='';error.value=''}
function canLeave(){return !busy.value && (!(dirty.value||uncertain.value)||window.confirm(uncertain.value?'保存结果尚未核对，确认离开？':'有未保存的生肖选择，确认离开？'))}
function unload(event){if(dirty.value||busy.value||uncertain.value){event.preventDefault();event.returnValue=''}}
watch(()=>props.sessionKey,()=>{request?.cancel();generation++;saved.value=null;busy.value=false;uncertain.value=false;emit('busy-change',false);refresh()})
onMounted(()=>{refresh();window.addEventListener('beforeunload',unload)})
onBeforeUnmount(()=>{disposed=true;generation++;request?.cancel();emit('busy-change',false);window.removeEventListener('beforeunload',unload)})
defineExpose({refresh,canLeave})
</script>

<template>
  <div class="admin-zodiac" :aria-busy="loading||busy">
    <section class="zodiac-hero"><div><small>ANNUAL ZODIAC MAPPING</small><h2>年度生肖号码映射</h2><p>为每个公历年度选择对应的生肖年，按固定的十二年号码表生成 01—49 生肖归属。</p></div><div class="year-seal"><small>{{year}} 年配置</small><strong>{{selected}}</strong><span>{{selected}}年</span></div></section>
    <p v-if="error" class="zodiac-notice error" role="alert">{{error}} <button :disabled="loading||busy" @click="refresh">重新读取配置</button></p>
    <p v-else-if="notice" class="zodiac-notice" role="status">{{notice}}</p>
    <p v-else-if="dirty" class="zodiac-notice warning" role="status">{{year}} 年已切换为{{selected}}年号码表，点击“保存当前配置”后正式生效</p>
    <p v-if="loading" role="status">正在读取年度配置…</p>
    <section class="zodiac-workspace">
      <div class="zodiac-groups-panel"><header class="zodiac-heading"><h3><i>01</i>{{selected}}年号码预览</h3><p>49 个号码固定按十二年号码表排列</p></header><div class="zodiac-card-grid">
        <article v-for="group in groups" :key="group.groupNo" class="zodiac-card" :class="{'year-group':group.groupNo===1}" :data-zodiac="group.zodiac"><span class="zodiac-symbol" :style="{background:color(group.zodiac)}">{{group.zodiac}}</span><div class="zodiac-card-title"><b>{{group.zodiac}}肖</b><small>{{group.groupNo===1?selected+'年本命生肖':'号码序位 '+group.groupNo}}</small></div><em>🔒 {{group.numbers.length}} 个号码</em><div class="zodiac-card-numbers"><i v-for="number in group.numbers" :key="number" :style="{background:waveColor(number)}">{{String(number).padStart(2,'0')}}</i></div></article>
      </div></div>
      <aside class="year-template-panel"><header class="zodiac-heading"><h3><i>02</i>选择生肖年</h3><p>当前：{{selected}}年</p></header><div class="year-current"><i :style="{background:color(selected)}">{{selected}}</i><span><b>{{year}} 年使用{{selected}}年号码表</b><small>选择下方生肖年后，12 组号码会整体切换</small></span></div>
        <div class="year-choice-grid" role="group" aria-label="选择生肖年"><button v-for="name in zodiacChoices" :key="name" type="button" :disabled="busy||uncertain||loading||!saved" :aria-pressed="selected===name" :class="{active:selected===name}" @click="select(name)"><i :style="{background:color(name)}">{{name}}</i><span><b>{{name}}年</b><small>{{selected===name?'当前选择':'切换为'+name+'年'}}</small></span><em v-if="selected===name">✓</em></button></div>
        <div class="year-template-note"><b>排列规则已锁定</b><p>所选生肖固定对应 01、13、25、37、49，其余生肖依次对应后续号码组，不能单独拆分或交换。</p></div>
        <footer class="year-template-actions"><button class="text-button" :disabled="busy||loading" @click="refresh">重新读取配置</button><button class="save-zodiac" :disabled="!canSave" @click="save">{{busy?'保存中…':'保存当前配置'}}</button></footer>
      </aside>
    </section>
    <section class="zodiac-impact"><i>年</i><div><h3>{{year}} 年 · {{selected}}年号码表</h3><p>{{selected}}肖为 01、13、25、37、49，其余 11 个生肖各 4 个号码。保存后应用于新的生肖解析、数据中心和未结算开奖展示；已录单据及已结算开奖保留历史记录。</p></div><dl><div><dt>{{selected}}年</dt><dd>生肖年份</dd></div><div><dt>5 + 11×4</dt><dd>共49个号码</dd></div><div><dt>{{!saved?'待读取':dirty?'未保存':saved.persisted?'已落库':'待保存'}}</dt><dd>当前年度</dd></div></dl></section>
  </div>
</template>
