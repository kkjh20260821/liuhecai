import { shallowRef } from 'vue'

export const workspaceEntryNotice = shallowRef(null)

export function showWorkspaceEntryNotice(message, title = '全自动工作台', action = null) {
  workspaceEntryNotice.value = { title, message, action }
}

export function dismissWorkspaceEntryNotice() {
  workspaceEntryNotice.value = null
}
