import { reactive, ref, watch } from 'vue'
import { api } from '../api'
import { identity } from './account'
import { normalizeSalespeople } from '../domain/salesDirectory'

export const salesDirectory = reactive({ owner: '', items: [], loading: false, loaded: false, error: '' })
export const selectedSalesperson = ref('manager')
const storageKey = owner => `dfh:salesperson:v1:${encodeURIComponent(owner)}`
let generation = 0, pending = null, controller = null
function remembered(owner) {
  try { return localStorage.getItem(storageKey(owner)) || 'manager' } catch (_) { return 'manager' }
}
function remember() {
  if (!salesDirectory.owner) return
  try { localStorage.setItem(storageKey(salesDirectory.owner), selectedSalesperson.value) } catch (_) {}
}
watch(() => String(identity.account?.id || ''), owner => {
  generation++; controller?.abort(); controller = null; pending = null
  Object.assign(salesDirectory, { owner, items: [], loaded: false, loading: false, error: '' })
  selectedSalesperson.value = owner ? remembered(owner) : 'manager'
}, { immediate: true, flush: 'sync' })
export function selectSalesperson(id) {
  const value = String(id)
  if (!salesDirectory.items.some(person => String(person.id) === value)) return false
  selectedSalesperson.value = value; remember(); return true
}
function reconcile() {
  if (!salesDirectory.items.some(person => String(person.id) === selectedSalesperson.value)) {
    selectedSalesperson.value = 'manager'; remember()
  }
}
export function removeFromSalesDirectory(id, owner) {
  if (owner !== salesDirectory.owner) return
  salesDirectory.items = salesDirectory.items.filter(person => String(person.id) !== String(id))
  reconcile()
}
export function loadSalespeople({ force = false } = {}) {
  if (!salesDirectory.owner) return Promise.resolve(false)
  if (!force && pending) return pending
  if (!force && salesDirectory.loaded) return Promise.resolve(true)
  const own = ++generation, owner = salesDirectory.owner
  controller?.abort(); controller = new AbortController()
  const signal = controller.signal, timeout = setTimeout(() => controller?.signal === signal && controller.abort(), 15000)
  salesDirectory.loading = true; salesDirectory.error = ''
  pending = (async () => {
    try {
      const data = await api.get('/api/salespersons', { signal })
      if (own !== generation || owner !== salesDirectory.owner) return false
      salesDirectory.items = normalizeSalespeople(data, { includeManager: true }); salesDirectory.loaded = true; reconcile()
      return true
    } catch (error) {
      if (own === generation) salesDirectory.error = error.name === 'AbortError' ? '业务员列表读取超时，请重试' : error.message
      return false
    } finally {
      clearTimeout(timeout)
      if (own === generation) { salesDirectory.loading = false; pending = null }
    }
  })()
  return pending
}
if (typeof window !== 'undefined') window.addEventListener('storage', event => {
  if (event.key === storageKey(salesDirectory.owner) && event.newValue) selectSalesperson(event.newValue)
})
