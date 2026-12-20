<script setup>
import { createRequestId } from '../domain/requestId'
import {computed,onMounted,onBeforeUnmount,ref,watch} from 'vue'
import {api} from '../api'
import {rolePermissionGroups} from '../domain/adminRoles'
import {boundedAdminMemberRequest} from '../domain/adminMembers'
const props=defineProps({sessionKey:String}),emit=defineEmits(['busy-change','session-expired'])
const allPermissions=rolePermissionGroups.flatMap(g=>g.items.map(p=>p.code))
const rows=ref([]),loading=ref(false),busy=ref(false),error=ref(''),notice=ref(''),search=ref(''),editor=ref(null),domain=ref(null),config=ref({targetAddresses:[],bindableIpAddresses:[]})
const uncertain=ref(false),conflict=ref(false),reliable=ref(false),noticeError=ref(false)
let attempt=null,request,generation=0,disposed=false
const shown=computed(()=>rows.value.filter(row=>[row.username,row.displayName,row.domainBinding?.hostname||''].some(s=>s.toLowerCase().includes(search.value.toLowerCase()))))
const enabled=computed(()=>rows.value.filter(r=>r.status==='ENABLED').length),bound=computed(()=>rows.value.filter(r=>r.domainBinding).length),active=computed(()=>rows.value.filter(r=>r.domainBinding?.status==='ACTIVE').length)
const allSelected=computed(()=>allPermissions.every(p=>editor.value?.permissions.includes(p)))
const stateLabel=value=>({ACTIVE:'已生效',PENDING:'等待验证',ERROR:'解析异常'}[value]||'未绑定域名')
const time=value=>value&&Number.isFinite(Date.parse(value))?new Intl.DateTimeFormat('zh-CN',{month:'2-digit',day:'2-digit',hour:'2-digit',minute:'2-digit',timeZone:'Asia/Shanghai'}).format(new Date(value)):'尚未登录'
function validate(value){
 if(!Array.isArray(value))throw Error('管理员列表不完整，请重新读取')
 const ids=new Set()
 for(const row of value){if(!row||typeof row.userId!=='string'||ids.has(row.userId)||typeof row.username!=='string'||typeof row.displayName!=='string'||!row.displayName||!['ENABLED','DISABLED'].includes(row.status)||!Number.isInteger(row.revision)||row.revision<1||!Number.isInteger(row.domainRevision)||row.domainRevision<0||!Array.isArray(row.permissions)||row.permissions.some(p=>!allPermissions.includes(p))||new Set(row.permissions).size!==row.permissions.length)throw Error('管理员资料不完整，请重新读取');ids.add(row.userId)
  if(row.domainBinding&&(!['ACTIVE','PENDING','ERROR'].includes(row.domainBinding.status)||typeof row.domainBinding.hostname!=='string'||typeof row.domainBinding.failureRedirectUrl!=='string'||row.domainBinding.revision!==row.domainRevision))throw Error('域名资料不完整，请重新读取')
 }
 return value
}
async function refresh(){
 if(busy.value)return
 request?.cancel();const seq=++generation;loading.value=true;reliable.value=false;error.value=''
 request=boundedAdminMemberRequest(signal=>Promise.all([api.get('/api/admin/roles',{signal}),api.get('/api/admin/roles/domain-configuration',{signal})]))
 try{const [list,configuration]=await request.promise;if(disposed||seq!==generation)return;const validated=validate(list);if(!configuration||!Array.isArray(configuration.targetAddresses)||!Array.isArray(configuration.bindableIpAddresses))throw Error('平台域名配置不完整');rows.value=validated;config.value=configuration;reliable.value=true}
 catch(e){if(!disposed&&seq===generation){error.value=e.message;if(e.status===401)emit('session-expired');if([401,403].includes(e.status)){rows.value=[];editor.value=null;domain.value=null}}}
 finally{if(!disposed&&seq===generation)loading.value=false}
}
function openEditor(row){if(busy.value||loading.value||!reliable.value)return;error.value='';notice.value='';attempt=null;uncertain.value=false;conflict.value=false;domain.value=null;editor.value=row?{...row,permissions:[...row.permissions],password:''}:{username:'',displayName:'',password:'',status:'ENABLED',permissions:['ADMIN_OVERVIEW','ADMIN_DATA_CENTER','ADMIN_MEMBERS','ADMIN_INVITES','BUSINESS_DATA_CENTER','BUSINESS_SALESPERSONS']}}
function openDomain(row){if(busy.value||loading.value||!reliable.value)return;error.value='';notice.value='';attempt=null;uncertain.value=false;conflict.value=false;editor.value=null;domain.value={owner:row,hostname:row.domainBinding?.hostname||'',failureRedirectUrl:row.domainBinding?.failureRedirectUrl||'',binding:row.domainBinding,revision:row.domainRevision}}
function close(){if(busy.value)return;if(uncertain.value&&!window.confirm('操作结果尚未核对，确认关闭？'))return;editor.value=null;domain.value=null;attempt=null;uncertain.value=false;conflict.value=false}
function toggle(group){const codes=group?group.items.map(p=>p.code):allPermissions;editor.value.permissions=codes.every(p=>editor.value.permissions.includes(p))?editor.value.permissions.filter(p=>!codes.includes(p)):[...new Set([...editor.value.permissions,...codes])]}
async function perform(action){
 if(busy.value||loading.value||conflict.value||!reliable.value)return
 if(!uncertain.value)attempt=action
 if(!attempt)return
 const current=attempt,seq=++generation;request?.cancel();busy.value=true;emit('busy-change',true);error.value=''
 request=boundedAdminMemberRequest(signal=>api.request(current.path,{method:current.method,body:JSON.stringify(current.body),headers:{'Idempotency-Key':current.key||''},signal}))
 let success=false
 try{
  const result=await request.promise;if(disposed||seq!==generation)return
  if(current.kind==='role'){validate([result]);editor.value=null}
  else if(current.kind==='unbind')domain.value=null
  else {if(!result||!['ACTIVE','PENDING','ERROR'].includes(result.status)||!Number.isInteger(result.revision))throw Error('域名操作结果不完整');domain.value.binding=result;domain.value.revision=result.revision;domain.value.hostname=result.hostname;domain.value.failureRedirectUrl=result.failureRedirectUrl}
  uncertain.value=false;attempt=null;noticeError.value=current.kind==='verify'&&result.status!=='ACTIVE';notice.value=current.kind==='verify'?(result.status==='ACTIVE'?'域名完整链路验证通过。':result.lastError||'域名尚未通过验证。'):current.kind==='role'?'管理员配置已保存。':current.kind==='unbind'?'域名绑定已解除。':'域名配置已保存，检测通过后生效。';success=true
 }catch(e){if(disposed||seq!==generation)return;if(e.status===401){editor.value=null;domain.value=null;emit('session-expired')}
  conflict.value=e.status===409;uncertain.value=!e.status||e.status>=500
  error.value=conflict.value?'配置已变化，请重新读取后核对。':uncertain.value?(current.kind==='role'?'保存结果尚未确认，可重试同一次保存。':'操作结果尚未确认，请重新读取当前域名配置。'):e.message
  if(!uncertain.value)attempt=null
 }finally{if(!disposed&&seq===generation){busy.value=false;emit('busy-change',false)}}
 if(success)await refresh()
}
function saveEditor(){if(uncertain.value)return perform(attempt);const e=editor.value;if(!e)return
 const body={displayName:e.displayName.trim(),permissions:e.permissions};if(e.userId)Object.assign(body,{status:e.status,expectedRevision:e.revision});else Object.assign(body,{username:e.username.trim(),password:e.password})
 return perform({kind:'role',path:'/api/admin/roles/admins'+(e.userId?'/'+e.userId:''),method:e.userId?'PUT':'POST',body,key:createRequestId()})
}
async function resetPassword(){const e=editor.value;if(!e?.userId||busy.value||uncertain.value||conflict.value)return;const password=window.prompt(`请输入 ${e.username} 的新密码（至少 8 位）`);if(password===null)return;if(password.length<8||new TextEncoder().encode(password).length>72){error.value='密码须至少8位且不超过72字节';return}if(!window.confirm('重置后该管理员会立即退出全部设备，确认继续？'))return
 return perform({kind:'role',path:`/api/admin/roles/admins/${e.userId}/password`,method:'PUT',body:{newPassword:password,expectedRevision:e.revision},key:createRequestId()})}
function domainAction(kind){const d=domain.value;if(!d||uncertain.value||conflict.value)return;if(kind==='unbind'&&!window.confirm(`确认解除 ${d.binding.hostname} 的绑定？`))return
 const body={expectedRevision:d.revision};if(kind==='domain')Object.assign(body,{hostname:d.hostname.trim(),failureRedirectUrl:d.failureRedirectUrl.trim()})
 return perform({kind,path:`/api/admin/roles/admins/${d.owner.userId}/domain${kind==='verify'?'/verify':''}`,method:kind==='verify'?'POST':kind==='unbind'?'DELETE':'PUT',body})}
async function reloadDraft(){if(busy.value)return;const id=editor.value?.userId||domain.value?.owner.userId;const wasDomain=!!domain.value;if(!window.confirm('重新读取会替换当前草稿，是否继续？'))return;await refresh();if(error.value)return;const row=rows.value.find(r=>r.userId===id);if(row){if(wasDomain)openDomain(row);else openEditor(row)}else{editor.value=null;domain.value=null;uncertain.value=false;conflict.value=false;attempt=null}}
function canLeave(){return !busy.value&&(!(editor.value||domain.value||uncertain.value)||window.confirm('当前编辑尚未关闭，确认离开？'))}
function unload(e){if(editor.value||domain.value||busy.value){e.preventDefault();e.returnValue=''}}
watch(()=>props.sessionKey,()=>{request?.cancel();generation++;rows.value=[];editor.value=null;domain.value=null;attempt=null;busy.value=false;uncertain.value=false;conflict.value=false;emit('busy-change',false);refresh()})
onMounted(()=>{refresh();window.addEventListener('beforeunload',unload)})
onBeforeUnmount(()=>{disposed=true;generation++;request?.cancel();attempt=null;emit('busy-change',false);window.removeEventListener('beforeunload',unload)})
defineExpose({refresh,canLeave})
</script>

<template>
 <section class="role-page" :aria-busy="busy||loading">
  <header class="role-hero"><div><small>ROLE &amp; ACCESS CONTROL</small><h2>管理员、权限与专属域名</h2><p>管理管理员层级、页面访问权限，并为每个管理员配置独立业务入口。</p></div><button class="primary" :disabled="busy||loading||!reliable" @click="openEditor(null)">＋ 新增管理员</button></header>
  <p v-if="error&&!editor&&!domain" class="role-alert" role="alert">{{error}} <button @click="refresh">重新读取</button></p><p v-if="notice" :class="noticeError?'role-alert':'role-notice'" :role="noticeError?'alert':'status'">{{notice}}</p>
  <div class="role-stats"><article><i class="blue">超</i><span>超级管理员<b>1</b><small>全部权限 · 不可修改</small></span></article><article><i class="cyan">管</i><span>管理员<b>{{rows.length}}</b><small>按页面独立授权</small></span></article><article><i class="green">启</i><span>启用账号<b>{{enabled}}</b><small>可正常登录</small></span></article><article><i class="orange">域</i><span>已配置域名<b>{{bound}}</b><small>{{active}} 个已验证生效</small></span></article></div>
  <section class="hierarchy-card"><template v-for="(level,i) in [{key:'root',icon:'冠',name:'超级管理员',text:'平台最高权限，创建并管理管理员',tag:'全部权限'},{key:'admin',icon:'管',name:'管理员',text:'按授权管理业务，并拥有独立访问域名',tag:'权限与域名'},{key:'agent',icon:'代',name:'一级代理',text:'由所属管理员邀请和维护',tag:'业务账号'}]" :key="level.key"><div v-if="i" class="connector">↓</div><div class="level" :class="level.key"><i>{{level.icon}}</i><span><b>{{level.name}}</b><small>{{level.text}}</small></span><em>{{level.tag}}</em></div></template></section>
  <section class="account-panel"><header><div><h3>管理员账号与域名</h3><p>域名绑定后，该入口只允许对应管理员体系内的账号访问</p></div><input v-model.trim="search" placeholder="搜索账号、姓名或域名"></header><div v-if="loading" class="empty">正在读取角色配置…</div><div v-else-if="shown.length" class="admin-list"><article v-for="row in shown" :key="row.userId" class="admin-row"><i>{{row.displayName.slice(0,1)}}</i><div class="identity"><b>{{row.displayName}}</b><small>{{row.username}} · 管理员</small></div><div class="grant-count"><b>{{row.permissions.length}}</b><small>已授权页面</small></div><div class="login-time"><b>{{time(row.lastLoginAt)}}</b><small>最近登录</small></div><div class="domain-cell" :class="row.domainBinding?.status.toLowerCase()||'empty'"><b>{{row.domainBinding?.hostname||'尚未绑定'}}</b><small><i></i>{{stateLabel(row.domainBinding?.status)}}</small></div><em :class="row.status.toLowerCase()">{{row.status==='ENABLED'?'正常':'已停用'}}</em><div class="admin-actions"><button class="domain-button" :disabled="busy||loading||!reliable" @click="openDomain(row)">{{row.domainBinding?'管理域名':'绑定域名'}}</button><button :disabled="busy||loading||!reliable" @click="openEditor(row)">配置权限</button></div></article></div><div v-else class="empty">{{search?'没有匹配的管理员':'还没有管理员，点击右上角开始创建'}}</div></section>
  <div v-if="editor" class="modal-mask" @click.self="close"><form class="role-editor" role="dialog" aria-modal="true" aria-labelledby="role-editor-title" @submit.prevent="saveEditor"><header><div><small>{{editor.userId?'EDIT ADMIN':'CREATE ADMIN'}}</small><h3 id="role-editor-title">{{editor.userId?'配置管理员':'新增管理员'}}</h3></div><button type="button" :disabled="busy" aria-label="关闭" @click="close">×</button></header>
   <p v-if="error" class="role-alert" role="alert">{{error}} <button v-if="conflict||!reliable" type="button" @click="reloadDraft">重新读取配置</button></p>
   <fieldset :disabled="busy||loading||uncertain||conflict||!reliable"><div class="form-grid"><label><span>登录账号</span><input v-model.trim="editor.username" :disabled="!!editor.userId" minlength="3" maxlength="32" pattern="[a-zA-Z0-9_.-]+" placeholder="例如：admin_li" required></label><label><span>管理员姓名</span><input v-model.trim="editor.displayName" maxlength="64" placeholder="请输入姓名" required></label><label v-if="!editor.userId" class="full"><span>初始密码</span><input v-model="editor.password" type="password" minlength="8" maxlength="72" autocomplete="new-password" placeholder="至少 8 位字符" required></label><template v-else><label><span>账号状态</span><select v-model="editor.status"><option value="ENABLED">正常启用</option><option value="DISABLED">停用账号</option></select></label><div class="reset-box"><span>登录密码</span><button type="button" @click="resetPassword">重置密码</button></div></template></div>
   <div class="permission-head"><div><h4>页面访问权限</h4><p>勾选后，该管理员才能看到页面并调用对应接口。</p></div><button type="button" @click="toggle()">{{allSelected?'取消全选':'全部选择'}}</button></div>
   <section v-for="group in rolePermissionGroups" :key="group.key" class="permission-group"><header><span><i>{{group.icon}}</i><b>{{group.name}}</b><small>{{group.description}}</small></span><button type="button" @click="toggle(group)">{{group.items.every(p=>editor.permissions.includes(p.code))?'取消本组':'选择本组'}}</button></header><div class="permission-grid"><label v-for="permission in group.items" :key="permission.code" :class="{checked:editor.permissions.includes(permission.code)}"><input v-model="editor.permissions" type="checkbox" :value="permission.code"><span><b>{{permission.name}}</b><small>{{permission.description}}</small></span><i>✓</i></label></div></section></fieldset>
   <footer><button type="button" :disabled="busy" @click="close">取消</button><button class="primary" :disabled="busy||loading||conflict||!reliable">{{busy?'保存中…':uncertain?'重试本次保存':editor.userId?'保存权限配置':'创建管理员'}}</button></footer></form></div>
  <div v-if="domain" class="modal-mask" @click.self="close"><section class="domain-editor" role="dialog" aria-modal="true" aria-labelledby="domain-title"><header><div><small>BUSINESS DOMAIN</small><h3 id="domain-title">专属业务域名</h3></div><button type="button" :disabled="busy" aria-label="关闭" @click="close">×</button></header><div class="domain-owner"><i>{{domain.owner.displayName.slice(0,1)}}</i><span><b>{{domain.owner.displayName}}</b><small>{{domain.owner.username}} · 管理员及其全部下级账号</small></span></div>
   <p v-if="error" class="role-alert" role="alert">{{error}} <button v-if="conflict||uncertain||!reliable" :disabled="busy" @click="reloadDraft">重新读取配置</button></p>
   <div v-if="domain.binding" class="domain-state" :class="domain.binding.status.toLowerCase()"><span><i></i><b>{{stateLabel(domain.binding.status)}}</b></span><strong>{{domain.binding.hostname}}</strong><p>{{domain.binding.lastError||(domain.binding.status==='ACTIVE'?'DNS、HTTPS、业务首页和后端接口均已验证。':'域名已保存，请完成DNS设置后执行完整检测。')}}</p><p>登录失败跳转：{{domain.binding.failureRedirectUrl}}</p></div>
   <form class="domain-form" @submit.prevent="domainAction('domain')"><label><span>绑定域名或平台 IP</span><div><span>https://</span><input aria-label="绑定域名或平台 IP" v-model.trim="domain.hostname" :disabled="busy||loading||uncertain||conflict||!reliable" maxlength="253" placeholder="agent.example.com 或平台 IP" required></div><small>可直接分配的平台 IP：{{config.bindableIpAddresses.join(' / ')||'未配置'}}。系统会自动移除协议、端口和路径。</small></label><button class="primary" :disabled="busy||loading||uncertain||conflict||!reliable">{{busy?'处理中…':'保存配置'}}</button><label class="redirect-field"><span>登录失败跳转页面</span><div><input aria-label="登录失败跳转页面" v-model.trim="domain.failureRedirectUrl" :disabled="busy||loading||uncertain||conflict||!reliable" type="url" maxlength="2048" placeholder="https://example.com/" required></div><small>入口口令为空、错误或密码错误时，将直接打开该 HTTPS 页面。</small></label></form>
   <div class="dns-guide"><header><span>DNS 配置指引</span><em>需要域名服务商操作</em></header><ol><li><i>1</i><span><b>添加解析记录</b><small>为该域名添加 A/AAAA 记录</small></span></li><li><i>2</i><span><b>指向平台服务器</b><code>{{config.targetAddresses.join(' / ')||'服务器尚未配置目标地址'}}</code></span></li><li><i>3</i><span><b>回到此处检测</b><small>系统将验证DNS、HTTPS、首页和API</small></span></li></ol></div>
   <footer><button v-if="domain.binding" class="danger" :disabled="busy||loading||uncertain||conflict||!reliable" @click="domainAction('unbind')">解除绑定</button><span></span><button :disabled="busy" @click="close">关闭</button><button v-if="domain.binding" class="verify-button" :disabled="busy||loading||uncertain||conflict||!reliable" @click="domainAction('verify')">{{busy?'检测中…':'检测域名完整链路'}}</button></footer>
  </section></div>
 </section>
</template>
<style scoped src="../admin-roles.css"></style>
<style scoped>
fieldset{border:0;padding:0;margin:0;min-width:0}.role-alert{color:#a62e36;background:#fff0f0;border:1px solid #f0c7cb;padding:12px;border-radius:9px;overflow-wrap:anywhere}.role-notice{color:#176749;background:#e6f7ef;padding:12px;border-radius:9px}.role-alert button{margin-left:8px;color:#145eba}.role-editor fieldset:disabled{opacity:.75}.modal-mask{z-index:160}.role-page button:disabled{cursor:not-allowed;opacity:.6}
</style>
