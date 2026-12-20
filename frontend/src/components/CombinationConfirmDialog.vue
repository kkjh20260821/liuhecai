<script setup>
import {nextTick,onMounted,onBeforeUnmount,ref} from 'vue'
const props=defineProps({snapshot:{type:Object,required:true},busy:Boolean,message:String})
const emit=defineEmits(['close','submit'])
const dialog=ref(null),closeButton=ref(null)
let trigger,overflow
function close(){if(!props.busy)emit('close')}
function keys(event){
 if(event.key==='Escape'){event.preventDefault();close();return}
 if(event.key!=='Tab')return
 const buttons=[...dialog.value.querySelectorAll('button:not(:disabled)')]
 if(!buttons.length){event.preventDefault();dialog.value.focus();return}
 if(event.shiftKey&&document.activeElement===buttons[0]){event.preventDefault();buttons.at(-1).focus()}
 else if(!event.shiftKey&&document.activeElement===buttons.at(-1)){event.preventDefault();buttons[0].focus()}
}
onMounted(async()=>{trigger=document.activeElement;overflow=document.body.style.overflow;document.body.style.overflow='hidden';await nextTick();closeButton.value?.focus()})
onBeforeUnmount(()=>{document.body.style.overflow=overflow;if(trigger?.isConnected)trigger.focus()})
const display=values=>values.map(value=>/^\d+$/.test(value)?value.padStart(2,'0'):value).join('、')
</script>
<template>
 <Teleport to="body"><div class="tema-order-modal-mask" @click.self="close" @keydown="keys"><section ref="dialog" class="tema-order-modal combination-preview-modal confirm-dialog" role="dialog" aria-modal="true" aria-labelledby="combination-confirm-title" tabindex="-1">
  <header><h3 id="combination-confirm-title">确认组合下注</h3><button ref="closeButton" :disabled="busy" @click="close">关闭</button></header>
  <div class="combination-preview-summary"><span>玩法<b>{{snapshot.play}}</b></span><span>模式<b>{{snapshot.mode==='drag'?'拖头':'普通'}}</b></span><span>单注<b>{{Number(snapshot.payload.unitAmount).toFixed(2)}}</b></span><span>注数<b>{{snapshot.count}}</b></span><span>总额<strong>{{snapshot.total.toFixed(2)}}</strong></span></div>
  <div v-if="snapshot.mode==='drag'" class="combination-preview-source"><b>胆码：</b>{{display(snapshot.preview.heads)}}　<b>拖码：</b>{{display(snapshot.preview.tails)}}</div>
  <div class="combination-preview-list"><div v-for="(row,index) in snapshot.preview.rows" :key="row.selections.join('-')"><em>#{{index+1}}</em><span>{{row.label}}</span><b>{{row.oddsLabel}}</b></div><p v-if="snapshot.count>100">其余 {{snapshot.count-100}} 注将在提交时由后端完整生成</p></div>
  <p v-if="message" role="status">{{message}}</p>
  <footer><button :disabled="busy" @click="close">返回修改</button><button class="primary" :disabled="busy" @click="emit('submit')">{{busy?'提交中...':`确认下注 ${snapshot.total.toFixed(2)} 元`}}</button></footer>
 </section></div></Teleport>
</template>
<style scoped>
.tema-order-modal-mask{z-index:3400;background:#0008;place-items:center;display:grid;position:fixed;inset:0;overscroll-behavior:contain;padding:16px;overflow-y:auto}.tema-order-modal{box-sizing:content-box;background:#fff;border-radius:8px;width:780px;max-width:calc(100vw - 64px);padding:16px;box-shadow:0 12px 32px #0000002e;overscroll-behavior:contain;max-height:calc(100dvh - 64px);overflow:auto}.tema-order-modal header{justify-content:space-between;align-items:center;height:32px;display:flex}.tema-order-modal h3{color:#303133;margin:0;font-size:18px;font-weight:500}.tema-order-modal header button{color:#606266;background:none;border:0}.tema-order-modal footer{justify-content:flex-end;gap:12px;margin-top:16px;display:flex}.tema-order-modal footer button{color:#606266;background:#fff;border:1px solid #dcdfe6;border-radius:4px;height:32px;padding:0 16px}.tema-order-modal footer .primary{color:#fff;background:#409eff;border-color:#409eff}.tema-order-modal button:disabled{opacity:.55;cursor:not-allowed}.combination-preview-summary{grid-template-columns:repeat(5,minmax(0,1fr));gap:10px;margin:16px 0 12px;display:grid}.combination-preview-summary span{color:#606266;background:#f5f7fa;border-radius:6px;padding:10px 12px;font-size:13px}.combination-preview-summary b{color:#303133;margin-top:4px;font-size:15px;display:block}.combination-preview-summary strong{color:#e65100;margin-top:4px;font-size:16px;display:block}.combination-preview-source{color:#606266;background:#f0f7ff;border:1px solid #d9ecff;border-radius:6px;margin-bottom:12px;padding:10px 12px;font-size:13px}.combination-preview-list{border:1px solid #ebeef5;border-radius:6px;max-height:360px;overflow:auto}.combination-preview-list>div{border-bottom:1px solid #ebeef5;grid-template-columns:52px minmax(0,1fr) 120px;align-items:center;min-height:38px;padding:6px 12px;font-size:13px;display:grid}.combination-preview-list>div:last-of-type{border-bottom:0}.combination-preview-list em{color:#909399;font-style:normal}.combination-preview-list span{color:#303133;letter-spacing:.5px;font-weight:600;overflow-wrap:anywhere}.combination-preview-list b{color:#409eff;text-align:right;font-size:12px}.combination-preview-list p{color:#909399;text-align:center;background:#fafafa;margin:0;padding:10px 12px;font-size:12px}.tema-order-modal>p{font-size:13px;color:#c0392b}.tema-order-modal :focus-visible{outline:2px solid #409eff;outline-offset:2px}@media(max-width:560px){.combination-preview-summary{grid-template-columns:repeat(2,minmax(0,1fr))}.combination-preview-list>div{grid-template-columns:32px minmax(0,1fr) 94px;padding:6px 8px}}
</style>
