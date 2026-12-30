<script setup>
import { ref } from 'vue'

const emit = defineEmits(['select', 'close'])
const props = defineProps({ modelValue: Boolean })

const schemes = [
  {
    id: 'wxbot-qr',
    icon: '📱',
    title: '方案1：微信扫码',
    desc: '通过 WxBot 扫码登录微信，自动监听聊天消息并下注',
    available: false,
  },
  {
    id: 'wxbot-inject',
    icon: '🔧',
    title: '方案2',
    desc: null,
    available: false,
  },
  {
    id: 'local-monitor',
    icon: '📂',
    title: '方案3：本机监听',
    desc: '适合桌面客户端，启动后自动监听本机微信消息并提交',
    available: true,
  },
]

function select(scheme) {
  if (!scheme.available) return
  emit('select', scheme.id)
}
</script>

<template>
  <Teleport to="body">
    <div v-if="modelValue" class="wxbot-mode-overlay" @click.self="$emit('close')">
      <div class="wxbot-mode-dialog" role="dialog" aria-modal="true" aria-label="全自动方案选择">
        <div class="wxbot-mode-header">
          <span class="wxbot-mode-icon">🤖</span>
          <span class="wxbot-mode-title">全自动方案选择</span>
          <button class="wxbot-mode-close" aria-label="关闭" @click="$emit('close')">×</button>
        </div>
        <div class="wxbot-mode-list">
          <button
            v-for="scheme in schemes"
            :key="scheme.id"
            class="wxbot-mode-item"
            :class="{ 'wxbot-mode-item--available': scheme.available, 'wxbot-mode-item--disabled': !scheme.available }"
            :disabled="!scheme.available"
            @click="select(scheme)"
          >
            <span class="wxbot-mode-item-icon">{{ scheme.icon }}</span>
            <span class="wxbot-mode-item-body">
              <b>{{ scheme.title }}</b>
              <small v-if="scheme.available && scheme.desc">{{ scheme.desc }}</small>
              <small v-else class="wxbot-mode-item-wip">开发中</small>
            </span>
            <span v-if="scheme.available" class="wxbot-mode-item-arrow">›</span>
          </button>
        </div>
      </div>
    </div>
  </Teleport>
</template>

<style scoped>
.wxbot-mode-overlay {
  position: fixed; inset: 0; z-index: 1000;
  background: rgba(0,0,0,.35);
  display: flex; align-items: center; justify-content: center;
}
.wxbot-mode-dialog {
  background: #fff; border-radius: 14px;
  width: 420px; max-width: calc(100vw - 32px);
  box-shadow: 0 20px 60px rgba(0,0,0,.2);
  overflow: hidden;
}
.wxbot-mode-header {
  display: flex; align-items: center; gap: 8px;
  padding: 18px 20px 14px;
  border-bottom: 1px solid #eef2f8;
}
.wxbot-mode-icon { font-size: 20px; }
.wxbot-mode-title { font-weight: 800; font-size: 16px; flex: 1; }
.wxbot-mode-close {
  width: 28px; height: 28px; border-radius: 50%; border: 0;
  background: #f1f4f9; color: #666; font-size: 16px; cursor: pointer;
  display: flex; align-items: center; justify-content: center;
}
.wxbot-mode-close:hover { background: #e3e8f0; }
.wxbot-mode-list { padding: 10px 12px 14px; display: flex; flex-direction: column; gap: 8px; }
.wxbot-mode-item {
  display: flex; align-items: center; gap: 14px;
  padding: 14px 16px; border-radius: 10px; border: 1px solid #e3eaf2;
  background: #fff; text-align: left; width: 100%;
  transition: border-color .15s, background .15s;
}
.wxbot-mode-item--available { cursor: pointer; }
.wxbot-mode-item--available:hover { border-color: #1d75d5; background: #f4f9ff; }
.wxbot-mode-item--disabled { cursor: not-allowed; opacity: .58; }
.wxbot-mode-item-icon { font-size: 26px; flex-shrink: 0; }
.wxbot-mode-item-body { flex: 1; display: flex; flex-direction: column; gap: 3px; }
.wxbot-mode-item-body b { font-size: 14px; font-weight: 700; color: #1a2535; }
.wxbot-mode-item-body small { font-size: 12px; color: #6b7a8d; }
.wxbot-mode-item-wip { color: #aaa !important; font-style: italic; }
.wxbot-mode-item-arrow { font-size: 20px; color: #1d75d5; font-weight: 300; }
</style>
