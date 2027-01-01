<script setup>
import { ref, computed } from 'vue'

const props = defineProps({
  modelValue: Boolean,
  accounts: { type: Array, default: () => [] },
  loading: Boolean,
  error: { type: String, default: '' },
  currentWxid: { type: String, default: '' },
})
const emit = defineEmits(['select', 'close', 'refresh'])

const selected = ref(null)

function formatTime(ts) {
  if (!ts) return '—'
  try {
    return new Date(Number(ts) * 1000).toLocaleString('zh-CN', { timeZone: 'Asia/Shanghai', hour12: false })
  } catch { return '—' }
}

function choose(account) {
  selected.value = account
}

function confirm() {
  if (selected.value) emit('select', selected.value)
}
</script>

<template>
  <Teleport to="body">
    <div v-if="modelValue" class="wxacct-overlay" @click.self="$emit('close')">
      <div class="wxacct-dialog" role="dialog" aria-modal="true" aria-label="选择微信账号">
        <div class="wxacct-header">
          <span class="wxacct-title">选择微信账号</span>
          <button class="wxacct-close" aria-label="关闭" @click="$emit('close')">×</button>
        </div>
        <div class="wxacct-body">
          <p class="wxacct-hint">检测到多个微信账号，请选择要监听的账号：</p>

          <div v-if="loading" class="wxacct-loading">正在扫描微信账号…</div>
          <div v-else-if="error" class="wxacct-error">{{ error }}</div>
          <div v-else-if="!accounts.length" class="wxacct-empty">未找到微信账号，请先登录微信</div>
          <div v-else class="wxacct-list">
            <button
              v-for="acct in accounts"
              :key="acct.id || acct.wxid"
              class="wxacct-item"
              :class="{ 'wxacct-item--selected': selected?.id === acct.id }"
              @click="choose(acct)"
            >
              <span class="wxacct-avatar">{{ (acct.wxid || acct.label || '?')[0].toUpperCase() }}</span>
              <span class="wxacct-info">
                <b>{{ acct.wxid || acct.label || acct.id }}</b>
                <small v-if="acct.lastActive">最近活跃：{{ formatTime(acct.lastActive) }}</small>
                <small v-else>账号 ID：{{ acct.id }}</small>
              </span>
              <span v-if="currentWxid && (acct.wxid === currentWxid || acct.label === currentWxid || acct.id === currentWxid)" class="wxacct-online">当前登录</span>
              <span v-if="selected?.id === acct.id" class="wxacct-check">✓</span>
            </button>
          </div>
        </div>
        <div class="wxacct-footer">
          <button class="wxacct-btn wxacct-btn-ghost" @click="$emit('refresh')">重新扫描</button>
          <button class="wxacct-btn wxacct-btn-primary" :disabled="!selected" @click="confirm">确认选择</button>
        </div>
      </div>
    </div>
  </Teleport>
</template>

<style scoped>
.wxacct-overlay {
  position: fixed; inset: 0; z-index: 1010;
  background: rgba(0,0,0,.38);
  display: flex; align-items: center; justify-content: center;
}
.wxacct-dialog {
  background: #fff; border-radius: 14px;
  width: 400px; max-width: calc(100vw - 32px);
  box-shadow: 0 20px 60px rgba(0,0,0,.22);
  display: flex; flex-direction: column;
  max-height: 80vh;
}
.wxacct-header {
  display: flex; align-items: center; padding: 18px 20px 14px;
  border-bottom: 1px solid #eef2f8; flex-shrink: 0;
}
.wxacct-title { font-weight: 800; font-size: 16px; flex: 1; }
.wxacct-close {
  width: 28px; height: 28px; border-radius: 50%; border: 0;
  background: #f1f4f9; color: #666; font-size: 16px; cursor: pointer;
  display: flex; align-items: center; justify-content: center;
}
.wxacct-close:hover { background: #e3e8f0; }
.wxacct-body { flex: 1; overflow-y: auto; padding: 16px 20px; }
.wxacct-hint { margin: 0 0 12px; font-size: 13px; color: #5a6a7a; }
.wxacct-loading, .wxacct-empty { text-align: center; color: #aaa; padding: 24px 0; font-size: 14px; }
.wxacct-error { color: #c0392b; font-size: 13px; padding: 10px 0; }
.wxacct-list { display: flex; flex-direction: column; gap: 8px; }
.wxacct-item {
  display: flex; align-items: center; gap: 12px;
  padding: 12px 14px; border-radius: 10px; border: 1.5px solid #e3eaf2;
  background: #fff; cursor: pointer; text-align: left; width: 100%;
  transition: border-color .15s, background .15s;
}
.wxacct-item:hover { border-color: #1d75d5; background: #f4f9ff; }
.wxacct-item--selected { border-color: #1d75d5; background: #edf5ff; }
.wxacct-avatar {
  width: 38px; height: 38px; border-radius: 50%; background: #1d75d5;
  color: #fff; font-weight: 700; font-size: 16px;
  display: flex; align-items: center; justify-content: center; flex-shrink: 0;
}
.wxacct-info { flex: 1; display: flex; flex-direction: column; gap: 2px; }
.wxacct-info b { font-size: 14px; font-weight: 700; color: #1a2535; }
.wxacct-info small { font-size: 12px; color: #7a8898; }
.wxacct-check { font-size: 18px; color: #1d75d5; font-weight: 700; }
.wxacct-online {
  font-size: 11px; font-weight: 700; color: #166534;
  background: #dcfce7; border-radius: 4px; padding: 2px 7px; flex-shrink: 0;
}
.wxacct-footer {
  display: flex; gap: 10px; justify-content: flex-end;
  padding: 14px 20px; border-top: 1px solid #eef2f8; flex-shrink: 0;
}
.wxacct-btn {
  padding: 0 20px; height: 36px; border-radius: 8px; font-size: 14px;
  font-weight: 700; cursor: pointer; border: 1.5px solid transparent;
  transition: .15s;
}
.wxacct-btn-ghost { background: #fff; border-color: #d1dbe8; color: #4b5868; }
.wxacct-btn-ghost:hover { background: #f1f4f9; }
.wxacct-btn-primary { background: #1d75d5; color: #fff; border-color: #1d75d5; }
.wxacct-btn-primary:hover:not(:disabled) { background: #1259ad; }
.wxacct-btn-primary:disabled { opacity: .45; cursor: not-allowed; }
</style>
