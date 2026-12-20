<script setup>
import {nextTick,onMounted,onBeforeUnmount,ref} from 'vue'
const emit=defineEmits(['cancel','accept'])
const dialog=ref(null),cancelButton=ref(null)
let trigger,overflow,locked=false
function keys(event){
 if(event.key==='Escape'){event.preventDefault();event.stopPropagation();emit('cancel');return}
 if(event.key!=='Tab')return
 const buttons=[...dialog.value.querySelectorAll('button')]
 if(event.shiftKey&&document.activeElement===buttons[0]){event.preventDefault();buttons.at(-1).focus()}
 else if(!event.shiftKey&&document.activeElement===buttons.at(-1)){event.preventDefault();buttons[0].focus()}
}
onMounted(async()=>{trigger=document.activeElement;overflow=document.body.style.overflow;locked=overflow!=='hidden';if(locked)document.body.style.overflow='hidden';await nextTick();cancelButton.value?.focus()})
onBeforeUnmount(()=>{if(locked)document.body.style.overflow=overflow;if(trigger?.isConnected)trigger.focus()})
</script>
<template><Teleport to="body"><div class="hong-kong-closed-mask" @click.self="emit('cancel')" @keydown="keys"><section ref="dialog" class="hong-kong-closed-dialog" role="alertdialog" aria-modal="true" aria-labelledby="hong-kong-closed-title"><header class="hong-kong-closed-header"><div class="hong-kong-closed-icon" aria-hidden="true">!</div><div><h3 id="hong-kong-closed-title">香港今日休市</h3><span>录入前提醒</span></div><button class="hong-kong-closed-close" aria-label="关闭提示" @click="emit('cancel')">×</button></header><div class="hong-kong-closed-body"><p>今日香港休市，当前原文包含香港单据。</p><small>休市期间仍可以继续录入，系统会按当前规则保存。</small></div><div class="hong-kong-closed-actions"><button ref="cancelButton" class="hong-kong-closed-cancel" @click="emit('cancel')">取消</button><button class="hong-kong-closed-confirm" @click="emit('accept')">继续录入</button></div></section></div></Teleport></template>
<style scoped>
.hong-kong-closed-mask{position:fixed;inset:0;z-index:4500;display:grid;place-items:center;background:#0008;padding:16px}.hong-kong-closed-dialog{background:#fff;border:1px solid #e8edf3;border-radius:16px;width:min(448px,calc(100vw - 32px));min-height:0;max-height:calc(100dvh - 32px);padding:0;overflow:auto;box-shadow:0 24px 70px #1f2b3d33}.hong-kong-closed-header{border:0;align-items:center;gap:12px;padding:22px 24px 16px;display:flex}.hong-kong-closed-header h3{color:#1f2937;letter-spacing:.01em;margin:0;font-size:19px;font-weight:750}.hong-kong-closed-header span{color:#98a2b3;margin-top:4px;font-size:12px;display:block}.hong-kong-closed-icon{color:#b86b08;background:#fff4d6;border-radius:12px;place-items:center;width:38px;height:38px;font-size:22px;font-weight:800;display:grid;flex:none}.hong-kong-closed-close{color:#98a2b3;cursor:pointer;background:none;border:0;border-radius:8px;width:30px;height:30px;margin-left:auto;padding:0;font-size:23px;line-height:1}.hong-kong-closed-body{border-top:1px solid #f0f2f5;margin:0 24px;padding:16px 0 20px}.hong-kong-closed-body p{color:#344054;margin:0;font-size:14px;line-height:1.7}.hong-kong-closed-body small{color:#98a2b3;margin-top:8px;font-size:12px;line-height:1.6;display:block}.hong-kong-closed-actions{background:#fafbfc;justify-content:flex-end;gap:10px;margin:0;padding:16px 24px 20px;display:flex}.hong-kong-closed-actions button{cursor:pointer;border-radius:9px;justify-content:center;align-items:center;min-width:92px;height:38px;padding:0 17px;font-size:14px;font-weight:650;display:inline-flex}.hong-kong-closed-cancel{color:#475467;background:#fff;border:1px solid #d9e0e8}.hong-kong-closed-confirm{color:#fff;background:#ef666d;border:1px solid #ef666d;box-shadow:0 5px 12px #ef666d33}.hong-kong-closed-dialog :focus-visible{outline:2px solid #ef666d;outline-offset:2px}
</style>
