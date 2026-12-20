<script setup>
import { nextTick, onBeforeUnmount, ref, watch } from 'vue'
import { dismissWorkspaceEntryNotice, workspaceEntryNotice } from '../state/wechatWorkspaceEntry'

const confirm = ref(null)
let trigger = null, overflow = '', locked = false
function restore() {
  if (!locked) return
  document.body.style.overflow = overflow
  locked = false
  if (trigger?.isConnected) trigger.focus?.()
}
watch(workspaceEntryNotice, async notice => {
  if (!notice) { restore(); return }
  if (!locked) { trigger = document.activeElement; overflow = document.body.style.overflow; document.body.style.overflow = 'hidden'; locked = true }
  await nextTick()
  if (workspaceEntryNotice.value) confirm.value?.focus()
}, { immediate: true })
function keyboard(event) {
  if (event.key === 'Escape') { event.preventDefault(); dismissWorkspaceEntryNotice() }
  if (event.key === 'Tab') {
    const controls=[...event.currentTarget.querySelectorAll('button')],index=controls.indexOf(document.activeElement)
    event.preventDefault();controls[(index+(event.shiftKey?-1:1)+controls.length)%controls.length]?.focus()
  }
}
function retry() { const action=workspaceEntryNotice.value?.action;dismissWorkspaceEntryNotice();action?.run() }
onBeforeUnmount(restore)
</script>

<template>
  <Teleport to="body">
    <div v-if="workspaceEntryNotice" class="modal-backdrop workspace-entry-backdrop" @keydown="keyboard">
      <section class="dialog notice-dialog workspace-entry-notice" role="alertdialog" aria-modal="true" aria-labelledby="workspace-entry-title" aria-describedby="workspace-entry-message">
        <header><h2 id="workspace-entry-title">{{ workspaceEntryNotice.title }}</h2></header>
        <p id="workspace-entry-message">{{ workspaceEntryNotice.message }}</p>
        <footer><button v-if="workspaceEntryNotice.action" class="button button-primary" @click="retry">{{ workspaceEntryNotice.action.label }}</button><button ref="confirm" class="button" :class="{'button-primary':!workspaceEntryNotice.action}" @click="dismissWorkspaceEntryNotice">确定</button></footer>
      </section>
    </div>
  </Teleport>
</template>

<style scoped>
.workspace-entry-backdrop{z-index:3000}.workspace-entry-notice{width:min(440px,calc(100vw - 32px));max-height:calc(100dvh - 32px);overflow:auto}.workspace-entry-notice h2{margin:0;font-size:18px}.workspace-entry-notice p{margin:18px 0;line-height:1.7;overflow-wrap:anywhere}.workspace-entry-notice footer{display:flex;justify-content:flex-end}
</style>
