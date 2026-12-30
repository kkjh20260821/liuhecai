<!-- 全自动提交悬浮窗：监听状态下全局常驻，可拖拽、可最小化 -->
<script setup>
import { ref, computed, onMounted, onBeforeUnmount, watch } from 'vue'
import { identity } from '../state/account'
import { wechatSync } from '../state/wechatSync'

const STORAGE_KEY = 'wxbot-float-pos'

// 显示条件：有 WECHAT_AUTOMATION 权限且采集中
const hasPermission = computed(() => identity.account?.permissions?.includes('WECHAT_AUTOMATION'))
const phase = computed(() => wechatSync.value.phase)
const visible = computed(() => hasPermission.value && ['syncing', 'paused', 'retrying'].includes(phase.value))

// 最小化
const minimized = ref(false)
function toggleMinimize() { minimized.value = !minimized.value }

// 统计快照
const delivered = computed(() => wechatSync.value.delivered || 0)
const pending = computed(() => wechatSync.value.deliveryPending || 0)
const failed = computed(() => wechatSync.value.deliveryFailed || 0)
const wxid = computed(() => wechatSync.value.wxid || '')
const phaseLabel = computed(() => ({
  syncing: '采集中', paused: '已暂停', retrying: '重连中'
})[phase.value] || '')

// ——— 拖拽 ———
const floatEl = ref(null)
const pos = ref({ x: 16, y: 80 })

function loadPos() {
  try {
    const saved = localStorage.getItem(STORAGE_KEY)
    if (saved) {
      const { x, y } = JSON.parse(saved)
      pos.value = { x: clampX(x), y: clampY(y) }
    } else {
      pos.value = { x: window.innerWidth - 220, y: 80 }
    }
  } catch { pos.value = { x: window.innerWidth - 220, y: 80 } }
}

function clampX(x) { return Math.max(0, Math.min(x, window.innerWidth - 196)) }
function clampY(y) { return Math.max(0, Math.min(y, window.innerHeight - 56)) }

function savePos() {
  try { localStorage.setItem(STORAGE_KEY, JSON.stringify(pos.value)) } catch {}
}

let dragging = false, startX = 0, startY = 0, startPosX = 0, startPosY = 0

function onPointerDown(e) {
  if (e.button !== 0) return
  e.preventDefault()
  dragging = true
  startX = e.clientX; startY = e.clientY
  startPosX = pos.value.x; startPosY = pos.value.y
  window.addEventListener('pointermove', onPointerMove)
  window.addEventListener('pointerup', onPointerUp)
}

function onPointerMove(e) {
  if (!dragging) return
  pos.value = { x: clampX(startPosX + e.clientX - startX), y: clampY(startPosY + e.clientY - startY) }
}

function onPointerUp() {
  dragging = false
  savePos()
  window.removeEventListener('pointermove', onPointerMove)
  window.removeEventListener('pointerup', onPointerUp)
}

function onWindowResize() {
  pos.value = { x: clampX(pos.value.x), y: clampY(pos.value.y) }
}

onMounted(() => { loadPos(); window.addEventListener('resize', onWindowResize) })
onBeforeUnmount(() => {
  window.removeEventListener('resize', onWindowResize)
  window.removeEventListener('pointermove', onPointerMove)
  window.removeEventListener('pointerup', onPointerUp)
})
</script>

<template>
  <Teleport to="body">
    <div
      v-if="visible"
      ref="floatEl"
      class="wxfloat"
      :class="{ 'wxfloat--mini': minimized }"
      :style="{ left: pos.x + 'px', top: pos.y + 'px' }"
    >
      <!-- 拖拽把手 / 标题行 -->
      <div class="wxfloat-header" @pointerdown="onPointerDown">
        <span class="wxfloat-dot" :class="'wxfloat-dot--' + phase"></span>
        <span class="wxfloat-title">全自动 · {{ phaseLabel }}</span>
        <button class="wxfloat-toggle" :aria-label="minimized ? '展开' : '最小化'" @pointerdown.stop @click="toggleMinimize">
          {{ minimized ? '▲' : '▼' }}
        </button>
      </div>

      <!-- 展开内容 -->
      <div v-if="!minimized" class="wxfloat-body">
        <div v-if="wxid" class="wxfloat-wxid">{{ wxid }}</div>
        <div class="wxfloat-stats">
          <div class="wxfloat-stat">
            <span class="wxfloat-stat-val">{{ delivered }}</span>
            <span class="wxfloat-stat-label">已投递</span>
          </div>
          <div class="wxfloat-stat">
            <span class="wxfloat-stat-val wxfloat-stat-pending">{{ pending }}</span>
            <span class="wxfloat-stat-label">待提交</span>
          </div>
          <div class="wxfloat-stat">
            <span class="wxfloat-stat-val" :class="failed > 0 ? 'wxfloat-stat-fail' : ''">{{ failed }}</span>
            <span class="wxfloat-stat-label">待核对</span>
          </div>
        </div>
        <div v-if="wechatSync.error" class="wxfloat-error" :title="wechatSync.error">
          {{ wechatSync.error.slice(0, 60) }}{{ wechatSync.error.length > 60 ? '…' : '' }}
        </div>
      </div>
    </div>
  </Teleport>
</template>

<style scoped>
.wxfloat {
  position: fixed; z-index: 900;
  width: 192px;
  background: #fff;
  border-radius: 12px;
  box-shadow: 0 8px 32px rgba(25,61,98,.18);
  border: 1px solid #dce5ef;
  user-select: none;
  overflow: hidden;
  transition: box-shadow .2s;
}
.wxfloat:hover { box-shadow: 0 12px 40px rgba(25,61,98,.26); }
.wxfloat--mini { width: 160px; }

.wxfloat-header {
  display: flex; align-items: center; gap: 7px;
  padding: 9px 12px 8px;
  cursor: grab; background: #f4f7fb; border-bottom: 1px solid #eef2f8;
}
.wxfloat-header:active { cursor: grabbing; }
.wxfloat-dot {
  width: 7px; height: 7px; border-radius: 50%; background: #aaa; flex-shrink: 0;
}
.wxfloat-dot--syncing { background: #22c55e; animation: wxpf 1.4s infinite; }
.wxfloat-dot--paused { background: #f59e0b; }
.wxfloat-dot--retrying { background: #f59e0b; animation: wxpf 1s infinite; }
@keyframes wxpf { 0%,100%{opacity:1}50%{opacity:.35} }
.wxfloat-title { flex: 1; font-size: 12px; font-weight: 700; color: #354152; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.wxfloat-toggle {
  width: 20px; height: 20px; border: 0; background: transparent;
  cursor: pointer; color: #7a8898; font-size: 10px; padding: 0;
  display: flex; align-items: center; justify-content: center;
  flex-shrink: 0;
}
.wxfloat-toggle:hover { color: #1d75d5; }

.wxfloat-body { padding: 10px 12px; display: flex; flex-direction: column; gap: 8px; }
.wxfloat-wxid { font-size: 11px; color: #7a8898; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.wxfloat-stats { display: flex; justify-content: space-between; }
.wxfloat-stat { display: flex; flex-direction: column; align-items: center; gap: 2px; }
.wxfloat-stat-val { font-size: 18px; font-weight: 800; color: #1a2535; line-height: 1; }
.wxfloat-stat-pending { color: #f59e0b; }
.wxfloat-stat-fail { color: #ef4444; }
.wxfloat-stat-label { font-size: 11px; color: #7a8898; }
.wxfloat-error { font-size: 11px; color: #c0392b; border-top: 1px solid #fcc; padding-top: 7px; }
</style>
