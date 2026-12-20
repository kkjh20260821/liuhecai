<script setup>
import {computed,ref} from 'vue'
import {resourceDuration,resourceClock} from '../domain/adminResources'
const props=defineProps({data:Object,area:{type:String,default:'all'}})
const errorsOnly=ref(true)
const routes=computed(()=>Object.entries(props.data?.requests.currentMinuteDetails||{}).map(([key,row])=>({key,...row})).sort((a,b)=>b.serverErrors-a.serverErrors||(b.averageMs??0)-(a.averageMs??0)))
const filtered=computed(()=>props.area==='requests' && errorsOnly.value?routes.value.filter(row=>row.serverErrors>0):routes.value)
</script>
<template>
 <template v-if="data"><template v-if="area!=='database'"><p class="time">接口统计：{{resourceClock(data.requests.generatedAt)}} 所在分钟已完成请求；不代表历史选中时刻。</p><label v-if="area==='requests'" class="route-filter"><input v-model="errorsOnly" type="checkbox">只看5xx接口 <span>显示 {{filtered.length}} / {{routes.length}} 个接口</span></label><div v-if="filtered.length" class="table-wrap"><table><thead><tr><th>分类 | 域名 | 接口</th><th>请求</th><th>5xx</th><th>平均耗时</th></tr></thead><tbody><tr v-for="row in filtered" :key="row.key"><td>{{row.key}}</td><td>{{row.requests}}</td><td>{{row.serverErrors}}</td><td>{{resourceDuration(row.averageMs)}}</td></tr></tbody></table></div><p v-else class="load-state">{{area==='requests' && errorsOnly?'当前分钟没有捕获到5xx接口；不代表触发窗口没有错误。':'本分钟暂无接口记录。'}}</p></template><template v-if="area!=='requests'"><p class="time">数据库现场 {{resourceClock(data.database.sampledAt)}} · {{data.database.note}}</p><p v-if="data.database.truncated" class="load-error">仅显示前20个会话，列表不完整。</p><div v-if="data.database.available && data.database.rows.length" class="table-wrap"><table><thead><tr><th>PID</th><th>状态</th><th>等待类型 / 事件</th><th>查询 / 事务时长</th></tr></thead><tbody><tr v-for="row in data.database.rows" :key="row.pid"><td>{{row.pid}}</td><td>{{row.state}}</td><td>{{row.waitType||'—'}} / {{row.waitEvent||'—'}}</td><td>{{resourceDuration(row.queryMs)}} / {{resourceDuration(row.transactionMs)}}</td></tr></tbody></table></div><p v-else class="load-state">{{data.database.available?'权限可见范围内暂无活动查询，不代表此前没有拥堵。':'数据库现场暂不可用，不能据此判断没有连接等待。'}}</p></template></template>
</template>
