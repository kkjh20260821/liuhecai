<script setup>
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { api } from '../api'
import { salesDirectory, selectedSalesperson, loadSalespeople, selectSalesperson, removeFromSalesDirectory } from '../state/salespeople'
import '../sales-sidebar.css'
import {useSalesSettlements} from '../state/useSalesSettlements'

const route = useRoute(), router = useRouter()
const settlements=useSalesSettlements()
const search = ref(''), menuPerson = ref(null), menuElement = ref(null), menuStyle = ref({}), notice = ref('')
const deletePerson = ref(null), deleting = ref(false), deleteError = ref(''), deleteDialog = ref(null)
const filtered = computed(() => {
  const query = search.value.trim().toLocaleLowerCase()
  return salesDirectory.items.filter(person => `${person.name} ${person.shortName || ''}`.toLocaleLowerCase().includes(query))
})
let menuAnchor = null, restoreAnchor = null, disposed = false, noticeTimer
const retainedQuery = () => Object.fromEntries(['preview', 'mobile'].filter(key => route.query[key] === '1').map(key => [key, '1']))
const editTarget = person => person.id === 'manager'
  ? { path: '/sales/manager-replenishment/edit', query: retainedQuery() }
  : { path: '/sales/add', query: { ...retainedQuery(), edit: person.id } }
function say(message) { notice.value = message; clearTimeout(noticeTimer); noticeTimer = setTimeout(() => notice.value = '', 3500) }
async function choose(person) {
  closeMenu()
  if (!selectSalesperson(person.id)) return
  if (route.path !== '/sales') await router.push({ path: '/sales', query: retainedQuery() })
  else {
    if (typeof route.query.salesperson === 'string') await router.replace({ path: '/sales', query: retainedQuery() })
    say(`已切换到业务员：${person.name}`)
  }
}
function closeMenu(restore = false) { menuPerson.value = null; if (restore === true) menuAnchor?.focus() }
async function toggleMenu(person, event, focusFirst = false) {
  if (menuPerson.value?.id === person.id && !focusFirst) { closeMenu(); return }
  menuAnchor = event.currentTarget; const rect = menuAnchor.getBoundingClientRect()
  const height = person.id === 'manager' ? 48 : 84
  menuStyle.value = { left: `${Math.max(8, Math.min(window.innerWidth - 148, rect.right - 140))}px`, top: `${rect.bottom + height + 8 > window.innerHeight ? Math.max(8, rect.top - height) : rect.bottom + 4}px` }
  menuPerson.value = person
  if (focusFirst) { await nextTick(); menuElement.value?.querySelector('[role="menuitem"]')?.focus() }
}
function menuKeys(event) {
  if (event.key === 'Escape') { event.preventDefault(); closeMenu(true); return }
  if (!['ArrowDown', 'ArrowUp', 'Home', 'End'].includes(event.key)) return
  event.preventDefault()
  const items = [...menuElement.value.querySelectorAll('[role="menuitem"]')], index = items.indexOf(document.activeElement)
  const next = event.key === 'Home' ? 0 : event.key === 'End' ? items.length - 1 : (index + (event.key === 'ArrowDown' ? 1 : -1) + items.length) % items.length
  items[next]?.focus()
}
function outside(event) {
  if (menuPerson.value && !menuAnchor?.contains(event.target) && !menuElement.value?.contains(event.target)) closeMenu()
}
async function edit(person) { closeMenu(); await router.push(editTarget(person)) }
async function confirmDelete(person) {
  if (person.id === 'manager') return
  restoreAnchor = menuAnchor; closeMenu(); deleteError.value = ''
  deletePerson.value = { ...person, owner: salesDirectory.owner }
  await nextTick(); deleteDialog.value?.querySelector('[data-cancel]')?.focus()
}
function cancelDelete() {
  if (deleting.value) return
  deletePerson.value = null; deleteError.value = ''; restoreAnchor?.focus()
}
function modalKeys(event) {
  if (event.key === 'Escape') { event.preventDefault(); cancelDelete() }
  if (event.key !== 'Tab') return
  const items = [...deleteDialog.value.querySelectorAll('button:not(:disabled)')]
  if (!items.length) { event.preventDefault(); return }
  if (event.shiftKey && document.activeElement === items[0]) { event.preventDefault(); items.at(-1).focus() }
  else if (!event.shiftKey && document.activeElement === items.at(-1)) { event.preventDefault(); items[0].focus() }
}
async function remove() {
  if (!deletePerson.value || deleting.value) return
  const target = { ...deletePerson.value }
  deleting.value = true; deleteError.value = ''
  try {
    try { await api.delete(`/api/salespersons/${encodeURIComponent(target.id)}`) }
    catch (error) {
      let absent = error.status === 404
      if (!error.status || error.status >= 500) {
        try { await api.get(`/api/salespersons/${encodeURIComponent(target.id)}`) }
        catch (check) { absent = check.status === 404 }
      }
      if (!absent) throw error
    }
    if (disposed || target.owner !== salesDirectory.owner) return
    removeFromSalesDirectory(target.id, target.owner); deletePerson.value = null
    say(`已删除业务员：${target.name}，历史业务数据继续保留。`)
    await loadSalespeople({ force: true })
    if (route.path === '/sales/add' && route.query.edit === target.id) await router.push({ path: '/sales', query: retainedQuery() })
  } catch (error) {
    if (!disposed && target.owner === salesDirectory.owner) deleteError.value = !error.status || error.status >= 500 ? '删除结果尚未确认，请重试；历史订单不会因此重复删除。' : error.message
  } finally { if (!disposed) deleting.value = false }
}
const refresh = () => loadSalespeople({ force: true })
watch(() => route.fullPath, () => { closeMenu(); search.value = '' })
watch(() => salesDirectory.owner, () => { closeMenu(); deletePerson.value = null; notice.value = ''; loadSalespeople() })
onMounted(() => {
  loadSalespeople(); document.addEventListener('pointerdown', outside); document.addEventListener('focusin', outside)
  window.addEventListener('resize', closeMenu); window.addEventListener('scroll', closeMenu, true)
  window.addEventListener('dfh:refresh', refresh); window.addEventListener('focus', refresh)
})
onUnmounted(() => {
  disposed = true; clearTimeout(noticeTimer)
  document.removeEventListener('pointerdown', outside); document.removeEventListener('focusin', outside)
  window.removeEventListener('resize', closeMenu); window.removeEventListener('scroll', closeMenu, true)
  window.removeEventListener('dfh:refresh', refresh); window.removeEventListener('focus', refresh)
})
</script>

<template>
  <aside class="sales-sidebar shared-sales-sidebar" aria-label="业务员侧栏">
    <RouterLink class="shared-add-sales" :to="{path:'/sales/add',query:retainedQuery()}"><b aria-hidden="true">＋</b> 添加业务员 <span>{{ salesDirectory.items.filter(person=>person.id!=='manager').length }} 位</span></RouterLink>
    <div class="shared-sales-search"><input v-model="search" aria-label="搜索业务员" placeholder="⌕　搜索业务员…" /></div>
    <header class="shared-sidebar-title"><b>业务员列表</b><small>{{ filtered.length }} / {{ salesDirectory.items.length }}</small></header>
    <p v-if="salesDirectory.error" role="alert" class="shared-sidebar-error">{{ salesDirectory.error }} <button @click="refresh">重试</button></p>
    <div class="shared-sales-list" aria-label="业务员列表，可上下滚动" tabindex="0">
      <article v-for="person in filtered" :key="person.id" class="salesperson" :class="{selected:selectedSalesperson===person.id,manager:person.id==='manager'}" :data-person-id="person.id" @click="choose(person)">
        <button class="salesperson-select" :aria-current="selectedSalesperson===person.id?'true':undefined" :aria-label="`进入${person.name}的快捷解析`">
          <span class="shared-sales-avatar">{{ (person.shortName||person.name).slice(0,2) }}</span>
          <span class="shared-person-copy"><b>{{ person.name }}</b><em v-if="person.id==='manager'">补</em><small class="sidebar-settlement" :class="settlements.tone(person)" :title="settlements.title(person)">{{settlements.label(person)}}</small></span>
        </button>
        <button class="salesperson-more" :aria-label="`打开${person.name}操作`" :title="`${person.name}更多操作`" aria-haspopup="menu" :aria-expanded="menuPerson?.id===person.id" aria-controls="sales-person-menu" @click.stop="toggleMenu(person,$event)" @keydown.down.prevent.stop="toggleMenu(person,$event,true)">⋯</button>
      </article>
      <p v-if="!filtered.length" class="shared-sales-empty" role="status">{{ salesDirectory.loading?'正在读取业务员…':search?'暂无匹配业务员':'暂无业务员' }}</p>
    </div>
    <p v-if="notice" role="status" class="shared-sidebar-notice">{{ notice }}</p>
    <Teleport to="body">
      <div v-if="menuPerson" id="sales-person-menu" ref="menuElement" class="shared-person-menu" role="menu" :aria-label="`${menuPerson.name}操作`" :style="menuStyle" @keydown="menuKeys">
        <button role="menuitem" @click="edit(menuPerson)"><span aria-hidden="true">✎</span> 修改资料</button>
        <button v-if="menuPerson.id!=='manager'" role="menuitem" class="delete" @click="confirmDelete(menuPerson)"><span aria-hidden="true">×</span> 删除业务员</button>
      </div>
      <div v-if="deletePerson" class="shared-sales-delete-mask" @click.self="cancelDelete">
        <section ref="deleteDialog" class="shared-sales-delete" role="alertdialog" aria-modal="true" aria-labelledby="sales-delete-title" aria-describedby="sales-delete-copy" @keydown="modalKeys">
          <header><h3 id="sales-delete-title">删除确认</h3><button :disabled="deleting" aria-label="关闭" @click="cancelDelete">×</button></header>
          <p id="sales-delete-copy">确定要删除业务员“{{ deletePerson.name }}”吗？删除后将从列表和后续录单中隐藏，历史业务数据会继续保留。</p>
          <p v-if="deleteError" class="form-error" role="alert">{{ deleteError }}</p>
          <footer><button class="button button-light" data-cancel :disabled="deleting" @click="cancelDelete">取消</button><button class="button button-danger" :disabled="deleting" @click="remove">{{ deleting?'删除中…':'确定删除' }}</button></footer>
        </section>
      </div>
    </Teleport>
  </aside>
</template>
