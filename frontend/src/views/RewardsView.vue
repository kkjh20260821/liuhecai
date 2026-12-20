<script setup>
import { createRequestId } from '../domain/requestId'
import { computed, inject, nextTick, onMounted, onUnmounted, reactive, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { api } from '../api'
import { streamRetryDelay } from '../domain/streamRetry'
import { identity, setAccount } from '../state/account'
import { accountDateTime, accountMoney, accountNumber } from '../domain/accountDisplay'
import { organizationRows, validateRewardsResponse, membershipLabel, invitationPlan, normalizeRewardEntry, rewardSnapshot, rewardPage, rewardWallet, rewardTitle, rewardExplanation, rewardCalculation, canEditRebate, validateRebateIncrease, invitationSnapshot, invitationPage } from '../domain/rewards'
import InviteOrderHistory from '../components/InviteOrderHistory.vue'
import MembershipRenewalDialog from '../components/MembershipRenewalDialog.vue'
import '../rewards.css'
const route=useRoute(),router=useRouter(),tab=computed(()=>['rebates','rewards'].includes(route.query.tab)?route.query.tab:'invite')
const expired=computed(()=>Boolean(identity.account?.trialExpired))
const data=ref(null),org=ref(null),rewardsData=ref(null),draft=ref(null),draftError=ref(''),message=ref(''),error=ref(''),busy=ref(false),claiming=ref(false),loading=ref(false),pending=ref(null)
const membershipSummary=ref(null),subscriptionPayments=ref([])
const ledgerWallet=ref(null),walletError=ref(''),walletLoading=ref(false)
const ledgerDetail=ref(null),ledgerDetailError=ref(''),ledgerDetailLoading=ref(false),ledgerOpen=ref(false),dialog=ref(null),ledgerDialog=ref(null)
const ledgerOrder=computed(()=>ledgerDetail.value?rewardCalculation(ledgerDetail.value):null)
const rateDrafts=reactive({}),rateBases=new Map(),rateSaving=reactive({}),rateError=ref(''),rateMessage=ref('')
const expandedOrderId=ref(null),ordersRefreshKey=ref(0)
const renewalAccount=ref(null)
const purchaseRefreshPending=ref(false)
const lastPurchaseReceipt=ref(null)
const invitePage=ref(1),ledgerPage=ref(1),status=ref('all'),keyword=ref(''),appliedKeyword=ref(''),now=ref(Date.now()),form=reactive({name:'',password:'',confirmPassword:'',rewardRate:0,planCode:'TRIAL'})
const page=computed({get:()=>tab.value==='rewards'?(rewardsData.value?.page||ledgerPage.value):(data.value?.page||invitePage.value),set:value=>{if(tab.value==='rewards')ledgerPage.value=value;else invitePage.value=value}})
const shownQuery=ref({status:'all',keyword:''})
const shownStatus=computed(()=>loading.value?status.value:shownQuery.value.status)
const tabs=computed(()=>expired.value?[['invite','续费'],['rewards','奖励明细']]:[['invite','邀请注册'],['rebates','返利管理'],['rewards','奖励明细']]),summary=computed(()=>data.value?.summary||{}),registrationPlans=computed(()=>Array.isArray(summary.value.registrationPlans)?summary.value.registrationPlans:[])
const ready=computed(()=>draft.value&&Date.parse(draft.value.expiresAt)>now.value),eligible=computed(()=>!expired.value&&summary.value.canCreateTrialAccount&&summary.value.remainingInviteCount>0),paidEligible=computed(()=>!expired.value&&summary.value.paidRegistrationAvailable===true&&registrationPlans.value.length>0),canRegister=computed(()=>eligible.value||paidEligible.value),selectedRegistrationPlan=computed(()=>form.planCode==='TRIAL'?null:registrationPlans.value.find(plan=>plan.planCode===form.planCode)||null),registrationReward=computed(()=>selectedRegistrationPlan.value?Math.round(Number(selectedRegistrationPlan.value.price)*100*Math.max(0,Number(summary.value.availableRate||0)-Number(form.rewardRate||0))/10000)/100:0)
const activeData=computed(()=>tab.value==='invite'?data.value:tab.value==='rebates'?org.value:rewardsData.value),orgRows=computed(()=>org.value?organizationRows(org.value):[])
const openTransfer=inject('openDownlineWallet'),dialogTitle=computed(()=>({register:'确认邀请注册',delete:'删除试用账号',remark:'编辑备注'}[pending.value?.kind]))
let disposed=false,epoch=0,trigger=null,detailTrigger=null,prefetchSequence=0
const tabReadRevision={rewards:0,rebates:0}
const requests=new Map(),timer=setInterval(()=>now.value=Date.now(),1000)
function begin(slot){requests.get(slot)?.abort.abort();const request={abort:new AbortController(),owner:identity.account?.id,epoch};request.timeout=setTimeout(()=>request.abort.abort(),15000);requests.set(slot,request);return request}
function current(slot,r){return !disposed&&r.owner===identity.account?.id&&r.epoch===epoch&&requests.get(slot)===r}
function finish(slot,r){clearTimeout(r.timeout);if(requests.get(slot)===r)requests.delete(slot)}
function abortRequests(){for(const r of requests.values()){r.abort.abort();clearTimeout(r.timeout)}requests.clear()}
function failureMessage(e,write=false){return e.name==='AbortError'?(write?'请求超时，结果尚未确认；请使用原确认内容重试':'读取超时，请重试'):e.message}
async function prefetchRewardTabs(owner, requestEpoch) {
  // The published rewards page warms all three read-only tabs on entry. Keep
  // the warm-up best-effort so a slow secondary tab cannot replace the active
  // invitation snapshot or surface a false empty state.
  const sequence = ++prefetchSequence
  const revisions = { rewards: tabReadRevision.rewards, rebates: tabReadRevision.rebates }
  const pendingRead = begin('prefetch'), options = { signal: pendingRead.abort.signal, cache: 'no-store' }
  const targets = [
    api.get('/api/invites/plans', options),
    api.get('/api/invites/rewards', options),
    ...(expired.value ? [] : [api.get('/api/invites/rebates', options)])
  ]
  const requests = await Promise.allSettled(targets)
  const valid = current('prefetch', pendingRead) && !pendingRead.abort.signal.aborted
  finish('prefetch', pendingRead)
  if (!valid || disposed || owner !== identity.account?.id || requestEpoch !== epoch || sequence !== prefetchSequence) return
  const [plans, rewards] = requests
  const rebates = requests[2]
  if (plans.status === 'fulfilled' && plans.value && typeof plans.value === 'object') {
    const current = data.value?.summary
    const catalog = Array.isArray(plans.value) ? plans.value : Array.isArray(plans.value?.plans) ? plans.value.plans : null
    if (current && catalog) {
      const registrationPlans = catalog.filter(plan => plan && typeof plan.planCode === 'string' && plan.planCode !== 'TRIAL' && plan.active === true)
      data.value = { ...data.value, summary: { ...current, registrationPlans } }
    }
  }
  if (rewards.status === 'fulfilled' && revisions.rewards === tabReadRevision.rewards) {
    try { rewardsData.value = rewardSnapshot(rewards.value, ledgerPage.value, ledgerWallet.value??rewardsData.value?.walletAmount) } catch (_) { /* active tab validates again */ }
  }
  if (rebates?.status === 'fulfilled' && revisions.rebates === tabReadRevision.rebates) {
    try { applyOrganization(rebates.value) } catch (_) { /* active tab validates again */ }
  }
}
async function claim(){
  if(busy.value||claiming.value||!canRegister.value||!identity.account?.id)return
  const r=begin('draft');claiming.value=true;draftError.value=''
  try{const result=await api.post('/api/invites/account-drafts',{}, {signal:r.abort.signal});if(!current('draft',r))return
    if(!result||typeof result.draftId!=='string'||typeof result.account!=='string'||!Number.isFinite(Date.parse(result.expiresAt)))throw new Error('登录账号领取信息不完整，请重新领取')
    draft.value=result
  }catch(e){if(current('draft',r))draftError.value=failureMessage(e)}finally{if(current('draft',r))claiming.value=false;finish('draft',r)}
}
async function readRewardWallet(){
  const r=begin('wallet');walletLoading.value=true
  try{
    const result=await api.get('/api/invites?page=1',{signal:r.abort.signal,cache:'no-store'})
    if(!current('wallet',r))return
    ledgerWallet.value=rewardWallet(result);walletError.value=''
    if(rewardsData.value)rewardsData.value={...rewardsData.value,walletAmount:ledgerWallet.value}
  }catch(failure){if(current('wallet',r))walletError.value=failureMessage(failure)}
  finally{if(current('wallet',r))walletLoading.value=false;finish('wallet',r)}
}
async function load(resetOrganizationDrafts=false){
  if(!identity.account?.id||disposed)return
  const r=begin('list'),target=tab.value;loading.value=true
  if(target==='rewards')tabReadRevision.rewards++
  if(target==='rebates')tabReadRevision.rebates++
  // A background refresh must not erase an ambiguous write result while its
  // confirmation dialog is still open; the same request is intentionally
  // retained for an idempotent retry.
  if(!pending.value&&!busy.value)error.value=''
  streamDirty=false
  try{
    const path=target==='rebates'?'/api/invites/rebates':target==='rewards'?'/api/invites/rewards':'/api/invites'
    let result
    if(target==='rewards'){
      if(expired.value)void readRewardWallet()
      const entries=await api.get(path,{signal:r.abort.signal,cache:'no-store'})
      if(!current('list',r))return
      result=rewardSnapshot(entries,ledgerPage.value,ledgerWallet.value??rewardsData.value?.walletAmount)
    }else{
      const raw=await api.get(path,{signal:r.abort.signal,cache:'no-store'});if(!current('list',r))return
      result=target==='invite'?invitationSnapshot(raw,invitationQuery(),r.owner):validateRewardsResponse(target,raw)
    }
    if(target==='rebates'){applyOrganization(result,resetOrganizationDrafts===true);if(resetOrganizationDrafts===true){rateError.value='';rateMessage.value=''}}
    else if(target==='rewards'){rewardsData.value=result;ledgerPage.value=result.page}
    else{applyInvitationView(result)
      ordersRefreshKey.value++
      if((form.planCode!=='TRIAL'&&!registrationPlans.value.some(plan=>plan.planCode===form.planCode))||(form.planCode==='TRIAL'&&!eligible.value&&registrationPlans.value.length))form.planCode=eligible.value?'TRIAL':(registrationPlans.value[0]?.planCode||'TRIAL')
      if(!draft.value&&!draftError.value&&canRegister.value)void claim()}
    if (target === 'invite') void prefetchRewardTabs(identity.account.id, epoch)
  }catch(e){if(current('list',r))error.value=failureMessage(e)}finally{const valid=current('list',r);if(valid)loading.value=false;finish('list',r);if(valid&&streamDirty&&!document.hidden)void load()}
}
function choose(value){router.replace({path:'/rewards',query:{...route.query,tab:value==='invite'?undefined:value}})}
function invitationQuery(){return{page:invitePage.value,status:status.value,keyword:appliedKeyword.value}}
function applyInvitationView(result){
  data.value=result;shownQuery.value=result.query;invitePage.value=result.page
  if(expandedOrderId.value&&!result.allItems.some(row=>row.id===expandedOrderId.value&&canReadOrders(row,result.self.id)))expandedOrderId.value=null
  if(renewalAccount.value&&!result.allItems.some(row=>row.id===renewalAccount.value.id&&canPreviewRenewal(row,result.self.id)))renewalAccount.value=null
}
function showInvitationQuery(){if(data.value)applyInvitationView(invitationPage(data.value,invitationQuery()))}
function turnInvitationPage(delta){if(!data.value)return;invitePage.value=Math.max(1,data.value.page+delta);showInvitationQuery()}
function filter(value){status.value=value;invitePage.value=1;showInvitationQuery()}
function search(){appliedKeyword.value=keyword.value.trim();invitePage.value=1;showInvitationQuery();load()}
function refreshList(){keyword.value='';appliedKeyword.value='';invitePage.value=1;showInvitationQuery();load()}
function canReadOrders(row,owner=data.value?.self?.id){return row.id!==owner&&row.parentId===owner&&row.status!=='DELETED'}
function orderPanelId(id){return 'invite-orders-'+encodeURIComponent(id)}
function toggleOrders(row){if(canReadOrders(row))expandedOrderId.value=expandedOrderId.value===row.id?null:row.id}
function canPreviewRenewal(row,owner=data.value?.self?.id){return row.status!=='DELETED'&&(row.id===owner||(!expired.value&&row.parentId===owner))}
function openRenewal(row){if(canPreviewRenewal(row))renewalAccount.value={...row}}
async function renewalPurchased(receipt){
  lastPurchaseReceipt.value=receipt
  message.value=`购买成功，订单 ${receipt.orderNo} 已记账；正在刷新账号、会员和奖励数据。`
  window.dispatchEvent(new Event('dfh:membership-purchased'))
  try{
    const owner=identity.account?.id
    const [auth,membership,payments,invites,rewards,rebates]=await Promise.all([
      api.get('/api/auth/me'),api.get('/api/account/membership'),api.get('/api/account/payments'),
      api.get('/api/invites',{cache:'no-store'}),api.get('/api/invites/rewards',{cache:'no-store'}),api.get('/api/invites/rebates')
    ])
    if(!owner||identity.account?.id!==owner)return
    if(auth?.account?.id!==owner||!membership||typeof membership!=='object'||!Array.isArray(payments)||!rebates||typeof rebates!=='object')throw new Error('会员或充值记录响应不完整')
    const inviteRows=invitationSnapshot(invites,invitationQuery(),owner);const rewardRows=rewardSnapshot(rewards,ledgerPage.value,rewardWallet(invites));organizationRows(rebates)
    setAccount(auth.account);membershipSummary.value=membership;subscriptionPayments.value=payments;applyInvitationView(inviteRows);rewardsData.value=rewardRows;ledgerWallet.value=rewardRows.walletAmount;walletError.value='';applyOrganization(rebates,true);ledgerPage.value=rewardRows.page
    ordersRefreshKey.value++;purchaseRefreshPending.value=false
    message.value=`购买成功，订单 ${receipt.orderNo} 已入账；账号、会员和奖励数据已刷新。`
    error.value=''
  }catch(failure){
    if(identity.account?.id){purchaseRefreshPending.value=true;error.value=`购买已成功，但页面刷新失败（${failure?.message||'数据读取失败'}）；请重新读取，无需再次付款。`}
  }
}
function retryRead(){if(purchaseRefreshPending.value&&lastPurchaseReceipt.value)return renewalPurchased(lastPurchaseReceipt.value);return load()}
async function focusDialog(target){await nextTick();target.value?.querySelector('input,textarea,button:not(:disabled)')?.focus()}
function restoreFocus(element){nextTick(()=>{if(!disposed&&element?.isConnected)element.focus()})}
function applyOrganization(result,resetDrafts=false){
  validateRewardsResponse('rebates',result)
  const ids=new Set(result.items.map(row=>row.id))
  for(const id of rateBases.keys())if(!ids.has(id)){rateBases.delete(id);delete rateDrafts[id]}
  for(const row of result.items){
    const base=rateBases.get(row.id)
    if(resetDrafts||!base||base.revision!==row.revision||Number(base.rewardRate)!==Number(row.rewardRate))rateDrafts[row.id]=String(row.rewardRate)
    rateBases.set(row.id,{revision:row.revision,rewardRate:row.rewardRate})
  }
  org.value=result
}
function canSaveRebate(row){
  if(rateSaving[row.id])return false
  try{validateRebateIncrease(org.value,row,rateDrafts[row.id]);return true}catch{return false}
}
async function saveRebate(row){
  if(rateSaving[row.id])return
  let rate
  try{rate=validateRebateIncrease(org.value,row,rateDrafts[row.id])}catch(failure){rateError.value=failure.message;return}
  const r=begin('rate:'+row.id);rateSaving[row.id]=true;rateError.value='';rateMessage.value='';let committed=false
  try{
    const result=await api.put('/api/invites/rebates/'+encodeURIComponent(row.id),{revision:row.revision,rewardRate:rate},{signal:r.abort.signal})
    if(!current('rate:'+row.id,r))return
    if(!result||result.id!==row.id||!Number.isInteger(result.revision)||result.revision<=row.revision||Number(result.rewardRate)!==rate)throw new Error('保存回执不完整，结果尚未确认；请刷新组织结构核对')
    committed=true
    const existing=org.value.items.find(item=>item.id===row.id)
    if(existing&&result.revision>=existing.revision)applyOrganization({...org.value,items:org.value.items.map(item=>item.id===row.id?result:item)},true)
    const refreshed=await api.get('/api/invites/rebates',{signal:r.abort.signal,cache:'no-store'})
    if(!current('rate:'+row.id,r))return
    applyOrganization(refreshed,true);rateMessage.value=row.login+' 的返利比例已保存'
  }catch(failure){if(current('rate:'+row.id,r))rateError.value=(committed?'比例已保存，但组织刷新失败；请刷新组织结构。':'')+failureMessage(failure,true)}
  finally{if(current('rate:'+row.id,r))rateSaving[row.id]=false;finish('rate:'+row.id,r)}
}
function prepare(){
  if(!canRegister.value)return
  error.value='';draftError.value='';message.value='';if(!ready.value){draftError.value='登录账号领取已过期，请重新领取';return}
  const size=new TextEncoder().encode(form.password).length;if(size<8||size>72){error.value='密码须为 8–72 字节';return}
  if(form.password!==form.confirmPassword){error.value='两次密码不一致';return}
  if(form.planCode==='TRIAL'&&!eligible.value){error.value='当前没有可用试用名额，请选择正式套餐';return}
  const plan=selectedRegistrationPlan.value
  if(form.planCode!=='TRIAL'&&(!paidEligible.value||!plan)){error.value='正式套餐目录暂不可用，请重新读取';return}
  if(plan&&Number(summary.value.walletAmount||0)<Number(plan.price)){error.value='奖励钱包余额不足，未扣款';return}
  const request={draftId:draft.value.draftId,name:form.name,password:form.password,confirmPassword:form.confirmPassword,rewardRate:form.rewardRate,planCode:form.planCode}
  if(plan){request.catalogVersion=summary.value.catalogVersion;request.planRevision=plan.revision;request.requestId='reg_'+createRequestId().replaceAll('-','').slice(0,24)}
  trigger=document.activeElement;pending.value={kind:'register',account:draft.value.account,request,plan:plan?{...plan}:null,rewardEstimate:registrationReward.value};focusDialog(dialog)
}
async function confirm(){
  if(busy.value||!pending.value)return
  const r=begin('write'),a=pending.value,options={signal:r.abort.signal};busy.value=true;error.value=''
  try{
    let text
    if(a.kind==='register'){const result=await api.post('/api/invites',a.request,options);if(!result||typeof result.id!=='string'||result.account!==a.account)throw new Error('注册响应不完整，结果尚未确认；请使用原确认内容重试');text='账号 '+result.account+' 已创建，可使用设置的密码登录'}
    else if(a.kind==='delete'){const result=await api.delete('/api/invites/'+a.row.id,{...options,body:JSON.stringify({revision:a.row.revision})});if(result?.id!==a.row.id)throw new Error('删除结果尚未确认，请刷新账号列表核对');text='试用账号已删除，名额已恢复'}
    else{const result=await api.put('/api/invites/'+a.row.id+'/remark',{revision:a.row.revision,remark:a.value},options);if(result?.id!==a.row.id)throw new Error('保存结果尚未确认，请刷新账号列表核对');text='账号资料已保存'}
    if(!current('write',r))return
    message.value=text;if(a.kind==='register'){form.name='';form.password='';form.confirmPassword='';form.planCode=eligible.value?'TRIAL':(registrationPlans.value[0]?.planCode||'TRIAL');draft.value=null}
    pending.value=null;busy.value=false;restoreFocus(trigger);await load()
  }catch(e){if(!current('write',r))return;error.value=failureMessage(e,true);if(['INVITE_ACCOUNT_DRAFT_EXPIRED','INVITE_ACCOUNT_DRAFT_NOT_FOUND'].includes(e.payload?.code)){draft.value=null;draftError.value=e.payload.code==='INVITE_ACCOUNT_DRAFT_EXPIRED'?'登录账号领取已过期，请重新领取后再次确认注册':e.message;pending.value=null;restoreFocus(trigger)}}
  finally{if(current('write',r))busy.value=false;finish('write',r)}
}
function edit(kind,row){trigger=document.activeElement;error.value='';pending.value={kind,row,value:row.remark||''};focusDialog(dialog)}
function cancel(){if(!busy.value){pending.value=null;error.value='';restoreFocus(trigger)}}
function dialogKeys(event,element,close){
  if(event.key==='Escape'){event.preventDefault();close();return}if(event.key!=='Tab')return
  const elements=[...element.querySelectorAll('button:not(:disabled),input:not(:disabled),textarea:not(:disabled),[tabindex="0"]')]
  if(!elements.length){event.preventDefault();element.focus();return}
  if(event.shiftKey&&(document.activeElement===elements[0]||document.activeElement===element)){event.preventDefault();elements.at(-1).focus()}
  else if(!event.shiftKey&&document.activeElement===elements.at(-1)){event.preventDefault();elements[0].focus()}
}
function ledgerType(row){return rewardTitle(row)}
function ledgerSign(row){return row.direction||(['SUBSCRIPTION_PURCHASE','RENEWAL_PAYMENT','DOWNLINE_TRANSFER_OUT','ADMIN_DEBIT'].includes(row.type)?'−':'+')}
function turnLedgerPage(delta){if(!rewardsData.value||loading.value)return;rewardsData.value=rewardPage(rewardsData.value,rewardsData.value.page+delta);ledgerPage.value=rewardsData.value.page}
async function openLedgerDetail(row){
  detailTrigger=document.activeElement;const r=begin('detail');ledgerOpen.value=true;ledgerDetail.value=null;ledgerDetailError.value='';ledgerDetailLoading.value=true;focusDialog(ledgerDialog)
  try{const result=await api.get('/api/invites/rewards/'+encodeURIComponent(row.id),{signal:r.abort.signal});if(!current('detail',r))return
    const normalized=normalizeRewardEntry(result);if(normalized.id!==row.id)throw new Error('流水明细格式不完整，请关闭后重试');ledgerDetail.value=normalized
  }catch(e){if(current('detail',r))ledgerDetailError.value=failureMessage(e)}finally{if(current('detail',r))ledgerDetailLoading.value=false;finish('detail',r)}
}
function closeLedgerDetail(restore=true){const r=requests.get('detail');if(r){r.abort.abort();finish('detail',r)}ledgerOpen.value=false;ledgerDetail.value=null;ledgerDetailError.value='';ledgerDetailLoading.value=false;if(restore)restoreFocus(detailTrigger)}
const streamNotice=ref('')
let streamAbort=null,streamRetry=null,streamRun=0,streamDirty=false,streamFailures=0,lastEventId='',streamTerminal=false
function stopRewardStream(){streamRun++;streamAbort?.abort();streamAbort=null;clearTimeout(streamRetry);streamRetry=null}
function queueRefresh(){if(document.hidden||loading.value||busy.value)streamDirty=true;else load()}
function onVisible(){if(!document.hidden&&streamDirty)load()}
async function startRewardStream(){
  stopRewardStream();if(disposed||!identity.account?.id)return
  streamTerminal=false
  const run=streamRun,owner=identity.account.id,controller=new AbortController();streamAbort=controller
  let watchdog=null,authExpired=false
  const alive=()=>!disposed&&run===streamRun&&owner===identity.account?.id
  const beat=()=>{clearTimeout(watchdog);watchdog=setTimeout(()=>controller.abort(),65000)}
  try{
    beat();const response=await fetch((import.meta.env.VITE_API_BASE||'')+'/api/invites/rewards/events',{credentials:'include',cache:'no-store',signal:controller.signal,headers:{Accept:'text/event-stream'}})
    if(response.status===401||response.status===403){authExpired=true;throw new Error('会话已失效')}
    if(!response.ok||!response.body||!response.headers.get('content-type')?.includes('text/event-stream'))throw new Error('通知连接失败')
    const reader=response.body.getReader(),decoder=new TextDecoder();let buffer='',eventName='',eventId=''
    while(alive()&&!controller.signal.aborted){
      const chunk=await reader.read();if(chunk.done)break;beat()
      if(!alive())break
      streamFailures=0;streamNotice.value='';buffer+=decoder.decode(chunk.value,{stream:true});if(buffer.length>8192)throw new Error('通知内容过大')
      let index
      while((index=buffer.indexOf('\n'))>=0){
        const line=buffer.slice(0,index).replace(/\r$/,'');buffer=buffer.slice(index+1)
        if(line.startsWith('event:'))eventName=line.slice(6).trim()
        else if(line.startsWith('id:'))eventId=line.slice(3).trim()
        else if(line===''){
          if(eventName==='auth-expired'){authExpired=true;controller.abort();break}
          if(alive()&&['ready','wallet-changed'].includes(eventName)&&(eventName==='ready'||!eventId||eventId!==lastEventId)){lastEventId=eventId;queueRefresh()}
          eventName='';eventId=''
        }
      }
    }
  }catch{}finally{
    clearTimeout(watchdog);controller.abort();if(streamAbort===controller)streamAbort=null
    if(alive()){streamTerminal=authExpired;streamNotice.value=authExpired?'登录状态已失效，请重新登录。':'实时通知暂不可用，已有记录已保留。';if(!authExpired)scheduleRewardRetry(Math.min(30000,1000*2**Math.min(streamFailures++,5)))}
  }
}
function scheduleRewardRetry(base=1000){
 if(disposed||streamTerminal||streamAbort||!identity.account?.id)return
 clearTimeout(streamRetry);streamRetry=setTimeout(startRewardStream,streamRetryDelay(base))
}
function rewardOnline(){scheduleRewardRetry()}
function resetPage(ownerChanged=false){
  epoch++;abortRequests();stopRewardStream();closeLedgerDetail(false);data.value=null;org.value=null;rewardsData.value=null;draft.value=null;pending.value=null
  ledgerWallet.value=null;walletError.value='';walletLoading.value=false;rateBases.clear();for(const key of Object.keys(rateDrafts))delete rateDrafts[key];for(const key of Object.keys(rateSaving))delete rateSaving[key];rateError.value='';rateMessage.value=''
  expandedOrderId.value=null;ordersRefreshKey.value=0
  if(ownerChanged){renewalAccount.value=null;purchaseRefreshPending.value=false;lastPurchaseReceipt.value=null;membershipSummary.value=null;subscriptionPayments.value=[]}
  form.name='';form.password='';form.confirmPassword='';form.rewardRate=0;message.value='';error.value='';draftError.value='';busy.value=false;claiming.value=false;loading.value=false
  invitePage.value=1;ledgerPage.value=1;keyword.value='';appliedKeyword.value='';status.value='all';shownQuery.value={status:'all',keyword:''};streamNotice.value='';streamDirty=false;streamFailures=0;lastEventId=''
}
watch(()=>[identity.account?.id,expired.value],([id,isExpired],[oldId,wasExpired]=[])=>{if(id!==oldId||isExpired!==wasExpired){resetPage(id!==oldId);load();startRewardStream()}},{immediate:true,flush:'sync'})
watch(tab,()=>{epoch++;abortRequests();closeLedgerDetail(false);expandedOrderId.value=null;renewalAccount.value=null;pending.value=null;busy.value=false;claiming.value=false;message.value='';error.value='';walletError.value='';walletLoading.value=false;rateError.value='';rateMessage.value='';for(const key of Object.keys(rateSaving))delete rateSaving[key];load()})
onMounted(()=>{window.addEventListener('dfh:refresh',load);window.addEventListener('online',rewardOnline);document.addEventListener('visibilitychange',onVisible)})
onUnmounted(()=>{disposed=true;epoch++;abortRequests();stopRewardStream();clearInterval(timer);form.password='';form.confirmPassword='';window.removeEventListener('dfh:refresh',load);window.removeEventListener('online',rewardOnline);document.removeEventListener('visibilitychange',onVisible)})
</script>

<template>
<section class="rewards-page" :class="{'wallet-only':expired}">
  <header class="rewards-hero"><div><small>{{ expired?'WALLET ACCESS':'PARTNER PROGRAM' }}</small><h1>{{ expired?'奖励钱包':'邀请奖励' }}</h1><p>{{ expired?'当前会员已到期，业务功能已暂停。钱包余额和历史流水仍可查看。本人可使用奖励钱包锁价并续费，直属代付不可用。':'邀请新的代理注册，试用期间无需付费；对方完成付费后，奖励将持续进入你的奖励钱包。' }}</p></div><span class="rewards-gift" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6"><rect x="4" y="8" width="16" height="12" rx="2"/><path d="M12 8v12M4 12h16M12 8C5 9 5 2 8 3c2 0 4 5 4 5Zm0 0c7 1 7-6 4-5-2 0-4 5-4 5Z"/></svg></span></header>
  <nav class="rewards-tabs" aria-label="邀请奖励模块"><button v-for="[key,label] in tabs" :key="key" :class="{active:tab===key}" :aria-pressed="tab===key" :disabled="busy" @click="choose(key)">{{ label }}</button></nav>
  <p v-if="message" class="inline-notice" role="status">{{ message }}</p>
  <p v-if="error&&!pending" class="rewards-error" role="alert">{{ error }}<template v-if="activeData">，已有记录已保留。</template><button :disabled="loading" @click="retryRead">{{purchaseRefreshPending?'重新读取':'重试'}}</button></p>
  <p v-if="tab==='rewards'&&walletError" class="rewards-error wallet-read-error" role="alert">{{ walletError }}<template v-if="ledgerWallet!==null">，保留上次成功读取的余额。</template><button :disabled="walletLoading" @click="readRewardWallet">重试</button></p>
  <p v-if="streamNotice" class="reward-connection-notice">{{ streamNotice }}</p>
  <p v-if="loading&&!activeData" class="panel rewards-empty" role="status">正在准备邀请与套餐信息…</p>
  <template v-if="tab==='invite'&&data">
    <div class="reward-metrics"><article class="panel"><span>已邀请代理</span><strong>{{ summary.invitedCount }}</strong></article><article class="panel"><span>试用中</span><strong>{{ summary.trialCount }}</strong></article><article class="panel reward-wallet"><span>奖励钱包</span><strong>可用 {{ accountMoney(summary.walletAmount) }}</strong><button @click="choose('rewards')">查看奖励明细 →</button></article></div>
    <div class="rewards-columns">
      <section v-if="expired" class="panel reward-form self-renew-guide"><header><div><h2>账号已到期</h2><p>使用奖励钱包完成本地续费</p></div><span>!</span></header><div><i aria-hidden="true">↻</i><strong>选择套餐并锁定价格</strong><p>在本人账号行点击“续费”。锁价后可核对最终金额、返利和有效期，再确认从奖励钱包扣款。</p></div></section>
      <form v-else class="panel reward-form" @submit.prevent="prepare"><header><div><h2>邀请注册</h2><p>账号自动分配，填写名称和密码</p></div><span>01</span></header>
        <div v-if="eligible" class="trial-capacity"><b>还可以创建 {{ summary.remainingInviteCount }} 个试用代理</b><small>当前已占用 {{ summary.usedInviteCount }} / {{ summary.inviteLimit }} 个试用名额，删除后立即恢复</small></div><p v-else-if="paidEligible" class="inline-notice">当前层级不可创建试用代理，可选择正式套餐并使用奖励钱包开通。</p><p v-else class="inline-notice">当前账号暂无可用注册方式。</p>
        <label>登录账号<input :value="ready?draft.account:''" readonly placeholder="系统自动分配登录账号" name="invite_account_subject" /></label><small>系统自动分配，无需填写，可选中复制完整账号</small><p v-if="draft&&!ready" class="inline-notice" role="status">登录账号领取已过期，请重新领取后再次确认注册</p><p v-if="draftError" class="inline-notice" role="status">{{ draftError }}</p><button v-if="!ready&&canRegister" type="button" class="text-btn" :disabled="busy||claiming" @click="claim">{{ claiming?'正在领取…':'重新领取账号' }}</button>
        <label>代理名称<input v-model="form.name" maxlength="64" placeholder="请输入代理名称" required :disabled="busy||!canRegister" autocomplete="off" /></label>
        <label>登录密码<input v-model="form.password" type="password" placeholder="8–72 字节" required :disabled="busy||!canRegister" autocomplete="new-password" /></label>
        <label>确认密码<input v-model="form.confirmPassword" type="password" placeholder="再次输入密码" required :disabled="busy||!canRegister" autocomplete="new-password" /></label>
        <label v-if="summary.availableRate>0">下级返利比例（%）<input v-model.number="form.rewardRate" type="number" min="0" :max="summary.availableRate" step="0.01" :disabled="busy||!canRegister" /></label>
        <fieldset v-if="eligible||paidEligible" class="registration-plan-list"><legend>{{ paidEligible?'正式套餐':'开通套餐' }}</legend><p class="registration-plan-caption">{{ eligible?'试用名额可用，也可选择正式套餐。':'三级及以下代理不提供试用，注册时直接付费开通。' }}</p><div class="registration-plan-options"><button v-if="eligible" type="button" class="registration-plan-option" :class="{selected:form.planCode==='TRIAL'}" :aria-pressed="form.planCode==='TRIAL'" :disabled="busy" @click="form.planCode='TRIAL'"><span><b>试用</b><small>{{ summary.trialDays }} 天 · 免费</small></span><strong>免费</strong></button><button v-for="plan in registrationPlans" :key="plan.planCode" type="button" class="registration-plan-option" :class="{selected:form.planCode===plan.planCode}" :aria-pressed="form.planCode===plan.planCode" :disabled="busy" @click="form.planCode=plan.planCode"><span><b>{{ plan.planName }}</b><small>{{ plan.durationDays }} 天 · 可查看 {{ accountNumber(plan.rankingLimit) }} 条</small></span><strong>¥{{ accountMoney(plan.price) }}</strong></button></div></fieldset>
        <div v-if="eligible&&form.planCode==='TRIAL'" class="trial-choice"><b>试用</b><span>{{ summary.trialDays }} 天 · 免费开通</span></div><div v-else-if="selectedRegistrationPlan" class="registration-price"><div><span>钱包支付</span><strong>¥{{ accountMoney(selectedRegistrationPlan.price) }}</strong></div><div><span>开通返利（{{ Math.max(0,Number(summary.availableRate||0)-Number(form.rewardRate||0)).toFixed(2) }}%）</span><strong>− ¥{{ accountMoney(registrationReward) }}</strong></div><div class="registration-price-total"><span>返利后净成本</span><strong>¥{{ accountMoney(Number(selectedRegistrationPlan.price)-registrationReward) }}</strong></div><small :class="Number(summary.walletAmount||0)<Number(selectedRegistrationPlan.price)?'wallet-insufficient':'wallet-sufficient'">当前钱包 ¥{{ accountMoney(summary.walletAmount||0) }} · {{ Number(summary.walletAmount||0)<Number(selectedRegistrationPlan.price)?'余额不足':'余额充足' }}</small><small>正式套餐使用本地账户钱包开通，不连接第三方支付。</small></div><button class="button button-primary" :disabled="busy||!canRegister||!ready||Boolean(selectedRegistrationPlan&&Number(summary.walletAmount||0)<Number(selectedRegistrationPlan.price))">{{ selectedRegistrationPlan?(Number(summary.walletAmount||0)<Number(selectedRegistrationPlan.price)?'奖励钱包余额不足':'确认套餐并开通'):'创建临时代理账户' }}</button>
      </form>
      <section class="panel reward-accounts" :aria-busy="loading"><header class="reward-list-heading"><div><h2>我的账号与邀请</h2><p>统计本人及直接邀请的账号，可按状态查看和续费</p></div><form class="reward-search" @submit.prevent="search"><input v-model="keyword" aria-label="搜索邀请账号" placeholder="查找账号或备注" maxlength="120" /><button class="button button-primary">查找</button><button class="button" type="button" @click="refreshList">刷新</button></form></header>
        <div class="reward-filters" role="group" aria-label="账号状态筛选"><button v-for="[v,label] in [['all','全部'],['trial','试用'],['paid','正式'],['expired','过期']]" :key="v" :class="{active:shownStatus===v}" :aria-pressed="shownStatus===v" @click="filter(v)"><span>{{ label }}</span><strong>{{ data.counts[v] }}</strong></button></div>
        <p v-if="error" class="reward-results-context">当前保留上次成功结果：{{ {all:'全部',trial:'试用',paid:'正式',expired:'过期'}[shownQuery.status] }} · {{ shownQuery.keyword||'未限定关键词' }} · 第 {{ data.page }} 页</p>
        <div class="reward-account-list"><article v-for="row in data.items" :key="row.id" class="reward-account" :class="{expanded:expandedOrderId===row.id}" :data-account="row.id"><span class="avatar">{{ row.id===data.self.id?'我':row.displayName.slice(0,1) }}</span><div class="reward-account-main"><b>{{ row.displayName }} <small v-if="row.id===data.self.id">本人</small></b><span>{{ row.login }}<template v-if="row.id===data.self.id"> · 当前登录账号</template></span></div><div class="reward-account-plan"><small>套餐</small><b>{{ invitationPlan(row) }}</b></div><div class="reward-account-remark"><small>{{ row.id===data.self.id?'账号类型':'备注' }}</small><span>{{ row.id===data.self.id?'当前账号':row.remark||'未填写' }}</span></div><div class="reward-row-actions"><button v-if="canPreviewRenewal(row)" type="button" class="membership-renewal-entry" @click="openRenewal(row)">续费</button><small v-if="expired&&row.id!==data.self.id">账号到期后不可代续</small><template v-if="!expired&&row.id!==data.self.id"><button @click="edit('remark',row)">备注</button><button v-if="row.parentId===data.self.id&&summary.demoBillingEnabled" @click="openTransfer(row)">钱包转账</button><button v-if="['TRIAL','EXPIRED'].includes(row.membershipStatus)" @click="edit('delete',row)">删除试用账号</button></template><button v-else-if="!expired&&row.id===data.self.id&&summary.demoBillingEnabled" @click="router.push('/subscription')">演示续费</button><button v-if="canReadOrders(row)" type="button" class="invite-orders-toggle" :aria-label="expandedOrderId===row.id?'收起详情':'展开详情'" :aria-expanded="expandedOrderId===row.id" :aria-controls="orderPanelId(row.id)" @click="toggleOrders(row)">{{ expandedOrderId===row.id?'⌃':'⌄' }}</button></div><div class="reward-account-status"><span :class="String(row.membershipStatus).toLowerCase()">{{ membershipLabel(row) }}</span><small>{{ row.expiresAt?'到期 '+new Date(row.expiresAt).toLocaleDateString('zh-CN'):'有效期未配置' }}</small></div><div class="reward-account-rate"><small>{{ row.id===data.self.id?'我的返利':'下级比例' }}</small><b>{{ row.rewardRate }}%</b></div><InviteOrderHistory v-if="expandedOrderId===row.id" :id="orderPanelId(row.id)" :account="row" :refresh-key="ordersRefreshKey" /></article></div>
        <p v-if="!data.items.length" class="rewards-empty">没有符合当前条件的账号</p><footer class="reward-pagination"><button :disabled="page<=1" @click="turnInvitationPage(-1)">上一页</button><span>{{ page }} / {{ data.pages }}</span><button :disabled="page>=data.pages" @click="turnInvitationPage(1)">下一页</button></footer>
      </section>
    </div>
  </template>
  <section v-if="tab==='rebates'&&org" class="reward-organization" :aria-busy="loading">
    <header class="panel"><div><small>REBATE ORGANIZATION</small><h2>返利管理</h2><p>只显示当前账户的下级组织，返利不能超过上级分配比例</p></div><button class="button" :disabled="loading" @click="load(true)">刷新组织结构</button></header>
    <div class="reward-org-metrics"><article class="panel"><span>我的可分配比例</span><b>{{ Number(org.self.rewardRate).toFixed(2) }}%</b></article><article class="panel"><span>直接下级</span><b>{{ org.directCount }}</b></article><article class="panel"><span>全部下级</span><b>{{ org.total }}</b></article></div>
    <div class="panel reward-org-canvas"><article class="org-root"><span class="org-level">0</span><div><b>{{ org.self.login }}</b><small>当前账户 · 组织根节点</small></div><strong>上限 {{ Number(org.self.rewardRate).toFixed(2) }}%</strong></article>
      <div v-if="orgRows.length" class="reward-org-branches"><article v-for="row in orgRows" :key="row.id" class="reward-account reward-org-node" :style="{marginLeft:Math.min(row.level-1,6)*42+'px'}" :data-org-account="row.id"><span class="org-level">{{ row.level }}</span><div class="reward-account-main"><b>{{ row.displayName }}</b><span>{{ row.login }}</span><small>第 {{ row.level }} 级 · {{ invitationPlan(row) }} · {{ membershipLabel(row) }}</small><small>上级 {{ row.parentLogin }} · 直属下级 {{ row.directChildren }}</small></div><label v-if="canEditRebate(org,row)" class="reward-org-rate"><span>分配返利</span><div><input v-model="rateDrafts[row.id]" :aria-label="'分配返利 '+row.login" type="number" :min="(Number(row.rewardRate)+0.01).toFixed(2)" :max="org.self.rewardRate" step="0.01" :disabled="rateSaving[row.id]" /><b>%</b></div><small>当前 {{ Number(row.rewardRate).toFixed(2) }}%，只能上调</small></label><div v-else class="reward-org-readonly"><span>返利比例</span><strong>{{ Number(row.rewardRate).toFixed(2) }}%</strong></div><button v-if="canEditRebate(org,row)" class="button" :disabled="!canSaveRebate(row)" @click="saveRebate(row)">{{ rateSaving[row.id]?'保存中…':'保存比例' }}</button></article></div>
      <p v-else class="rewards-empty org-empty">当前账户还没有下级，创建邀请账户后会自动显示在这里</p>
    </div>
    <p v-if="rateError" class="rewards-error" role="alert">{{ rateError }}</p><p v-if="rateMessage" class="rebate-save-notice" role="status">{{ rateMessage }}</p>
  </section>
  <section v-if="tab==='rewards'&&rewardsData" class="panel rewards-ledger" :aria-busy="loading">
    <div v-if="expired" class="expired-wallet-summary"><div><span>当前可用余额</span><strong>¥{{ accountMoney(rewardsData.walletAmount) }}</strong></div><p>会员已到期，钱包余额和历史流水仍可正常查看；切换到“续费”可查看当前账号的套餐报价。<span v-if="walletError">当前显示上次成功读取的余额。</span></p></div>
    <header class="rewards-ledger-heading"><h2>奖励明细</h2><p>查看奖励来源、续费支出和提现记录</p></header>
    <div v-if="!rewardsData.items.length" class="reward-ledger-empty"><i aria-hidden="true">¥</i><strong>暂无奖励流水</strong><span>钱包发生收入、支出或下级充值后，会在这里显示完整记录。</span></div>
    <template v-else><div class="reward-ledger-list"><article v-for="row in rewardsData.items" :key="row.id" class="reward-ledger-row"><div><b>{{ ledgerType(row) }}</b><p>{{ row.description||'—' }}</p><small>{{ accountDateTime(row.createdAt) }}</small></div><button class="ledger-detail-button" :aria-label="'查看 '+ledgerType(row)+' 流水详情'" @click="openLedgerDetail(row)"><strong :class="ledgerSign(row)==='−'?'ledger-negative':'ledger-positive'">{{ ledgerSign(row) }}{{ accountMoney(row.amount) }}</strong><span>余额 {{ row.balanceAfter===null||row.balanceAfter===undefined?'—':'¥'+accountMoney(row.balanceAfter) }}</span><small>查看明细</small></button><span class="ledger-booked">已入账</span></article></div><footer class="reward-pagination"><button :disabled="page<=1||loading" @click="turnLedgerPage(-1)">上一页</button><span>{{ page }} / {{ rewardsData.pages }}</span><button :disabled="page>=rewardsData.pages||loading" @click="turnLedgerPage(1)">下一页</button></footer></template>
  </section>
  <MembershipRenewalDialog v-if="renewalAccount" :key="renewalAccount.id" :account="renewalAccount" @close="renewalAccount=null" @purchased="renewalPurchased" />
  <div v-if="ledgerOpen" class="reward-overlay" @click.self="closeLedgerDetail()" @keydown="dialogKeys($event,ledgerDialog,closeLedgerDetail)"><section ref="ledgerDialog" class="reward-dialog panel ledger-detail-dialog" role="dialog" aria-modal="true" aria-labelledby="ledger-detail-title" tabindex="-1"><header><h2 id="ledger-detail-title">流水详情</h2><button class="icon-button" aria-label="关闭流水详情" @click="closeLedgerDetail()">×</button></header><p v-if="ledgerDetailLoading" role="status">正在读取流水明细…</p><p v-else-if="ledgerDetailError" class="rewards-error" role="alert">{{ ledgerDetailError }}</p><template v-else-if="ledgerDetail"><div class="ledger-detail-summary"><div><h3>{{ ledgerType(ledgerDetail) }}</h3><small>{{ accountDateTime(ledgerDetail.createdAt) }} · 已入账</small></div><strong :class="ledgerSign(ledgerDetail)==='−'?'ledger-negative':'ledger-positive'">{{ ledgerSign(ledgerDetail) }}¥{{ accountMoney(ledgerDetail.amount) }}</strong></div><section class="ledger-explanation"><h3>发生了什么</h3><p>{{ rewardExplanation(ledgerDetail) }}</p></section><section v-if="ledgerOrder" class="ledger-order-calculation"><h3>订单计算</h3><b>{{ ledgerOrder.orderNo }}</b><p>{{ ledgerOrder.formula }}</p><small v-if="ledgerOrder.credit">{{ ledgerOrder.credit }}</small></section><div class="ledger-balance-flow"><div><small>变动前余额</small><b>¥{{ accountMoney(ledgerDetail.balanceBefore) }}</b></div><i aria-hidden="true">→</i><div><small>本次变动</small><b :class="ledgerSign(ledgerDetail)==='−'?'ledger-negative':'ledger-positive'">{{ ledgerSign(ledgerDetail) }}¥{{ accountMoney(ledgerDetail.amount) }}</b></div><i aria-hidden="true">→</i><div><small>变动后余额</small><b>¥{{ accountMoney(ledgerDetail.balanceAfter) }}</b></div></div><dl><template v-if="ledgerDetail.ownerAccount"><dt>操作对象</dt><dd>{{ ledgerDetail.ownerAccount }}</dd></template><template v-if="ledgerDetail.sourceAccount"><dt>来源账户</dt><dd>{{ ledgerDetail.sourceAccount }}</dd></template><dt>关联编号</dt><dd>{{ ledgerDetail.orderNo||ledgerDetail.referenceId||'—' }}</dd><dt>流水编号</dt><dd>{{ ledgerDetail.id }}</dd></dl></template><footer><button class="button" @click="closeLedgerDetail()">关闭</button></footer></section></div>
  <div v-if="pending" class="reward-overlay" @click.self="cancel" @keydown="dialogKeys($event,dialog,cancel)"><section ref="dialog" class="reward-dialog panel" role="dialog" aria-modal="true" :aria-label="dialogTitle" tabindex="-1"><h2>{{ dialogTitle }}</h2>
    <template v-if="pending.kind==='register'"><p>请核对即将创建的账号</p><dl><dt>登录账号</dt><dd>{{ pending.account }}</dd><dt>代理名称</dt><dd>{{ pending.request.name }}</dd><dt>套餐</dt><dd v-if="pending.request.planCode==='TRIAL'">试用 {{ summary.trialDays }} 天 · 无需扣款</dd><dd v-else>{{ pending.plan?.planName }} · ¥{{ accountMoney(pending.plan?.price) }} / {{ pending.plan?.durationDays }} 天</dd><template v-if="pending.plan"><dt>预计返利</dt><dd>¥{{ accountMoney(pending.rewardEstimate) }} · 钱包余额 ¥{{ accountMoney(summary.walletAmount) }}</dd></template></dl><p v-if="pending.request.planCode==='TRIAL'">创建后可使用刚才设置的密码登录。</p><p v-else>确认后将从奖励钱包扣款并立即绑定正式套餐；本地流程不连接第三方支付。</p></template>
    <template v-else><p>{{ pending.row.displayName }} · {{ pending.row.login }}</p><p v-if="pending.kind==='delete'">账号将立即停止登录，已有设备退出，并恢复一个试用名额。</p><label v-else>备注<textarea v-model="pending.value" maxlength="500" rows="4" :disabled="busy"></textarea></label></template>
    <p v-if="error" class="rewards-error" role="alert">{{ error }}</p><footer><button class="button" :disabled="busy" @click="cancel">返回</button><button class="button button-primary" :disabled="busy" @click="confirm">{{ busy?'处理中…':pending.kind==='register'?'确认注册':pending.kind==='delete'?'确认删除':'保存' }}</button></footer>
  </section></div>
</section>
</template>

