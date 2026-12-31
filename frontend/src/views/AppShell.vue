<script setup>
import { computed, nextTick, onMounted, onBeforeUnmount, provide, ref, watch } from 'vue'
import { useRoute, useRouter, RouterView } from 'vue-router'
import { api } from '../api'
import { membershipAccessRedirect } from '../domain/membershipAccess'
import { businessAccessRedirect, canAccessBusiness, firstBusinessPath } from '../domain/businessAccess'
import NumberBall from '../components/NumberBall.vue'
import AccountDialogs from '../components/AccountDialogs.vue'
import AnnouncementHost from '../components/AnnouncementHost.vue'
import DownlineWalletDialog from '../components/DownlineWalletDialog.vue'
import HelpIcon from '../components/HelpIcon.vue'
import AutoSubmitFloatingWindow from '../components/AutoSubmitFloatingWindow.vue'
import '../shell.css'
import '../account-center.css'
import { identity, setAccount } from '../state/account'
import { market, loadIssue, selectLottery, watchIssueEvents } from '../state/market'
import { numberZodiac } from '../domain/numbers'

const route = useRoute()
const router = useRouter()
const expired = computed(() => Boolean(identity.account?.trialExpired))
const refreshing = ref(false)
const accountDialogs = ref(null)
const settingsOpen = ref(false)
const settingsOffset = ref(0)
const settingsAnchor = ref(null), settingsButton = ref(null), settingsPanel = ref(null), walletDialog = ref(null)
const announcements = ref(null)
const toast = ref('')
const displayName = computed(() => identity.account?.displayName || identity.account?.login || identity.account?.username || '账户')
const avatar = computed(() => [...displayName.value][0].toUpperCase())
const titleByPath = {
  '/': '数据中心', '/sales': '大富豪', '/sales/add': '大富豪', '/sales/manager-replenishment/edit': '大富豪',
  '/bet-details': '统计明细', '/issues': '开奖数据', '/download': '下载', '/feedback': '意见反馈',
  '/subscription': '订阅管理', '/devices': '登录设备', '/rewards': '邀请奖励', '/tutorials': '教程中心',
  '/wechat-auto-prototype': '微信工作台', '/wechat-qr': '微信扫码', '/wechat-inbox': '微信收件箱'
}
const title = computed(() => titleByPath[route.path] || '大富豪')
// Subscription, devices, and tutorials retain the source shell's data-center tab selection.
const activePath = computed(() => route.path === '/sales/add' || route.path.includes('manager-replenishment') ? '/sales' : ['/subscription','/devices','/tutorials'].includes(route.path) ? '/' : route.path)
const nav = computed(() => [
  { label: '数据中心', path: '/' }, { label: '业务员', path: '/sales' }, { label: '统计明细', path: '/bet-details' },
  { label: '开奖数据', path: '/issues' }, { label: '收件审核', path: '/wechat-inbox', activeOn: '/wechat-qr' }, { label: '下载', path: '/download' }, { label: '意见反馈', path: '/feedback' }
].filter(item => canAccessBusiness(item.path, identity.account)))
const draw = computed(()=>market.issue?.numbers||[])
function drawZodiac(number) {
  const rows=market.issue?.winningNumbers
  return Array.isArray(rows)?rows.find(row=>Number(row.number)===Number(number))?.zodiac||'':numberZodiac(number,market.issue?.previous?.slice(0,4))
}
const settings = computed(() => [
  { label: '充值', detail: '给直属下级钱包充值', icon: 'wallet', action: 'wallet' },
  { label: '修改密码', detail: '更新账户登录密码', icon: 'key', action: 'password' },
  { label: '入口口令', detail: '设置本账号的专属入口', icon: 'key', action: 'entryCode' },
  { label: '订阅管理', detail: '套餐状态与充值记录', icon: 'diamond', path: '/subscription' },
  { label: '登录设备', detail: '管理有效登录会话', icon: 'screen', path: '/devices' },
  { label: '邀请奖励', detail: '邀请、返利与奖励明细', icon: 'gift', path: '/rewards' },
  { label: '教程中心', detail: '快速熟悉业务流程', icon: 'book', path: '/tutorials' }
].filter(item => !item.path || canAccessBusiness(item.path, identity.account)))
const home = computed(() => firstBusinessPath(identity.account))
function closeSettings(restore = false) { settingsOpen.value = false; settingsOffset.value = 0; if (restore) settingsButton.value?.focus() }
async function fitSettingsMenu() {
  settingsOffset.value = 0
  await nextTick()
  if (!settingsOpen.value || !settingsPanel.value || innerWidth <= 680) return
  const bounds = settingsPanel.value.getBoundingClientRect()
  settingsOffset.value = bounds.left < 10 ? 10 - bounds.left : bounds.right > innerWidth - 10 ? innerWidth - 10 - bounds.right : 0
}
async function toggleSettings(focusFirst = false) {
  settingsOpen.value = focusFirst || !settingsOpen.value
  if (settingsOpen.value) await fitSettingsMenu()
  if (settingsOpen.value && focusFirst) { await nextTick(); settingsPanel.value?.querySelector('[role="menuitem"]')?.focus() }
}
function menuKeys(event) {
  if (event.key === 'Escape') { event.preventDefault(); event.stopPropagation(); closeSettings(true) }
  if (!['ArrowDown','ArrowUp','Home','End'].includes(event.key)) return
  event.preventDefault()
  const items = [...settingsPanel.value.querySelectorAll('[role="menuitem"]')], index = items.indexOf(document.activeElement)
  const next = event.key === 'Home' ? 0 : event.key === 'End' ? items.length-1 : (index+(event.key === 'ArrowDown'?1:-1)+items.length)%items.length
  items[next]?.focus()
}
function outside(event) { if (settingsOpen.value && !settingsAnchor.value?.contains(event.target)) closeSettings() }
function focusOutside(event) { if (settingsOpen.value && !settingsAnchor.value?.contains(event.target)) closeSettings() }
function openWallet(row) { closeSettings(settingsOpen.value); walletDialog.value?.open(row) }
provide('openDownlineWallet', openWallet)
function activateSetting(item) { if (item.action === 'wallet') openWallet(); else if (item.action === 'password') openPassword(); else if (item.action === 'entryCode') { closeSettings(true); accountDialogs.value?.openEntryCode() } else closeSettings() }
function transferred(result) { toast.value = `已向 ${result.childName} 本地演示转账 ¥${result.debit.amount}，不涉及真实资金` }
async function refresh() {
  if (refreshing.value) return
  refreshing.value = true; toast.value = ''
  const account = identity.account
  try {
    const result = await api.get('/api/auth/me')
    if (identity.account !== account) return
    setAccount(result.account)
    const redirect = membershipAccessRedirect(route, result.account) || businessAccessRedirect(route, result.account)
    if (redirect) { await router.replace(redirect); return }
    if (!expired.value) await loadIssue()
    window.dispatchEvent(new Event('dfh:refresh'))
  } catch (error) { toast.value = error.message }
  finally { refreshing.value = false }
}
let stopIssueEvents=()=>{}
onMounted(()=>{if(!expired.value){loadIssue().catch(()=>{});stopIssueEvents=watchIssueEvents()}document.addEventListener('pointerdown',outside);document.addEventListener('focusin',focusOutside);window.addEventListener('resize',fitSettingsMenu)})
onBeforeUnmount(()=>{stopIssueEvents();document.removeEventListener('pointerdown',outside);document.removeEventListener('focusin',focusOutside);window.removeEventListener('resize',fitSettingsMenu)})
watch(()=>route.fullPath,()=>{closeSettings();toast.value=''})
function openPassword() { closeSettings(true); accountDialogs.value?.openPassword() }
function openLogout() { settingsOpen.value = false; accountDialogs.value?.openLogout() }
</script>

<template>
  <div class="app-frame">
    <header v-if="expired" class="expired-membership-header">
      <RouterLink class="expired-membership-logo" to="/rewards"><img src="/logo-icon.png" alt="" /><b>大富豪</b></RouterLink>
      <nav aria-label="到期账号导航"><span class="expired-membership-login" :title="identity.account?.login">{{ identity.account?.login }}</span><RouterLink to="/feedback">意见反馈</RouterLink><RouterLink v-if="route.path==='/feedback'" to="/rewards">奖励钱包</RouterLink><button :disabled="refreshing" @click="refresh">{{ refreshing?'正在刷新…':'刷新缓存' }}</button><button @click="openLogout">退出登录</button></nav>
    </header>
    <header v-else class="topbar business-header" :class="{ 'settings-visible': settingsOpen }">
      <div class="business-header-row">
      <div class="business-header-left">
      <RouterLink class="brand" :to="home" aria-label="大富豪"><img class="brand-logo" src="/logo-icon.png" alt="" /><span class="brand-title">{{ title }}</span></RouterLink>
      <nav class="main-nav" aria-label="主导航">
        <RouterLink v-for="item in nav" :key="item.path" :to="item.path" :class="{ selected: activePath === item.path || activePath === item.activeOn }"><HelpIcon v-if="item.path==='/download'" name="download" />{{ item.label }}</RouterLink>
      </nav>
      </div>
      <div class="top-actions">
        <div class="shell-identity"><span class="account-avatar" aria-hidden="true">{{ avatar }}</span><span class="user-initial" :title="displayName">{{ displayName }}</span></div>
        <div ref="settingsAnchor" class="menu-anchor settings-anchor">
          <button ref="settingsButton" class="button button-light shell-action" aria-label="设置" aria-haspopup="menu" aria-controls="account-settings" :aria-expanded="settingsOpen" @click="toggleSettings()" @keydown.down.prevent="toggleSettings(true)" @keydown.esc.prevent="closeSettings(true)"><HelpIcon name="settings" /><span>设置</span><HelpIcon class="settings-chevron" name="chevron-down" /></button>
          <div v-if="settingsOpen" id="account-settings" ref="settingsPanel" class="account-settings" :style="settingsOffset ? { transform: `translateX(${settingsOffset}px)` } : undefined" role="menu" aria-label="账户设置" @keydown="menuKeys">
            <header><b>账户设置</b><span :title="identity.account?.login">{{ identity.account?.login }}</span></header>
            <div class="settings-list" role="presentation">
            <component :is="item.path?'RouterLink':'button'" v-for="item in settings" :key="item.label" :to="item.path" role="menuitem" class="settings-item" @click="activateSetting(item)"><span class="settings-icon"><HelpIcon :name="item.icon" /></span><span class="settings-copy"><b>{{ item.label }}</b><small>{{ item.detail }}</small></span><HelpIcon class="settings-arrow" name="arrow" /></component>
            </div>
          </div>
        </div>
        <button class="button button-light shell-action" aria-label="刷新" title="刷新当前页面数据" @click="refresh"><HelpIcon name="refresh" /><span>刷新</span></button>
        <button class="button button-light shell-action" aria-label="退出" @click="openLogout"><HelpIcon name="logout" /><span>退出</span></button>
      </div>
      </div>
    </header>
    <section v-if="!expired&&!['/devices', '/subscription', '/feedback', '/tutorials', '/rewards'].includes(route.path)" class="issue-strip">
      <div class="lottery-tabs"><span>彩种</span><button :class="{active:market.lotteryCode==='MACAU'}" @click="selectLottery('MACAU')">澳门</button><button :class="{active:market.lotteryCode==='HONGKONG'}" @click="selectLottery('HONGKONG')">香港</button></div>
      <div class="issue-view"><span class="live-dot"></span><span>当前投注期</span><b>{{ market.loading?'加载中…':market.issue?.current||'—' }}</b><i></i><span :title="`第${market.issue?.previous||'—'}期开奖结果`">开奖号码</span><NumberBall v-for="number in draw" :key="number" :value="number" :zodiac="drawZodiac(number)" /><template v-if="market.issue?.special"><em>＋</em><NumberBall :value="market.issue.special" :zodiac="drawZodiac(market.issue.special)" /></template><span v-if="market.error" role="alert">{{ market.error }}</span></div>
    </section>
    <main class="route-content" :class="{ 'tutorial-route': route.path === '/tutorials', 'feedback-route': route.path === '/feedback', 'account-center-route': ['/subscription','/devices','/rewards'].includes(route.path) }"><RouterView /></main>
    <AnnouncementHost ref="announcements" />
    <div v-if="toast" class="toast-message" role="status">{{ toast }} <button aria-label="关闭提示" @click="toast=''">×</button></div>
    <AccountDialogs :key="identity.account?.id" ref="accountDialogs" @entry-saved="toast='入口口令已更新，下次登录请使用新口令'" />
    <DownlineWalletDialog v-if="!expired" ref="walletDialog" @transferred="transferred" />
    <!-- 全自动采集悬浮窗：有权限且采集中时常驻显示 -->
    <AutoSubmitFloatingWindow v-if="!expired" />
  </div>
</template>
