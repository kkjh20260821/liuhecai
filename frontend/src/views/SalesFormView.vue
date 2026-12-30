<script setup>
import { computed, onUnmounted, reactive, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { api } from '../api'
import SalesSidebar from '../components/SalesSidebar.vue'
import { loadSalespeople } from '../state/salespeople'
import { configGroups, configRows, flattenConfig, sharedRebate } from '../domain/playConfig'
import { identity } from '../state/account'

const props = defineProps({ manager: Boolean })
const route = useRoute(), router = useRouter()
const editing = computed(() => Boolean(route.query.edit))
const isManager = computed(() => props.manager || route.path.includes('manager-replenishment'))
const profile = reactive({ name:'',accountType:'NORMAL',shareRate:'',wechatName:'',wechatId:'',wechatGroupId:'',remark:'',rebateEnabled:true,recordSelfMessage:true })
const configs = ref(configRows()), rules = ref([])
const expectedUpdatedAt = ref(''), saving = ref(false), loading = ref(true), error = ref(''), notice = ref(''), fillRebate = ref('')
const clearTemplateOpen = ref(false), deleteOpen = ref(false), deleting = ref(false)
const ready = ref(false), templateBusy = ref(false)
const busy = computed(() => loading.value || !ready.value || saving.value || deleting.value || templateBusy.value)
let generation = 0, disposed = false
const valid = own => !disposed && own === generation
const variantHint = (code, variant) => variant !== 'B' ? '' : code.includes('WEI') ? '0尾' : code === 'PING_TE_XIAO' ? '本命肖' : code === 'SAN_ZHONG_ER' ? '全中赔率' : ''
async function load() {
  const own=++generation; loading.value=true; ready.value=false; templateBusy.value=false; saving.value=false; deleting.value=false; clearTemplateOpen.value=false; deleteOpen.value=false; error.value='';notice.value=''
  Object.assign(profile,{name:'',accountType:'NORMAL',shareRate:'',wechatName:'',wechatId:'',wechatGroupId:'',remark:'',rebateEnabled:true,recordSelfMessage:true})
  configs.value=configRows(); rules.value=[{enabled:false,sourceText:'各',replacementText:'各数',localExclusions:'数,肖,号,组,尾',wholeSkipTerms:''}]
  expectedUpdatedAt.value=''
  try {
    const path=isManager.value?'/api/salespersons/manager-replenishment/current':editing.value?`/api/salespersons/${encodeURIComponent(route.query.edit)}`:'/api/salespersons/template/current'
    const data=await api.get(path)
    if(!valid(own))return
    if(editing.value||isManager.value){
      Object.assign(profile,data.profile||data);configs.value=configRows(data.playConfigs)
      rules.value=(data.rules||[]).map(rule=>({...rule,sourceText:rule.sourceText??'',replacementText:rule.replacementText??'',localExclusions:rule.localExclusions??'',wholeSkipTerms:rule.wholeSkipTerms??''}))
      expectedUpdatedAt.value=(data.profile||data).updatedAt||''
    }else if(data.length)configs.value=configRows(data)
    ready.value=true
  }catch(e){if(valid(own))error.value=e.message}finally{if(valid(own))loading.value=false}
}
function setType(type){profile.accountType=type;if(type!=='NORMAL')profile.shareRate=''}
function allowAll(value){Object.values(configs.value).forEach(row=>row.allowed=value)}
function completeRebate(){
  if(!/^\d+(?:\.\d{1,3})?$/.test(String(fillRebate.value))||Number(fillRebate.value)>100){error.value='返水须为 0–100，最多三位小数';return}
  Object.values(configs.value).forEach(row=>row.variants.forEach(v=>v.rebateRate=String(fillRebate.value)));error.value=''
}
async function applyTemplate(){
  if(busy.value)return
  const own=generation;templateBusy.value=true;error.value='';notice.value=''
  try{const data=await api.get('/api/salespersons/template/current');if(!valid(own))return;if(!data.length){notice.value='当前没有可应用的玩法模板';return}configs.value=configRows(data);notice.value='已应用玩法模板'}catch(e){if(valid(own))error.value=e.message}finally{if(valid(own))templateBusy.value=false}
}
async function clearTemplate(){
  if(busy.value)return
  const own=generation;templateBusy.value=true;error.value='';notice.value=''
  try{await api.delete('/api/salespersons/template/current');if(!valid(own))return;Object.values(configs.value).forEach(row=>row.variants.forEach(v=>{v.odds='';v.rebateRate=''}));clearTemplateOpen.value=false;notice.value='已清除模板，当前赔率与返水已清空'}catch(e){if(valid(own))error.value=e.message}finally{if(valid(own))templateBusy.value=false}
}
function addRule(){if(rules.value.length<50)rules.value.push({enabled:true,sourceText:'',replacementText:'',localExclusions:'',wholeSkipTerms:''})}
async function save(){
  if(busy.value)return
  const own=generation;saving.value=true;error.value=''
  try{
    const playConfigs=flattenConfig(configs.value)
    if(isManager.value)await api.put('/api/salespersons/manager-replenishment/current',{wechatName:profile.wechatName,wechatId:profile.wechatId,playConfigs})
    else{
      const payload={name:profile.name,accountType:profile.accountType,shareRate:profile.accountType==='NORMAL'?profile.shareRate:null,rebateEnabled:profile.rebateEnabled,recordSelfMessage:profile.recordSelfMessage,wechatName:profile.wechatName,wechatId:profile.wechatId,wechatGroupId:profile.wechatGroupId,remark:profile.remark,rules:rules.value,playConfigs}
      if(editing.value){if(!expectedUpdatedAt.value)throw new Error('资料版本缺失，请重新加载');await api.put(`/api/salespersons/${encodeURIComponent(route.query.edit)}`,{...payload,expectedUpdatedAt:expectedUpdatedAt.value})}
      else await api.post('/api/salespersons',payload)
    }
    if(!valid(own))return
    await loadSalespeople({force:true});if(valid(own))router.push('/sales')
  }catch(e){if(valid(own))error.value=e.message}finally{if(valid(own))saving.value=false}
}
async function removeSalesperson(){
  if(!editing.value||isManager.value||busy.value)return
  const own=generation;deleting.value=true;error.value=''
  try{await api.delete(`/api/salespersons/${encodeURIComponent(route.query.edit)}`);if(!valid(own))return;deleteOpen.value=false;await loadSalespeople({force:true});if(valid(own))router.push('/sales')}
  catch(e){if(valid(own))error.value=e.message}
  finally{if(valid(own))deleting.value=false}
}
watch(()=>[route.fullPath,isManager.value,identity.account?.id],load,{immediate:true,flush:'sync'})
onUnmounted(()=>{disposed=true;generation++})
</script>

<template>
  <div class="sales-page sales-form-layout">
    <SalesSidebar />
    <main class="form-page panel">
      <header class="sales-form-heading"><h2>{{ isManager?'管理员补货配置':editing?'修改业务员':'添加业务员' }}</h2></header>
      <p v-if="loading" role="status">正在读取配置…</p>
      <form :aria-busy="loading||saving||templateBusy" @submit.prevent="save">
        <fieldset :disabled="busy" class="config-fieldset">
          <div v-if="!isManager&&!editing" class="account-type"><b>业务员类型</b><div class="segmented" role="radiogroup" aria-label="业务员类型"><button type="button" role="radio" :aria-checked="profile.accountType==='NORMAL'" :class="{active:profile.accountType==='NORMAL'}" @click="setType('NORMAL')">普通业务员</button><button type="button" role="radio" :aria-checked="profile.accountType==='ADMIN_REPLENISHMENT'" :class="{active:profile.accountType==='ADMIN_REPLENISHMENT'}" @click="setType('ADMIN_REPLENISHMENT')">管理员补货</button></div></div>
          <p class="page-description">{{ isManager?'配置管理员补货使用的玩法、赔率、返水与微信绑定':editing?'修改业务员资料与玩法参数':'创建新的业务员资料，业务员将归属于您的管理范围' }}</p>
          <div class="sales-form-grid">
            <template v-if="!isManager">
              <label class="field-label"><span>姓名 <em>*</em></span><input v-model="profile.name" maxlength="64" required placeholder="请输入业务员姓名" /></label>
              <label class="field-label"><span>管理范围</span><select aria-label="管理范围" value="DIRECT"><option value="DIRECT">直属（仅管理自己创建的业务员）</option><option disabled value="GLOBAL">历史全局范围（已停用）</option></select><small>业务员仅归属于当前账号的直属管理范围。</small></label>
              <label v-if="profile.accountType==='NORMAL'" class="field-label"><span>占成（%，可选）</span><input v-model="profile.shareRate" inputmode="decimal" type="number" min="0" max="100" step="0.001" placeholder="请输入 0–100 之间的数值" /><small>占成是全局配置；下注时会记录到元数据。</small></label>
            </template>
            <label class="field-label"><span>微信名字（可选）</span><input v-model="profile.wechatName" maxlength="128" placeholder="填写微信联系人或群聊名称" /><small>用于 Android 全自动模式</small></label>
            <label class="field-label"><span>微信ID（可选）</span><input v-model="profile.wechatId" maxlength="128" placeholder="填写微信wxid，如 wxid_x92023dsgfs12" /><small>用于 Windows 全自动模式</small></label>
            <label v-if="!isManager" class="field-label"><span>微信群ID（可选）</span><input v-model="profile.wechatGroupId" maxlength="64" placeholder="如 12345678901234567@chatroom" /><small>Hook 通道：群名与业务员姓名不一致时，填入群 ID 直接绑定，格式以 @chatroom 结尾</small></label>
            <label v-if="!isManager" class="self-message"><span><input v-model="profile.recordSelfMessage" type="checkbox" />允许录入自己的微信消息</span><small>开启后，可录入该业务员自己发送的微信消息；默认开启。</small></label>
          </div>
          <label v-if="!isManager" class="field-label remark-field"><span>备注信息（可选）</span><textarea v-model="profile.remark" maxlength="500" placeholder="输入关于此业务员的备注信息..."></textarea><small>可填写该业务员的相关备注信息，如联系方式、工作安排等。</small></label>
          <section v-if="!isManager" class="preprocess-section">
            <header><div><h4>预处理规则（可选）</h4><p>按顺序替换。局部排除保护原文词紧接指定后缀的那一处；整条跳过只跳过本规则。多个词用中文或英文逗号分隔。</p></div><button class="button button-light" type="button" :disabled="rules.length>=50" @click="addRule">添加规则</button></header>
            <div class="rule-scroll"><div class="rule-table"><div class="rule-column-headings"><span>启用</span><span>原文</span><span>替换为</span><span>局部排除</span><span>整条跳过</span><span></span></div>
              <article v-for="(rule,index) in rules" :key="index" class="preprocess-rule">
                <input v-model="rule.enabled" type="checkbox" :aria-label="`启用规则 ${index+1}`" />
                <input v-model="rule.sourceText" maxlength="100" :aria-label="`规则 ${index+1} 原文`" placeholder="各" /><input v-model="rule.replacementText" maxlength="100" :aria-label="`规则 ${index+1} 替换为`" placeholder="各数" />
                <input v-model="rule.localExclusions" maxlength="500" :aria-label="`规则 ${index+1} 局部排除`" placeholder="数，肖" /><input v-model="rule.wholeSkipTerms" :disabled="Boolean(rule.localExclusions.trim())" maxlength="500" :aria-label="`规则 ${index+1} 整条跳过`" :placeholder="rule.localExclusions.trim()?'先清空局部排除':''" />
                <button class="text-button danger-text" type="button" :aria-label="`删除规则 ${index+1}`" @click="rules.splice(index,1)">×</button>
              </article>
            </div></div>
            <small class="rule-boundary">例如“各 → 各数”，局部排除填“数,肖,号,组,尾”，只改“各10”，保留“各数10”“各肖10”等写法。整条跳过按整条原始消息匹配，不影响其他规则。</small>
          </section>
          <section class="play-settings">
            <header class="play-settings-heading"><h4>玩法设置（允许 / 赔率 / 返水）</h4><label v-if="!isManager" class="switch-label"><input :checked="!profile.rebateEnabled" type="checkbox" @change="profile.rebateEnabled=!$event.target.checked" />一键关闭返水 <small>{{ profile.rebateEnabled?'已开启':'已关闭' }}</small></label></header>
            <div class="config-actions"><button type="button" class="button button-light" @click="applyTemplate">{{ templateBusy?'处理中…':'应用模板' }}</button><button type="button" class="button button-light" @click="clearTemplateOpen=true">清除模板</button><span aria-hidden="true">|</span><button type="button" class="text-button" @click="allowAll(true)">允许全部</button><button type="button" class="text-button" @click="allowAll(false)">全部禁用</button></div>
            <p class="config-description">默认全部允许；填写的“赔率/返水”将保存为模板，后续打开页面将自动按上次模板填充（可再编辑）。</p>
            <div class="config-groups"><section v-for="group in configGroups" :key="group.name" class="config-group"><h3>{{ group.name }}</h3><div class="config-table-wrap"><table class="config-table"><colgroup><col style="width:10%" /><col style="width:29%" /><col style="width:39%" /><col style="width:22%" /></colgroup><thead><tr><th>允许</th><th>玩法</th><th>赔率</th><th>返水（%）</th></tr></thead><tbody><tr v-for="play in group.plays" :key="play"><td><input v-model="configs[play].allowed" type="checkbox" :aria-label="`${play}允许`" /></td><td>{{ play==='二全中'?'二中二':play }}</td><td><div class="variant-stack"><label v-for="variant in configs[play].variants" :key="variant.variantCode" class="variant-input"><span>{{ variant.variantCode }}</span><input v-model="variant.odds" inputmode="decimal" :aria-label="`${play}赔率${variant.variantCode}`" /><small v-if="variantHint(configs[play].code,variant.variantCode)">{{ variantHint(configs[play].code,variant.variantCode) }}</small></label></div></td><td><div class="variant-stack"><label v-for="variant in (sharedRebate(configs[play].code)?configs[play].variants.slice(0,1):configs[play].variants)" :key="variant.variantCode" class="variant-input"><span>{{ variant.variantCode }}</span><input v-model="variant.rebateRate" :disabled="!profile.rebateEnabled" inputmode="decimal" :aria-label="`${play}返水${variant.variantCode}`" /><small v-if="variantHint(configs[play].code,variant.variantCode)">{{ variantHint(configs[play].code,variant.variantCode) }}</small></label></div></td></tr></tbody></table></div></section></div>
            <div class="refund-fill"><input v-model="fillRebate" :disabled="!profile.rebateEnabled" inputmode="decimal" aria-label="统一返水" placeholder="返水" /><button type="button" class="button button-light" :disabled="!profile.rebateEnabled" @click="completeRebate">补全</button></div>
          </section>
          <footer class="form-footer"><button class="button button-light" type="button" @click="router.push('/sales')">取消</button><button class="button button-primary" :disabled="busy">{{ saving?'保存中…':editing||isManager?'保存配置':'创建业务员' }}</button></footer>
        </fieldset>
        <p v-if="notice" class="inline-notice" role="status">{{ notice }}</p><p v-if="error" class="form-error" role="alert">{{ error }} <button v-if="!saving&&!templateBusy" class="text-button" type="button" @click="load">重新加载</button></p>
      </form>
      <aside v-if="!isManager" class="permissions-note"><h4>权限说明</h4><p>业务员资料和玩法参数按当前登录账号隔离管理，历史投注记录保留提交时的参数。</p><p>微信字段用于保存网页配置；消息采集需要配套客户端。</p></aside>
      <div class="form-navigation"><button v-if="editing&&!isManager" type="button" class="text-button danger-text" :disabled="busy" @click="deleteOpen=true">删除业务员</button><RouterLink to="/sales" class="text-button">返回列表</RouterLink></div>
    </main>
    <div v-if="clearTemplateOpen" class="modal-backdrop" @click.self="!templateBusy&&(clearTemplateOpen=false)"><section class="dialog" role="dialog" aria-modal="true" aria-labelledby="clear-template-title"><header><b id="clear-template-title">清除玩法模板</b></header><p>清除后新增业务员不再套用该模板，当前表单赔率和返水也会清空。已保存的业务员参数保持原值。</p><p v-if="error" class="form-error" role="alert">{{ error }}</p><footer><button class="button button-light" :disabled="templateBusy" @click="clearTemplateOpen=false">取消</button><button class="button button-primary" :disabled="templateBusy" @click="clearTemplate">{{ templateBusy?'清除中…':'确认清除' }}</button></footer></section></div>
    <div v-if="deleteOpen" class="modal-backdrop" @click.self="!deleting&&(deleteOpen=false)"><section class="dialog" role="dialog" aria-modal="true" aria-labelledby="delete-salesperson-title"><header><b id="delete-salesperson-title">删除业务员</b><button class="icon-button" :disabled="deleting" @click="deleteOpen=false">×</button></header><p>删除后该业务员将从当前列表和后续录单中隐藏，历史订单仍会保留。确定继续吗？</p><p v-if="error" class="form-error" role="alert">{{ error }}</p><footer><button class="button button-light" :disabled="deleting" @click="deleteOpen=false">取消</button><button class="button button-danger" :disabled="deleting" @click="removeSalesperson">{{ deleting?'删除中…':'确认删除' }}</button></footer></section></div>
  </div>
</template>

<style scoped src="../sales-form.css"></style>
