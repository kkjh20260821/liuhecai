import { shallowRef, watch } from 'vue'
import { identity } from './account'
export const wechatBridge = window.dafuhaoClient?.wechat
const empty = () => ({ phase:'idle',service:{state:'unknown'},qr:null,wxid:'',messages:[],delivered:0,deliveryPending:0,deliveryFailed:0,errors:[],lastSync:0,configurationError:'',error:'',errorCode:'',diagnostics:null,bindingView:null })
export const wechatSync = shallowRef(empty())
const owner = () => !identity.account?.trialExpired && identity.account?.permissions?.includes('WECHAT_AUTOMATION') ? String(identity.account.id) : null
function accept(view) {
  if (view && (!view.accountId || view.accountId === owner())) wechatSync.value = view
}
async function invoke(action, payload) {
  if (!wechatBridge) return
  const previous = owner()
  try {
    const result = await wechatBridge[action](payload)
    if (previous === owner()) accept(result)
  } catch (error) {
    if (previous === owner()) wechatSync.value = { ...wechatSync.value, phase:'error', error:error.message, errorCode: error.code || wechatSync.value.errorCode || '', diagnostics: wechatSync.value.diagnostics }
  }
}
export const wechatFlow = { refresh:()=>invoke('status'), start:payload=>invoke('start', payload), stop:()=>invoke('stop'), pause:()=>invoke('pause'), resume:()=>invoke('resume') }
if (wechatBridge) {
  wechatBridge.onEvent(accept)
  watch(owner, async (account,previous) => {
    wechatSync.value = empty()
    if (previous) await wechatFlow.stop()
    if (account) await wechatFlow.refresh()
  }, {flush:'sync',immediate:true})
  // 3.0.83: Binding view changes for decrypt channel
  if (typeof wechatBridge.onLocalBindingViewChanged === 'function') {
    wechatBridge.onLocalBindingViewChanged((view) => {
      wechatSync.value = { ...wechatSync.value, bindingView: view }
    })
  }
}
