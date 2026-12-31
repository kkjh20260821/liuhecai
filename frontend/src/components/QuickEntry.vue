<script setup>
import { createRequestId } from '../domain/requestId'
import { computed, nextTick, onMounted, onBeforeUnmount, ref, watch } from 'vue'
import { api } from '../api'
import { market } from '../state/market'
import { identity } from '../state/account'
import { createClipboardMonitor } from '../domain/clipboardMonitor'
import { readSalesPreference, writeSalesPreference } from '../domain/salesPreferences'
import QuickImageCaseDialog from './QuickImageCaseDialog.vue'

const props = defineProps({ salespersonId: { type: String, default: 'manager' }, fallbackPlayCode: { type: String, default: 'TE_MA' }, fallbackPlayName: { type: String, default: '特码' }, recordingPaused: Boolean, confirmHongKong: {type:Function,required:true} })
const emit = defineEmits(['recorded', 'clipboard-started', 'draft-change'])
const raw = ref(''), busy = ref(false), error = ref(''), notice = ref(''), tasks = ref([]), autoRegion = ref(readSalesPreference(identity.account?.id, 'autoRegion'))
const imageNotice = ref(false), imageUploading = ref(false), imageCase = ref(null), imageCases = ref([]), imageRetry = ref(null)
const imageLabels={RECEIVED:'待核对',OCR_QUEUED:'等待识别',OCR_PROCESSING:'识别中',REVIEW_REQUIRED:'待修复',OCR_FAILED:'识别失败',RESOLVED:'已入单',ORDER_REMOVED:'订单已移除'}
let imagePolling=-1
const imageSeen=new Map()
const clipboardEnabled = ref(false), clipboardConnecting = ref(false), clipboardStatus = ref('已停用剪贴板监控'), dragging = ref(false)
const canAutoProcess = computed(() => identity.account?.permissions?.includes('AUTO_PROCESS'))
const canImageProcess = computed(() => canAutoProcess.value&&identity.account?.permissions?.includes('IMAGE_BET'))
const hidden = new Set(JSON.parse(sessionStorage.getItem('dfh:hiddenTasks') || '[]')), seen = new Map(), timers = new Set()
function persistHidden() { try { sessionStorage.setItem('dfh:hiddenTasks', JSON.stringify([...hidden].slice(-200))) } catch {} }
let pollTimer, clipboardTimer, disposed = false, polling = 0, intent = null, generation = 0, latestTaskId = null, intakeVersion = 0
const visibleTasks = computed(() => tasks.value.filter(task => !hidden.has(task.taskId)))
const labels = { PENDING: '等待处理', PROCESSING: '正在解析', PREVIEW: '解析完成', SUCCESS: '已入单', FAILED: '处理失败', CANCELLED: '已取消' }
function context() { return { salespersonId: props.salespersonId === 'manager' ? null : props.salespersonId, fallbackLotteryCode: market.lotteryCode, fallbackPlayCode: props.fallbackPlayCode, sourceLotteryCode: market.lotteryCode, sourceIssueNumber: market.issue?.current, autoRegionDetect: autoRegion.value } }
function fingerprint() { return JSON.stringify({ accountId: identity.account?.id, ...context(), rawText: raw.value.trim() }) }
const clipboard = createClipboardMonitor({
  readText: () => {
    if (!navigator.clipboard?.readText) throw Object.assign(new Error('Unavailable'), { code: 'CLIPBOARD_UNAVAILABLE' })
    return navigator.clipboard.readText()
  },
  context: () => ({ accountId: identity.account?.id, intakeVersion, ...context() }),
  ready: () => !disposed && !props.recordingPaused && canAutoProcess.value && !busy.value && !market.loading && Boolean(market.issue?.current),
  state: status => { clipboardEnabled.value = status.enabled; clipboardConnecting.value = !!status.connecting; clipboardStatus.value = status.message },
  accept: async (text, valid) => { raw.value = text; await submit({ automatic: true, valid }) }
})
async function enableClipboard() {
  if (!canAutoProcess.value || disposed) return
  if (await clipboard.start()) emit('clipboard-started')
}
function toggleClipboard(event) {
  const enabled = event.target.checked
  writeSalesPreference(identity.account?.id, 'clipboard', enabled)
  if (enabled) enableClipboard(); else clipboard.stop()
}
function clear() { raw.value = ''; intent = null; notice.value = ''; imageCase.value = null }
function readImage(file) {
  return new Promise((resolve, reject) => {
    const reader = new FileReader()
    reader.onerror = () => reject(new Error('图片读取失败'))
    reader.onload = () => resolve(String(reader.result).split(',', 2)[1] || '')
    reader.readAsDataURL(file)
  })
}
async function uploadImage(file) {
  if (imageUploading.value) return
  if (!file?.type || !['image/png', 'image/jpeg', 'image/webp', 'image/gif'].includes(file.type) || !file.size || file.size > 20 * 1024 * 1024) {
    error.value = '只支持不超过 20 MB 的 PNG、JPEG、WebP 或 GIF 图片'; return
  }
  const current=generation,owner=identity.account?.id,person=props.salespersonId,lottery=market.lotteryCode
  imageUploading.value = true; error.value = ''; imageCase.value = null
  try {
    const imageBase64 = await readImage(file)
    if(disposed||current!==generation||owner!==identity.account?.id)return
    const payload={
      sourceType: 'PASTE', sourceKey: `paste:${createRequestId()}`, wechatAccountKey: null, conversationName: null,
      salespersonId: person === 'manager' ? null : person, fallbackLotteryCode: lottery,
      contentType: file.type, imageBase64
    }
    imageRetry.value={payload,current,owner}
    await submitImage(imageRetry.value)
  } catch (e) { if(!disposed&&current===generation)error.value=e.message||'图片读取失败' }
  finally { if(current===generation)imageUploading.value=false }
}
async function submitImage(attempt=imageRetry.value){
  if(!attempt||disposed||attempt.current!==generation||attempt.owner!==identity.account?.id)return
  imageUploading.value=true;error.value=''
  try{
    const row=await api.post('/api/bets/quick/image-cases',attempt.payload)
    if(disposed||attempt.current!==generation||attempt.owner!==identity.account?.id)return
    imageCase.value=row;imageNotice.value=true;imageRetry.value=null
    imageCases.value=[row,...imageCases.value.filter(item=>item.id!==row.id)].slice(0,20)
    notice.value=row.ocrAvailable?'图片已接收，正在识别并复算，请核对处理结果。':'图片已保存。当前环境未接入 OCR，请对照原图手工录入文字后再点击“快捷统计”。'
  }catch(e){if(!disposed&&attempt.current===generation)error.value=e.status&&e.status<500?e.message:'图片接收结果尚未确认，请重试；相同来源编号不会重复入单'}
  finally{if(attempt.current===generation)imageUploading.value=false}
}
async function loadImages(force=false){
  if(disposed||imagePolling===generation||!identity.account?.id||(!force&&!imageCases.value.some(row=>['OCR_QUEUED','OCR_PROCESSING'].includes(row.status))))return
  const current=generation,owner=identity.account.id;imagePolling=current
  try{
    const rows=await api.get('/api/bets/quick/image-cases')
    if(disposed||current!==generation||owner!==identity.account?.id)return
    if(!Array.isArray(rows))throw new Error('图片处理列表格式无效')
    imageCases.value=rows.filter(row=>(row.salespersonId||'manager')===props.salespersonId).slice(0,20)
    if(imageCase.value){const row=rows.find(item=>item.id===imageCase.value.id);if(row)imageCase.value=row}
    for(const row of rows){
      if(imageSeen.get(row.id)===row.status)continue
      imageSeen.set(row.id,row.status)
      if(row.status==='RESOLVED'){notice.value='图片识别已入单，请核对原图、文字与订单金额';emit('recorded')}
    }
  }catch(e){if(!disposed&&current===generation)error.value=`图片处理状态暂未确认：${e.message}`}
  finally{if(imagePolling===current)imagePolling=-1}
}
function imageChanged(row){imageCase.value=row;imageCases.value=imageCases.value.map(item=>item.id===row.id?row:item);loadImages(true)}
function imageInput(event) {
  const files = event.type === 'paste' ? [...(event.clipboardData?.items || [])].filter(item => item.kind === 'file').map(item => item.getAsFile()) : [...(event.dataTransfer?.files || [])]
  if (!files.length) return
  event.preventDefault(); dragging.value = false
  if (files.length !== 1 || !files[0]?.type.startsWith('image/')) { error.value = '请一次拖入一张图片'; return }
  uploadImage(files[0])
}
function reconcile(rows) {
  tasks.value = rows
  for (const task of rows) {
    if (seen.get(task.taskId) === task.status) continue
    seen.set(task.taskId, task.status)
    if (task.taskId === latestTaskId && task.status === 'FAILED') notice.value = ''
    if (task.taskId === latestTaskId && task.status === 'SUCCESS') notice.value = `已入单：${task.betCount} 注，合计 ${Number(task.totalAmount).toFixed(2)}`
    if (task.orderId && ['SUCCESS', 'FAILED'].includes(task.status)) emit('recorded')
    if (['SUCCESS', 'CANCELLED'].includes(task.status)) {
      const timer = setTimeout(() => { hidden.add(task.taskId); persistHidden(); tasks.value = [...tasks.value]; timers.delete(timer) }, 1800)
      timers.add(timer)
    }
  }
}
async function load(force = false) {
  if (disposed || polling === generation + 1 || (!force && !tasks.value.some(task => ['PENDING', 'PROCESSING', 'PREVIEW'].includes(task.status)))) return
  const current = generation; polling = current + 1
  try {
    const rows = await api.get(`/api/bets/quick/tasks?salespersonId=${encodeURIComponent(props.salespersonId)}`)
    if (!disposed && current === generation) reconcile(rows)
  } catch (e) { if (!disposed && current === generation) error.value = `任务状态暂未确认：${e.message}，可刷新重试` }
  finally { if (polling === current + 1) polling = 0 }
}
async function enqueue(snapshot) {
  if (props.recordingPaused) { error.value = '全平台临时禁录，暂停提交新单'; return }
  if (disposed || fingerprint() !== snapshot.fingerprint || snapshot.valid && !snapshot.valid()) { error.value = '原文、业务员、当前期或监听状态已变化，请重新统计'; return }
  const current = generation
  busy.value = true; error.value = ''
  try {
    const task = await api.post('/api/bets/quick/tasks', snapshot.payload, { headers: { 'X-DFH-Submission-Intent': 'confirmed' } })
    if (disposed || current !== generation) return
    latestTaskId = task.taskId
    notice.value = '已接收完整原单，正在由后端复算并入库'
    reconcile([task, ...tasks.value.filter(row => row.taskId !== task.taskId)].slice(0, 30))
    if (fingerprint() === snapshot.fingerprint) raw.value = ''
    intent = null
  } catch (e) {
    if (disposed || current !== generation) return
    error.value = e.status && e.status < 500 ? e.message : '接收结果尚未确认；重试将使用相同任务 ID'
    if (e.status && e.status < 500) intent = null
  } finally { if (current === generation) busy.value = false }
}
async function submit(options = {}) {
  if (props.recordingPaused) { error.value = '全平台临时禁录，暂停提交新单'; return }
  if (busy.value || !raw.value.trim()) return
  if (!market.issue?.current || market.loading) { error.value = '正在读取当前期，请稍后重试'; return }
  const signature = fingerprint(), current = generation
  if (intent?.valid && !intent.valid()) intent = null
  busy.value = true; error.value = ''; notice.value = ''
  const data = { ...context(), rawText: raw.value.trim() }
  try {
    if(intent?.fingerprint!==signature){
    let preview
    try { preview = await api.post('/api/bets/quick/preview', data) }
    catch (e) { if (!e.status || e.status !== 400) throw e }
    if (disposed || current !== generation) return
    if (signature !== fingerprint() || options.valid && !options.valid()) { error.value = '输入内容、接收归属或监听状态已变化，请重新统计'; return }
    if (preview && !preview.previewCheck) throw new Error('预览校验信息缺失，请刷新后重新预览')
    const taskId = createRequestId()
    intent = { fingerprint: signature, valid: options.valid, preview, payload: { ...data, taskId, sourceBatchId: createRequestId(), sourceRawText: data.rawText, sourceOrder: 0,
      sourceValidationRawText: data.rawText, sourceValidationOrder: 0, deduplicate: false, ...(preview ? { previewCheck: preview.previewCheck } : {}) } }
    }
    const snapshot=intent
    if(!await props.confirmHongKong(snapshot.preview?.lotteryCode))return
    if(disposed||current!==generation||signature!==fingerprint()||options.valid&&!options.valid())return
    await enqueue(intent)
  } catch (e) { if (!disposed && current === generation) error.value = e.message }
  finally { if (current === generation) busy.value = false }
}
function keydown(event) { if (event.key === 'Enter' && !event.shiftKey && !event.ctrlKey && !event.altKey && !event.isComposing) { event.preventDefault(); submit() } }
function dismiss(task) { hidden.add(task.taskId); persistHidden(); tasks.value = [...tasks.value] }
function refresh() { load(true);loadImages(true) }
watch([()=>identity.account?.id,()=>props.salespersonId],()=>{imageCase.value=null;imageCases.value=[];imageNotice.value=false;imageUploading.value=false;imageRetry.value=null;imageSeen.clear();nextTick(()=>loadImages(true))})
watch(() => props.salespersonId, () => { generation++; busy.value = false; intent = null; tasks.value = []; notice.value = ''; error.value = ''; latestTaskId = null; load(true) })
watch([() => market.lotteryCode, () => props.fallbackPlayCode], () => { intent = null })
watch(autoRegion, value => writeSalesPreference(identity.account?.id, 'autoRegion', value))
watch([() => identity.account?.id, () => props.salespersonId, () => market.lotteryCode, () => market.issue?.current, () => props.fallbackPlayCode, autoRegion], () => { intakeVersion++ }, { flush: 'sync' })
watch([raw, busy], () => emit('draft-change', Boolean(raw.value.trim() || busy.value)), { immediate: true })
watch(() => identity.account?.id, () => { clipboard.stop('账号已切换，监听已暂停'); generation++; busy.value = false; intent = null; raw.value = ''; tasks.value = []; notice.value = ''; error.value = ''; latestTaskId = null; autoRegion.value = readSalesPreference(identity.account?.id, 'autoRegion'); load(true) })
watch(canAutoProcess, allowed => { if (!allowed) clipboard.stop('当前账号未启用自动录单权限') })
watch(() => props.recordingPaused, paused => { if (paused) { clipboard.stop('全平台临时禁录，剪贴板录单已暂停'); intent = null } })
onMounted(() => { load(true);loadImages(true); pollTimer = setInterval(()=>{load();loadImages()}, 750); clipboardTimer = setInterval(clipboard.poll, 500); if (readSalesPreference(identity.account?.id, 'clipboard')) enableClipboard(); window.addEventListener('dfh:refresh', refresh) })
onBeforeUnmount(() => { disposed = true; generation++; clipboard.stop(''); clearInterval(clipboardTimer); clearInterval(pollTimer); for (const timer of timers) clearTimeout(timer); window.removeEventListener('dfh:refresh', refresh) })
</script>

<template>
  <section id="quick-stat" class="quick-input panel quick-entry">
    <header class="quick-entry-heading"><b>快捷统计 · 新解析器</b><span>识别成功率不是100%，注意查看</span><small>未注明玩法时按当前选择「{{ fallbackPlayName }}」统计，原文指定玩法优先</small></header>
    <div class="quick-entry-examples"><span>三中二 01 02 03 04 05 每注50</span><span>五不中 01 05 12 19 28 每注20</span><strong>新规则唯一入口</strong></div>
    <div class="quick-image-drop-zone" :class="{ dragging }" @dragover.prevent="dragging=true" @dragleave="dragging=false" @drop="imageInput">
      <textarea id="quick-bet-input" v-model="raw" aria-label="原文录入" rows="4" maxlength="20000" placeholder="在这里粘贴或输入指令，也可拖入图片…" @keydown="keydown" @paste="imageInput" />
      <span v-if="dragging" class="quick-drop-caption">松开以提交图片识别</span>
    </div>
    <div class="quick-actions"><button class="button button-primary" :disabled="recordingPaused || busy || !raw.trim()" @click="submit()">{{ recordingPaused?'暂时禁录':busy ? '提交中…' : '快捷统计' }}</button><button class="button button-light" :disabled="busy || !raw" @click="clear">清空</button><label><input type="checkbox" v-model="clipboardEnabled" :disabled="recordingPaused || !canAutoProcess || clipboardConnecting" @change="toggleClipboard"> 自动剪贴板</label><label title="未写地区默认澳门；明确写出港澳时自动拆单"><input v-model="autoRegion" aria-label="自动识别地区" type="checkbox"> 默认澳门（港澳自动拆单）</label><small v-if="clipboardStatus" class="clipboard-status" :title="clipboardStatus" role="status">{{ clipboardStatus }}</small></div>
    <p v-if="error" class="form-error" role="alert">{{ error }} <button v-if="imageRetry" class="text-button" :disabled="imageUploading" @click="submitImage()">重试图片提交</button><button class="text-button" @click="refresh">刷新任务</button></p>
    <p v-if="notice" class="quick-notice" role="status">{{ notice }}</p>
    <section v-if="visibleTasks.length" class="quick-task-list" aria-label="投注处理队列"><header><b>投注处理队列</b><small>接收后自动处理，结果可在下方单据核对</small></header>
      <article v-for="task in visibleTasks" :key="task.taskId" :data-task-id="task.taskId"><div><strong :class="{ 'form-error': task.status==='FAILED' }">{{ labels[task.status] }}</strong><small v-if="task.betCount">{{ task.playName }} · {{ task.betCount }} 注 · {{ Number(task.totalAmount).toFixed(2) }}</small><button v-if="task.status==='FAILED'" class="text-button" @click="dismiss(task)">移除提示</button></div><p>{{ task.rawText }}</p><p v-if="task.errorMessage" class="form-error">{{ task.errorMessage }}</p></article>
    </section>
    <section v-if="imageCases.length" class="quick-image-case-list" aria-label="图片处理记录"><header><b>图片处理</b><button class="text-button" @click="loadImages(true)">刷新图片状态</button></header><button v-for="row in imageCases" :key="row.id" class="quick-image-case" :data-image-case-id="row.id" @click="imageCase=row;imageNotice=true"><span>{{ imageLabels[row.status]||row.status }}</span><small>{{ row.ocrText||'原图已留存' }}</small><b>查看</b></button></section>

    <QuickImageCaseDialog v-if="imageNotice&&imageCase" :key="imageCase.id" :item="imageCase" :can-process="Boolean(canImageProcess) && !recordingPaused" @close="imageNotice=false" @changed="imageChanged" @recorded="emit('recorded')" />
  </section>
</template>

<style scoped>
.quick-image-dialog{max-height:90vh;overflow:auto}.quick-image-case-list{margin-top:12px;border-top:1px solid #e4eaf2;padding-top:10px}.quick-image-case-list>header{display:flex;justify-content:space-between;align-items:center;font-size:13px}.quick-image-case{display:flex;align-items:center;gap:12px;width:100%;padding:10px;margin-top:6px;border:1px solid #e2e8f0;border-radius:7px;background:#f7f9fc;text-align:left}.quick-image-case span{white-space:nowrap;color:#3975bd}.quick-image-case small{flex:1;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;min-width:0}.quick-image-case b{font-size:12px}.quick-input-label{display:block;font-size:13px;font-weight:700;margin-bottom:9px;color:#50637a}.quick-actions label{display:flex;align-items:center;gap:5px;font-size:12px;color:#303133;white-space:nowrap}.quick-notice{color:#19856c;font-size:13px}.quick-task-list{border-top:1px solid #e4eaf2;margin-top:14px;padding-top:14px}.quick-task-list header,.quick-task-list article>div{display:flex;align-items:center;gap:12px;flex-wrap:wrap}.quick-task-list header small{color:#8795a6;font-size:12px}.quick-task-list article{background:#f7f9fc;border:1px solid #e6edf7;border-radius:9px;padding:10px 12px;margin-top:9px;font-size:13px}.quick-task-list article p{margin:6px 0;white-space:pre-wrap;overflow-wrap:anywhere}.quick-task-list article strong{color:#3975bd}.quick-task-list article small{color:#65758b}.quick-task-list article button{margin-left:auto}.quick-entry{min-width:0}.quick-entry textarea{width:100%;box-sizing:border-box}.quick-image-preview{display:block;max-width:100%;max-height:300px;margin:12px auto;border:1px solid #e2e8f0;border-radius:7px;object-fit:contain}@media(max-width:600px){.quick-task-list header small{flex-basis:100%}}
</style>
