<script setup>
import { createRequestId } from '../domain/requestId'
import { computed, onMounted, ref } from 'vue'
import { api } from '../api'
import AnnouncementImage from './AnnouncementImage.vue'
const prefix='/api/admin/announcements'
const list=ref({items:[],total:0,page:1}),loading=ref(false),busy=ref(false),error=ref(''),notice=ref('')
const editor=ref(false),draft=ref(null),preview=ref(false),publishConfirmation=ref(false),deleteTarget=ref(null),withdrawTarget=ref(null)
const recipients=ref({items:[],total:0,page:1}),parents=ref([]),search=ref(''),parentSearch=ref('')
const readPanel=ref(null),reads=ref({items:[],total:0,page:1}),unread=ref(false),readingImages=ref(false)
let intent,sequence=0,recipientSequence=0,receiptSequence=0
const names={NORMAL:'普通通知',IMPORTANT:'重要通知',MAINTENANCE:'维护通知'}
const readOnly=computed(()=>draft.value?.state!=='DRAFT')
const audienceText=computed(()=>draft.value?.audience==='ALL'?'全部用户（含有效期内新增账号）':draft.value?.audience==='SELECTED'?`指定 ${draft.value.recipients.length} 个账号`:`筛选 ${recipients.value.total} 个账号（发布时固定名单）`)
const format=value=>value?new Date(value).toLocaleString('zh-CN',{hour12:false}):'—'
const local=value=>{if(!value)return '';const date=new Date(value);return new Date(date.getTime()-date.getTimezoneOffset()*60000).toISOString().slice(0,16)}
const status=row=>row.state==='DRAFT'?'草稿':row.state==='WITHDRAWN'?'已撤回':row.active?'生效中':new Date(row.startsAt)>new Date()?'待生效':'已结束'
async function refresh(page=list.value.page){
  const own=++sequence;loading.value=true;error.value=''
  try{const data=await api.get(`${prefix}?page=${page}`);if(own!==sequence)return;const max=Math.max(1,Math.ceil(data.total/20));if(page>max){await refresh(max);return}list.value=data}
  catch(e){if(own===sequence)error.value=e.message}finally{if(own===sequence)loading.value=false}
}
function create(){draft.value={id:null,title:'',body:'',kind:'NORMAL',audience:'ALL',reminder:'ONCE',startsAt:local(new Date()),endsAt:'',state:'DRAFT',revision:1,recipients:[],filterStatus:'',filterParentId:'',images:[]};editor.value=true;preview.value=false;publishConfirmation.value=false;error.value='';notice.value='';intent=null;recipients.value={items:[],total:0,page:1};search.value=''}
async function edit(row){
  busy.value=true;error.value=''
  try{const data=await api.get(`${prefix}/${row.id}`);draft.value={...data.item,startsAt:local(data.item.startsAt),endsAt:local(data.item.endsAt),recipients:data.recipients,images:data.images};editor.value=true;preview.value=row.state!=='DRAFT';publishConfirmation.value=false;intent=null;if(draft.value.audience!=='ALL')await queryRecipients();await queryParents()}
  catch(e){error.value=e.message}finally{busy.value=false}
}
function payload(){
  const value=draft.value
  if(readingImages.value)throw new Error('图片正在读取，请稍候')
  if(!value.title.trim()||(!value.body.trim()&&!value.images.length))throw new Error('请填写标题，并添加文字或图片')
  if(!value.startsAt)throw new Error('请选择生效时间')
  return {title:value.title,body:value.body,kind:value.kind,audience:value.audience,reminder:value.reminder,startsAt:new Date(value.startsAt).toISOString(),endsAt:value.endsAt?new Date(value.endsAt).toISOString():null,revision:value.revision,recipients:value.recipients,filterStatus:value.filterStatus,filterParentId:value.filterParentId||null,images:value.images.map(({id,name,contentType,data})=>({id,name,contentType,data}))}
}
async function write(method,path,data){
  const signature=JSON.stringify([method,path,data]);if(intent?.signature!==signature)intent={signature,key:createRequestId()}
  const options={headers:{'Idempotency-Key':intent.key}}
  return method==='DELETE'?api.delete(path,options):api.request(path,{method,body:JSON.stringify(data),...options})
}
async function save(confirm=false){
  if(busy.value)return;busy.value=true;error.value=''
  try{
    const value=payload();const result=await write(draft.value.id?'PUT':'POST',`${prefix}${draft.value.id?`/${draft.value.id}`:''}`,value)
    draft.value={...result.item,startsAt:local(result.item.startsAt),endsAt:local(result.item.endsAt),recipients:result.recipients,images:result.images}
    if(confirm){if(draft.value.audience==='FILTER')await queryRecipients();preview.value=true;publishConfirmation.value=true}
    else notice.value='草稿已保存，尚未发布'
    await refresh()
  }catch(e){error.value=e.message}finally{busy.value=false}
}
async function publish(){
  busy.value=true;error.value=''
  try{await write('POST',`${prefix}/${draft.value.id}/publish`,{revision:draft.value.revision});publishConfirmation.value=false;editor.value=false;notice.value='公告已发布，将按设置的时间生效';await refresh(1)}
  catch(e){error.value=e.message}finally{busy.value=false}
}
async function transition(operation){
  const target=operation==='delete'?deleteTarget.value:withdrawTarget.value;if(!target||busy.value)return
  busy.value=true;error.value=''
  try{
    if(operation==='delete')await write('DELETE',`${prefix}/${target.id}?revision=${target.revision}`,null)
    else await write('POST',`${prefix}/${target.id}/withdraw`,{revision:target.revision})
    deleteTarget.value=null;withdrawTarget.value=null
    if(readPanel.value?.id===target.id){readPanel.value=null;reads.value={items:[],total:0,page:1};receiptSequence++}
    if(draft.value?.id===target.id){editor.value=false;draft.value=null}
    notice.value=operation==='delete'?'公告正文、图片、接收名单和阅读记录已删除':'公告已撤回';await refresh()
  }catch(e){error.value=e.message}finally{busy.value=false}
}
async function queryRecipients(page=1){
  const own=++recipientSequence;const value=draft.value
  const query=new URLSearchParams({page,query:value.audience==='SELECTED'?search.value:'',status:value.audience==='FILTER'?value.filterStatus:''})
  if(value.audience==='FILTER'&&value.filterParentId)query.set('parent',value.filterParentId)
  try{const result=await api.get(`${prefix}/recipients?${query}`);if(own===recipientSequence)recipients.value=result}catch(e){if(own===recipientSequence)error.value=e.message}
}
async function queryParents(){try{parents.value=(await api.get(`${prefix}/recipients?query=${encodeURIComponent(parentSearch.value)}`)).items}catch(e){error.value=e.message}}
async function showReceipts(row){readPanel.value=row;unread.value=false;await loadReceipts()}
async function loadReceipts(page=1){
  const own=++receiptSequence,id=readPanel.value?.id;if(!id)return
  error.value='';try{const data=await api.get(`${prefix}/${id}/receipts?page=${page}&unreadOnly=${unread.value}`);if(own===receiptSequence&&readPanel.value?.id===id)reads.value=data}catch(e){if(own===receiptSequence)error.value=e.message}
}
async function upload(event){
  const files=[...event.target.files],target=draft.value;if(!files.length)return;error.value=''
  try{
    if(target.images.length+files.length>6)throw new Error('每条公告最多6张图片')
    if(files.some(f=>!['image/png','image/jpeg'].includes(f.type)||!f.size||f.size>5242880||f.name.length>160))throw new Error('请选择有效的PNG/JPG图片，单张不超过5 MB')
    if(target.images.reduce((sum,img)=>sum+(img.size||0),0)+files.reduce((sum,f)=>sum+f.size,0)>15728640)throw new Error('图片合计不能超过15 MB')
    readingImages.value=true
    const uploaded=await Promise.all(files.map(file=>new Promise((resolve,reject)=>{const reader=new FileReader();reader.onerror=()=>reject(new Error('图片读取失败'));reader.onload=()=>resolve({name:file.name,contentType:file.type,size:file.size,data:String(reader.result).split(',')[1]});reader.readAsDataURL(file)})))
    if(draft.value===target&&editor.value)target.images.push(...uploaded)
  }catch(e){error.value=e.message}finally{readingImages.value=false;event.target.value=''}
}
onMounted(()=>refresh(1));defineExpose({refresh})
</script>
<template>
  <section class="announcement-admin">
    <div class="ann-heading"><div><h2>公告管理</h2><p>仅超级管理员可发布 · 支持定向通知与全员公告</p></div><button class="button button-primary" @click="create">＋ 新建公告</button></div>
    <p v-if="error&&!editor&&!readPanel&&!deleteTarget&&!withdrawTarget" class="ann-error" role="alert">{{ error }}</p><p v-if="notice&&!editor" class="ann-notice" role="status">{{ notice }}</p>
    <div class="ann-table"><table><thead><tr><th>公告内容</th><th>状态 / 类型</th><th>接收范围</th><th>生效时间</th><th>展示 / 确认</th><th>操作</th></tr></thead><tbody><tr v-for="row in list.items" :key="row.id"><td><b>{{ row.title }}</b><small>{{ row.reminder==='LOGIN'?'每次登录提醒':'首次上线提醒' }}</small></td><td>{{ status(row) }}<small>{{ names[row.kind] }}</small></td><td>{{ row.audience==='ALL'?'全部用户（含新增账号）':`定向 ${row.recipientCount} 个账号` }}</td><td>{{ format(row.startsAt) }}<small>至 {{ row.endsAt?format(row.endsAt):'长期有效' }}</small></td><td>{{ row.shownCount }} / {{ row.readCount }}<small>接收 {{ row.recipientCount }} 人{{ row.audience==='ALL'?'（当前动态人数）':'' }}</small></td><td class="ann-actions"><button :disabled="busy" @click="edit(row)">{{ row.state==='DRAFT'?'编辑 / 发布':'查看' }}</button><button v-if="row.state!=='DRAFT'" @click="showReceipts(row)">阅读回执</button><button v-if="row.state==='PUBLISHED'" :disabled="busy" @click="withdrawTarget=row;error=''">撤回</button><button class="ann-danger" :disabled="busy" @click="deleteTarget=row;error=''">永久删除</button></td></tr><tr v-if="!list.items.length"><td colspan="6">{{ loading?'正在加载…':'暂无公告，点击“新建公告”开始发布' }}</td></tr></tbody></table></div>
    <div class="ann-pagination"><span>共 {{ list.total }} 条</span><button :disabled="loading||list.page<=1" @click="refresh(list.page-1)">上一页</button>{{ list.page }}<button :disabled="loading||list.page*20>=list.total" @click="refresh(list.page+1)">下一页</button></div>
    <Teleport to="body">
      <div v-if="editor" class="ann-admin-mask"><section class="ann-editor" role="dialog" aria-modal="true" aria-labelledby="ann-editor-title"><header><div><h2 id="ann-editor-title">{{ readOnly?'公告详情':draft.id?'编辑公告':'新建公告' }}</h2><p>先保存草稿，核对预览和接收范围，再发布</p></div><button aria-label="关闭编辑" :disabled="busy||readingImages" @click="editor=false">×</button></header>
        <div class="ann-editor-body"><p v-if="notice" class="ann-notice" role="status">{{ notice }}</p><p v-if="error" class="ann-error" role="alert">{{ error }}</p><fieldset :disabled="readOnly||busy||readingImages"><label>公告标题<input v-model="draft.title" maxlength="100" placeholder="例如：系统维护通知"></label><div class="ann-columns"><label>公告类型<select v-model="draft.kind"><option v-for="(name,key) in names" :key="key" :value="key">{{ name }}</option></select></label><label>提醒方式<select v-model="draft.reminder"><option value="ONCE">首次上线提醒，确认后不再弹出</option><option value="LOGIN">每次重新登录提醒</option></select></label></div><label>公告正文（文字或图片至少填写一项）<textarea v-model="draft.body" maxlength="20000" rows="8" placeholder="填写公告内容，支持分段换行"></textarea></label><small>{{ draft.body.length }} / 20000 字</small>
          <label v-if="!readOnly">公告图片<small>可只发图片 · 最多6张，每张5 MB，合计15 MB · PNG / JPG</small><input type="file" multiple accept="image/png,image/jpeg" aria-label="上传公告图片" @change="upload"></label><p v-if="readingImages" role="status">正在读取图片，请稍候…</p><div class="ann-images"><div v-for="(image,index) in draft.images" :key="image.id||index"><AnnouncementImage :image="image" :announcement-id="draft.id" admin manage/><button v-if="!readOnly" :aria-label="`移除图片${index+1}`" @click="draft.images.splice(index,1)">移除图片 {{ index+1 }}</button></div></div>
          <div class="ann-columns"><label>生效时间<input v-model="draft.startsAt" type="datetime-local"></label><label>结束时间（留空则长期有效）<input v-model="draft.endsAt" type="datetime-local"></label></div><label>接收范围<select v-model="draft.audience" @change="queryRecipients();queryParents()"><option value="ALL">全部用户（有效期内新账号也能接收）</option><option value="SELECTED">指定账号</option><option value="FILTER">按条件筛选（发布时固定名单）</option></select></label>
          <div v-if="draft.audience!=='ALL'" class="ann-audience"><label v-if="draft.audience==='SELECTED'">搜索账号或名称<input v-model="search" placeholder="输入后点击查询" @keydown.enter.prevent="queryRecipients()"></label><template v-else><div class="ann-columns"><label>会员状态<select v-model="draft.filterStatus"><option value="">不限状态</option><option value="TRIAL">试用中</option><option value="PAID">付费会员</option><option value="EXPIRED">已过期</option></select></label><label>会员及其下级（可选）<select v-model="draft.filterParentId"><option value="">不限归属</option><option v-for="row in parents" :key="row.id" :value="row.id">{{ row.username }} · {{ row.displayName }}</option></select></label></div><div class="ann-inline"><input v-model="parentSearch" aria-label="搜索上级账号" placeholder="搜索上级账号"><button @click="queryParents">查找上级</button></div></template><button @click="queryRecipients()">查询接收范围</button><p>{{ audienceText }}</p><button v-if="draft.audience==='SELECTED'" @click="draft.recipients=[]">清空选择</button><div class="ann-recipient-list"><label v-for="row in recipients.items" :key="row.id"><input v-if="draft.audience==='SELECTED'" v-model="draft.recipients" type="checkbox" :value="row.id">{{ row.username }} · {{ row.displayName }}</label></div><div class="ann-pagination"><button :disabled="recipients.page<=1" @click="queryRecipients(recipients.page-1)">上一页</button><span>{{ recipients.page }} / {{ Math.max(1,Math.ceil(recipients.total/20)) }}</span><button :disabled="recipients.page*20>=recipients.total" @click="queryRecipients(recipients.page+1)">下一页</button></div></div>
        </fieldset><section v-if="preview" class="ann-preview"><span>用户端预览 · {{ names[draft.kind] }}</span><h2>{{ draft.title }}</h2><div class="ann-body-text">{{ draft.body }}</div><AnnouncementImage v-for="(image,index) in draft.images" :key="image.id||index" :image="image" :announcement-id="draft.id" admin manage/><p>{{ audienceText }} · {{ draft.reminder==='LOGIN'?'每次登录提醒':'首次上线提醒' }}</p></section></div>
        <footer><button @click="preview=!preview">{{ preview?'收起预览':'预览公告' }}</button><button v-if="!readOnly" :disabled="busy||readingImages" @click="save(false)">保存草稿</button><button v-if="!readOnly" class="primary" :disabled="busy||readingImages" @click="save(true)">核对并发布</button></footer>
        <div v-if="publishConfirmation" class="ann-confirm-layer"><section role="dialog" aria-modal="true" aria-label="确认发布公告"><h3>确认发布这条公告？</h3><b>{{ draft.title }}</b><p>{{ audienceText }}</p><p>{{ format(draft.startsAt) }} 生效 · {{ draft.endsAt?`${format(draft.endsAt)}结束`:'长期有效' }}</p><p>包含 {{ draft.images.length }} 张图片。发布后内容和接收范围不可直接修改。</p><p v-if="error" class="ann-error" role="alert">{{ error }}</p><button :disabled="busy" @click="publishConfirmation=false">返回修改</button><button class="primary" :disabled="busy" @click="publish">{{ busy?'发布中…':'确认发布' }}</button></section></div>
      </section></div>
      <div v-if="readPanel" class="ann-admin-mask"><section class="ann-editor" role="dialog" aria-modal="true" aria-label="阅读回执"><header><div><h2>阅读回执</h2><p>{{ readPanel.title }} · 已展示不代表已阅读</p></div><button aria-label="关闭阅读回执" @click="readPanel=null;receiptSequence++">×</button></header><div class="ann-editor-body"><p v-if="error" class="ann-error" role="alert">{{ error }}</p><label class="ann-inline"><input v-model="unread" type="checkbox" @change="loadReceipts()">仅看未确认</label><div class="ann-table"><table><thead><tr><th>账号</th><th>首次展示</th><th>最后展示</th><th>确认阅读</th></tr></thead><tbody><tr v-for="row in reads.items" :key="row.id"><td>{{ row.username }}<small>{{ row.displayName }}</small></td><td>{{ format(row.firstShownAt) }}</td><td>{{ format(row.lastShownAt) }}</td><td>{{ row.readAt?format(row.readAt):'未确认' }}</td></tr></tbody></table></div><p v-if="!reads.items.length">暂无符合条件的账号</p><div class="ann-pagination"><span>共 {{ reads.total }} 人</span><button :disabled="reads.page<=1" @click="loadReceipts(reads.page-1)">上一页</button><button :disabled="reads.page*20>=reads.total" @click="loadReceipts(reads.page+1)">下一页</button></div></div></section></div>
      <div v-if="deleteTarget||withdrawTarget" class="ann-admin-mask"><section class="ann-confirm" role="dialog" aria-modal="true" :aria-label="deleteTarget?'永久删除公告':'撤回公告'"><h3>{{ deleteTarget?'永久删除这条公告？':'确认撤回这条公告？' }}</h3><b>{{ (deleteTarget||withdrawTarget).title }}</b><p>{{ deleteTarget?'公告正文、图片、接收名单和阅读回执将永久删除，删除后不可恢复。':'撤回后用户无法继续查看。' }}</p><p v-if="error" class="ann-error" role="alert">{{ error }}</p><button :disabled="busy" @click="deleteTarget=null;withdrawTarget=null">取消</button><button :class="{'ann-danger':deleteTarget}" :disabled="busy" @click="transition(deleteTarget?'delete':'withdraw')">{{ busy?'处理中…':deleteTarget?'确认永久删除':'确认撤回' }}</button></section></div>
    </Teleport>
  </section>
</template>
<style scoped>
.announcement-admin{min-width:0}.ann-heading{display:flex;justify-content:space-between;align-items:center;gap:16px}.ann-heading>.button{white-space:nowrap;flex-shrink:0}.ann-heading h2{font-size:20px;margin:0}.ann-heading p,.ann-editor header p{font-size:12px;color:#7b8da3;margin:8px 0}.ann-table{overflow:auto;margin-top:18px}.ann-table table{width:100%;min-width:780px;border-collapse:collapse;font-size:13px}.ann-table th,.ann-table td{text-align:left;vertical-align:top;padding:15px 12px;border-bottom:1px solid #e7edf4}.ann-table th{background:#f6f8fb;color:#73849a;font-weight:500}.ann-table small{display:block;color:#7d8ea3;font-size:11px;margin-top:7px}.ann-actions{min-width:180px}.announcement-admin button,.ann-admin-mask button{border:1px solid #d6e0eb;border-radius:7px;background:white;color:#3e5d7d;padding:8px 12px;cursor:pointer}.ann-actions button{font-size:12px;padding:5px 8px;margin:0 5px 6px 0}.ann-admin-mask .primary,.ann-heading .button-primary{background:#1678dd;color:white;border-color:#1678dd}.ann-danger{color:#bd3148!important;border-color:#e8b9c1!important}.ann-pagination{display:flex;align-items:center;gap:10px;justify-content:flex-end;padding:16px 0;font-size:12px;color:#788a9f}.ann-pagination>span:first-child{margin-right:auto}.ann-error{padding:12px;border-radius:7px;background:#fff0f2;color:#a6374a;font-size:13px;overflow-wrap:anywhere}.ann-notice{padding:12px;color:#267b5d;background:#ecfaf3;border-radius:7px;font-size:13px}.ann-admin-mask{position:fixed;inset:0;z-index:1150;background:#10213975;display:flex;align-items:center;justify-content:center;padding:24px;color:#263951}.ann-editor{position:relative;display:flex;flex-direction:column;background:white;border-radius:16px;width:min(900px,100%);max-height:90dvh;overflow:hidden;box-shadow:0 20px 70px #10213950}.ann-editor>header{display:flex;justify-content:space-between;align-items:flex-start;padding:22px 26px;border-bottom:1px solid #e8eef4}.ann-editor header h2{margin:0;font-size:21px}.ann-editor header>button{font-size:24px;border:0;padding:0 4px}.ann-editor-body{padding:22px 26px;overflow:auto;min-height:0}.ann-editor fieldset{border:0;padding:0;margin:0;min-width:0}.ann-editor label{display:flex;flex-direction:column;gap:8px;font-size:13px;margin:12px 0}.ann-editor input,.ann-editor textarea,.ann-editor select{width:100%;min-width:0;border:1px solid #d6e0eb;border-radius:7px;padding:10px;color:#263951;background:white;font:inherit}.ann-editor textarea{resize:vertical}.ann-editor small{color:#8495a9;font-size:11px}.ann-columns{display:grid;grid-template-columns:1fr 1fr;gap:18px}.ann-inline{display:flex!important;flex-direction:row!important;align-items:center;gap:10px}.ann-inline input[type=checkbox],.ann-recipient-list input{width:auto}.ann-audience{border:1px solid #e0e9f2;background:#f9fbfd;padding:16px;border-radius:9px;margin-top:12px}.ann-recipient-list{max-height:200px;overflow:auto}.ann-recipient-list label{flex-direction:row;align-items:center;overflow-wrap:anywhere}.ann-images{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px}.ann-preview{border:1px solid #d9e5f1;border-radius:10px;padding:20px;margin-top:20px}.ann-preview>span{color:#267bd1;font-size:12px}.ann-body-text{white-space:pre-wrap;overflow-wrap:anywhere;line-height:1.9;font-size:14px}.ann-preview>p{font-size:12px;color:#7a8da3}.ann-editor>footer{display:flex;justify-content:flex-end;gap:10px;padding:18px 26px;border-top:1px solid #e8eef4}.ann-confirm-layer{position:absolute;inset:0;background:#10213975;display:grid;place-items:center;padding:20px}.ann-confirm-layer section,.ann-confirm{background:white;border-radius:12px;width:min(520px,100%);padding:26px;overflow-wrap:anywhere;max-height:85dvh;overflow:auto}.ann-confirm-layer button,.ann-confirm button{margin-right:10px}.ann-confirm-layer p,.ann-confirm p{line-height:1.8;font-size:13px}.ann-admin-mask button:disabled,.announcement-admin button:disabled{opacity:.5;cursor:default}@media(max-width:600px){.ann-admin-mask{padding:12px}.ann-editor>header,.ann-editor-body,.ann-editor>footer{padding:16px}.ann-columns{grid-template-columns:1fr;gap:0}.ann-heading{align-items:flex-start}.ann-images{grid-template-columns:repeat(2,minmax(0,1fr))}.ann-editor>footer{flex-wrap:wrap}.ann-confirm-layer section,.ann-confirm{padding:20px}.ann-editor{max-height:94dvh}}
</style>
