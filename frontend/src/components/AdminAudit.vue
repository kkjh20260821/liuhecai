<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { api } from '../api'
import { boundedAdminMemberRequest } from '../domain/adminMembers'
import { auditActions, auditPresets, auditRange, auditTime, auditActionTone, normalizeAudit } from '../domain/adminAudit'

const props = defineProps({ sessionKey: { type: String, default: '' } })
const emit = defineEmits(['session-expired'])
const draft = ref({ ...auditRange('30d'), actionCode: '', keyword: '' })
const applied = ref({ ...draft.value }), preset = ref('30d'), pageSize = ref(50)
const snapshot = ref(null), loading = ref(false), error = ref(''), owner = ref(null)
const pages = computed(() => Math.max(1, Math.ceil((snapshot.value?.total || 0) / (snapshot.value?.pageSize || pageSize.value))))
const targetNames = { MEMBER: '会员', FINANCE_MEMBER: '财务账本会员', PLAN: '套餐', ACCOUNTING_ACCESS: '查账授权', ADMIN: '管理员', SYSTEM: '系统' }
let sequence = 0, request, disposed = false, requestedPage = 1

function clear() { sequence++; request?.cancel(); request = null; snapshot.value = null; loading.value = false; owner.value = null }
async function read(page = requestedPage) {
  requestedPage = page
  request?.cancel()
  const current = ++sequence, expectedKey = props.sessionKey
  loading.value = true; error.value = ''
  const query = new URLSearchParams({ ...applied.value, page, pageSize: pageSize.value })
  const pending = boundedAdminMemberRequest(async signal => {
    const identity = await api.get('/api/admin/auth/me', { signal })
    if (!identity?.id || !identity.username) throw new Error('管理员身份数据不完整，请重新登录')
    if (owner.value && identity.id !== owner.value) return { changed: true }
    const data = normalizeAudit(await api.get(`/api/admin/audit-logs?${query}`, { signal }))
    return { identity, data }
  })
  request = pending
  try {
    const result = await pending.promise
    if (disposed || current !== sequence || props.sessionKey !== expectedKey) return
    if (result.changed) { clear(); error.value = '管理员账号已变更，请重新进入操作审计'; return }
    owner.value = result.identity.id
    snapshot.value = result.data
  } catch (e) {
    if (disposed || current !== sequence || e.name === 'AbortError') return
    if (e.status === 401 || e.status === 403) { clear(); if (e.status === 401) emit('session-expired') }
    error.value = e.timeout ? '查询超时，请重试' : e.message || '审计记录读取失败'
  } finally { if (current === sequence) { loading.value = false; if (request === pending) request = null } }
}
function search() {
  if (draft.value.startDate && draft.value.endDate && draft.value.startDate > draft.value.endDate) { error.value = '结束日期不能早于开始日期'; return }
  applied.value = { ...draft.value, keyword: draft.value.keyword.trim() }; preset.value = 'custom'; read(1)
}
function selectRange(key) {
  draft.value = { ...draft.value, ...auditRange(key) }; applied.value = { ...draft.value, keyword: draft.value.keyword.trim() }
  preset.value = key; read(1)
}
function reset() { draft.value = { actionCode: '', keyword: '', ...auditRange('30d') }; pageSize.value = 50; selectRange('30d') }
watch(() => props.sessionKey, () => { clear(); reset() }, { immediate: true })
onBeforeUnmount(() => { disposed = true; clear() })
defineExpose({ refresh: () => read() })
</script>

<template>
  <section class="audit-panel" :aria-busy="loading">
    <header class="audit-header">
      <div><h2>审计记录查询</h2><p>服务端按日期、操作类型和关键词检索，适合长期日志快速查询</p></div>
      <form class="audit-toolbar" @submit.prevent="search">
        <label><span>开始日期</span><input v-model="draft.startDate" type="date"></label><i>至</i>
        <label><span>结束日期</span><input v-model="draft.endDate" type="date"></label>
        <select v-model="draft.actionCode" aria-label="操作类型"><option value="">全部操作</option><option v-for="(label, code) in auditActions" :key="code" :value="code">{{ label }}</option></select>
        <input v-model="draft.keyword" aria-label="审计关键词" maxlength="100" placeholder="管理员、会员、内容或IP">
        <button type="submit" :disabled="loading">{{ loading ? '查询中…' : '查询' }}</button><button type="button" class="audit-reset" :disabled="loading" @click="reset">重置</button>
      </form>
    </header>
    <div class="audit-preset-bar"><span>快捷范围</span><button v-for="[key, title] in auditPresets" :key="key" :class="{ active: preset === key }" :disabled="loading" @click="selectRange(key)">{{ title }}</button><em>日期按北京时间统计，结束日期包含当天</em></div>
    <div v-if="error" class="audit-error" role="alert">{{ error }}<button :disabled="loading" @click="read()">重试</button><span v-if="snapshot">以下保留上次成功查询的结果。</span></div>
    <div class="audit-summary-bar"><span v-if="snapshot">共找到 <b>{{ snapshot.total }}</b> 条，当前第 {{ snapshot.page }} / {{ pages }} 页</span><span v-else>尚未读取审计记录</span><span>审计记录只读，不允许修改或删除</span></div>
    <div class="audit-scroll" tabindex="0" aria-label="审计记录表格">
      <table class="audit-table"><thead><tr><th>操作时间</th><th>执行管理员</th><th>操作对象</th><th>操作与详细变更</th><th>来源</th></tr></thead>
        <tbody><tr v-for="row in snapshot?.items || []" :key="`${row.source}:${row.id}`">
          <td class="audit-time"><b>{{ auditTime(row.createdAt)[0] }}</b><small>{{ auditTime(row.createdAt)[1] }}</small><code>#{{ row.id }}</code></td>
          <td><div class="audit-person"><i>管</i><span><b>{{ row.operatorDisplayName || '系统管理员' }}</b><small>{{ row.operatorAccount }}</small></span></div></td>
          <td><div class="audit-target"><i>{{ (targetNames[row.targetType] || '系统').slice(0, 1) }}</i><span><b>{{ row.targetDisplayName || targetNames[row.targetType] || '系统' }}</b><small>{{ row.targetAccount || '记录 ID' }} · {{ row.targetId || '未记录' }}</small></span></div></td>
          <td class="audit-detail"><div><em class="audit-action" :class="auditActionTone(row.actionCode)">{{ auditActions[row.actionCode] || row.actionCode }}</em></div><ul><li v-for="(line, i) in row.details" :key="i">{{ line }}</li></ul></td>
          <td class="audit-source"><b>{{ row.ipAddress || '未记录' }}</b><small>操作 IP</small></td>
        </tr></tbody>
      </table>
      <p v-if="loading" class="audit-empty" role="status">正在查询审计日志…</p><p v-else-if="snapshot && !snapshot.items.length" class="audit-empty">没有符合条件的审计记录</p>
    </div>
    <footer class="audit-pagination"><label>每页<select v-model.number="pageSize" aria-label="每页" :disabled="loading" @change="read(1)"><option :value="20">20条</option><option :value="50">50条</option><option :value="100">100条</option></select></label><div><button :disabled="loading || !snapshot || snapshot.page <= 1" @click="read(snapshot.page - 1)">上一页</button><span>第 <b>{{ snapshot?.page || 1 }}</b> 页</span><button :disabled="loading || !snapshot || snapshot.page >= pages" @click="read(snapshot.page + 1)">下一页</button></div></footer>
    <p class="audit-scope">仅展示本地已保存事件。未记录的 IP 保持为空；不返回密码、操作原因或变更前后内容。<span v-if="snapshot?.omittedCount">另有 {{ snapshot.omittedCount }} 条记录格式不完整，未纳入查询。</span></p>
  </section>
</template>

<style scoped>
.audit-panel{background:white;border:1px solid #e4eaf0;border-radius:12px;overflow:hidden;min-width:0;font-size:12px;color:#3f536a}.audit-header{display:flex;flex-wrap:wrap;align-items:flex-end;gap:24px;padding:20px;border-bottom:1px solid #edf1f5}.audit-header>div{min-width:250px}.audit-header h2{margin:0 0 6px;font-size:16px;color:#20364e}.audit-header p{margin:0;color:#8495a8;font-size:11px}.audit-toolbar{display:flex;align-items:flex-end;gap:8px;margin-left:auto}.audit-toolbar label{display:flex;flex-direction:column;gap:4px}.audit-toolbar label span{color:#8495a8;font-size:9px}.audit-toolbar>i{color:#9aa9b9;padding-bottom:11px;font-style:normal}.audit-toolbar input,.audit-toolbar select{color:#3f536a;background:#fff;border:1px solid #d7e1eb;border-radius:8px;outline:0;height:38px}.audit-toolbar label input{width:142px;padding:0 9px}.audit-toolbar>input{width:220px;padding:0 12px}.audit-toolbar select{min-width:150px;max-width:230px;padding:0 30px 0 11px}.audit-toolbar input:focus,.audit-toolbar select:focus{border-color:#2582d8;box-shadow:0 0 0 3px #2582d814}.audit-toolbar button{color:#fff;background:#1679db;border:1px solid #1679db;border-radius:8px;height:38px;padding:0 16px;font-weight:700;white-space:nowrap}.audit-toolbar .audit-reset{color:#60758d;background:#fff;border-color:#d7e1eb}button:disabled{opacity:.55;cursor:default}button{cursor:pointer}.audit-preset-bar{color:#8192a5;background:#fbfcfe;border-bottom:1px solid #edf1f5;display:flex;align-items:center;gap:7px;padding:11px 20px;font-size:10px}.audit-preset-bar>span{margin-right:3px;font-weight:700}.audit-preset-bar button{color:#61768d;background:#fff;border:1px solid #dbe4ed;border-radius:14px;height:27px;padding:0 10px;font-size:10px}.audit-preset-bar button.active{color:#fff;background:#247dd1;border-color:#247dd1}.audit-preset-bar em{color:#91a0af;margin-left:auto;font-style:normal}.audit-summary-bar{color:#8192a5;background:#f8fafc;display:flex;justify-content:space-between;padding:11px 20px;font-size:10px}.audit-summary-bar b{color:#176fc7;font-size:12px}.audit-scroll{overflow-x:auto;max-width:100%}.audit-table{width:100%;min-width:1120px;white-space:normal;border-collapse:collapse;text-align:left}.audit-table th{background:#f8fafc;color:#8192a5;font-size:10px;padding:12px 14px;font-weight:600;border-bottom:1px solid #edf1f5}.audit-table th:first-child{width:125px}.audit-table th:nth-child(2){width:190px}.audit-table th:nth-child(3){width:250px}.audit-table th:nth-child(5){width:125px}.audit-table td{vertical-align:top;padding:17px 14px;border-bottom:1px solid #edf1f5}.audit-table tbody tr:hover{background:#fbfdff}.audit-time b,.audit-time small,.audit-time code{display:block}.audit-time b{color:#354b63;font-size:11px}.audit-time small{color:#6d8094;margin:4px 0;font-size:12px}.audit-time code{color:#9aa8b7;font-size:9px;max-width:135px;overflow-wrap:anywhere}.audit-person,.audit-target{display:flex;align-items:center;gap:10px}.audit-person>i,.audit-target>i{border-radius:10px;flex:none;display:grid;place-items:center;width:34px;height:34px;font-style:normal;font-weight:800}.audit-person>i{color:#176dc0;background:#e7f3fd}.audit-target>i{color:#fff;background:linear-gradient(135deg,#1875dc,#28a0dd)}.audit-person b,.audit-target b{display:block;color:#20364e;font-size:12px}.audit-person small,.audit-target small{display:block;color:#8999aa;overflow-wrap:anywhere;max-width:205px;margin-top:4px;font-size:10px}.audit-action{color:#35617f;background:#edf4f8;border-radius:12px;padding:4px 9px;font-size:10px;font-style:normal;font-weight:700;display:inline-block}.audit-action.money{color:#08795e;background:#e3f7f0}.audit-action.danger{color:#ad414a;background:#ffeaec}.audit-action.relation{color:#7b5a12;background:#fff3d7}.audit-detail ul{display:flex;flex-wrap:wrap;gap:6px;margin:9px 0 0;padding:0;list-style:none}.audit-detail li{color:#50657b;background:#f8fafc;border:1px solid #e4eaf0;border-radius:6px;padding:5px 8px;font-size:11px;line-height:1.45;overflow-wrap:anywhere}.audit-source b{display:block;color:#40566d;font-family:ui-monospace,SFMono-Regular,Menlo,monospace;font-size:10px}.audit-source small{display:block;color:#95a3b2;margin-top:5px;font-size:9px}.audit-pagination{display:flex;justify-content:space-between;align-items:center;padding:13px 20px;background:#fbfcfe;border-top:1px solid #e9eef3;font-size:11px;color:#75879b}.audit-pagination label,.audit-pagination>div{display:flex;align-items:center;gap:9px}.audit-pagination select{color:#526981;background:white;border:1px solid #d8e2ec;border-radius:7px;height:30px}.audit-pagination button{color:#536b83;background:#fff;border:1px solid #d5e0eb;border-radius:7px;height:31px;padding:0 12px}.audit-pagination b{color:#176fc7}.audit-scope{margin:0;padding:12px 20px;border-top:1px solid #edf1f5;color:#8495a8;font-size:11px;line-height:1.7}.audit-scope span{display:block}.audit-empty{text-align:center;color:#8495a8;padding:30px 15px}.audit-error{padding:12px 20px;color:#ad414a;background:#fff0f1;display:flex;align-items:center;gap:12px;flex-wrap:wrap}.audit-error button{border:1px solid #e2c8cd;border-radius:6px;background:white;color:inherit;padding:4px 10px}.audit-error span{font-size:11px}
@media(max-width:1100px){.audit-toolbar{flex-wrap:wrap;width:100%;margin-left:0}.audit-toolbar>input{flex:1;min-width:190px}}
@media(max-width:760px){.audit-toolbar{flex-direction:column;align-items:stretch;width:100%}.audit-toolbar label input,.audit-toolbar>input,.audit-toolbar select{width:100%;max-width:none;min-height:38px;flex:none}.audit-toolbar>i{display:none}.audit-preset-bar{flex-wrap:wrap;align-items:flex-start}.audit-preset-bar em{width:100%;margin-left:0}.audit-summary-bar,.audit-pagination{flex-direction:column;align-items:flex-start;gap:10px}}
</style>
