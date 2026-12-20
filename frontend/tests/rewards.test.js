import test from 'node:test'
import assert from 'node:assert/strict'
import { organizationRows, validateRewardsResponse, normalizeRewardEntry, rewardSnapshot, rewardPage, rewardWallet, rewardTitle, rewardExplanation, rewardCalculation, canEditRebate, validateRebateIncrease, invitationSnapshot, invitationPage } from '../src/domain/rewards.js'
const root={id:'root',login:'root@example.test',displayName:'root'}
const row=(id,parentId)=>({id,parentId,login:id+'@example.test',displayName:id})
test('organization renders parents before descendants even when API uses breadth-first order',()=>{
  const result=organizationRows({self:root,items:[row('a','root'),row('b','root'),row('aa','a'),row('bb','b'),row('aaa','aa')]})
  assert.deepEqual(result.map(r=>[r.id,r.level]),[['a',1],['aa',2],['aaa',3],['b',1],['bb',2]])
  assert.equal(result[2].parentLogin,'aa@example.test');assert.equal(result[0].directChildren,1)
})
test('orphan, cycle and duplicate organizations are rejected instead of silently losing accounts',()=>{
  for(const items of [[row('a','missing')],[row('a','b'),row('b','a')],[row('a','root'),row('a','root')]])assert.throws(()=>organizationRows({self:root,items}))
})
test('malformed tab payloads cannot become fake empty states',()=>{
  for(const tab of ['invite','rebates','rewards'])for(const value of [null,[],{items:[]},{items:[null]}])assert.throws(()=>validateRewardsResponse(tab,value))
  assert.equal(validateRewardsResponse('rewards',{items:[],total:0,page:1,pages:1}).total,0)
})

const reward = (id, extra = {}) => ({ id, entryType: 'RENEWAL_PAYMENT', title: '套餐费用', sourceAccount: 'child@example.test', createdAt: '2026-11-27T12:00:00+08:00', amount: '-12.34', balanceAfter: null, ...extra })
test('source signed rewards and absolute local events keep their own directions and exact decimal text',()=>{
  const source = reward(12), display = normalizeRewardEntry(source)
  assert.equal(display.id, '12');assert.equal(display.direction, '−');assert.equal(display.amount, '12.34');assert.equal(display.description, '来源：child@example.test');assert.equal(display.balanceAfter, null)
  assert.equal(source.amount, '-12.34')
  assert.equal(normalizeRewardEntry(reward(13,{amount:'1.01'})).direction,'+')
  assert.equal(normalizeRewardEntry(reward(14,{amount:'1234567890123.45'})).amount,'1234567890123.45')
  const local={id:'local',type:'RENEWAL_PAYMENT',amount:'12.34',createdAt:source.createdAt}
  assert.equal(normalizeRewardEntry(local).direction,'−');assert.equal(normalizeRewardEntry({...local,type:'DEMO_CREDIT'}).direction,'+')
})
test('malformed and duplicate reward rows cannot replace a complete array snapshot',()=>{
  for(const change of [{id:Infinity},{amount:true},{amount:'NaN'},{amount:'1.234'},{amount:null},{createdAt:['2026']},{createdAt:'bad'},{title:null},{sourceAccount:12},{balanceAfter:'broken'}])assert.throws(()=>rewardSnapshot([reward(1,change)]))
  assert.throws(()=>rewardSnapshot({items:[]}));assert.throws(()=>rewardSnapshot([reward(1),reward('1')]))
  assert.throws(()=>normalizeRewardEntry({id:'local',type:'DEMO_CREDIT',amount:'-1.00',createdAt:'2026-11-27T12:00:00+08:00'}))
})
test('reward pages slice ten rows without transport or mutation and clamp after a shrinking refresh',()=>{
  const entries=Array.from({length:21},(_,i)=>reward(i+1)), first=rewardSnapshot(entries)
  const second=rewardPage(first,2),third=rewardPage(second,3)
  assert.deepEqual(second.items.map(row=>row.id),entries.slice(10,20).map(row=>String(row.id)))
  assert.equal(third.items.length,1);assert.equal(first.page,1);assert.equal(entries[0].amount,'-12.34')
  assert.equal(rewardSnapshot(entries.slice(0,3),third.page).page,1)
  assert.deepEqual(rewardSnapshot([]).items,[]);assert.equal(rewardSnapshot([]).pages,1)
})
test('expired-wallet display uses the independent account summary and never invents missing money',()=>{
  assert.equal(rewardWallet({summary:{walletAmount:'1234.56'}}),'1234.56')
  assert.equal(rewardWallet({walletAmount:0}),'0.00')
  for(const value of [{},{summary:{}},{summary:{walletAmount:null}},{walletAmount:-1},{walletAmount:true}])assert.throws(()=>rewardWallet(value))
})

test('reward explanation uses observed event fields and does not invent missing identities',()=>{
  const event=normalizeRewardEntry(reward(1,{entryType:'REFERRAL_REWARD',title:'下级付费奖励',planName:'专业版'}))
  assert.match(rewardExplanation(event),/child@example.test.*专业版.*12.34/)
  assert.equal(rewardTitle({type:'CONSUMPTION_REBATE'}),'消费返利')
  assert.equal(rewardTitle({type:'REFERRAL_REWARD'}),'下级付费奖励')
  assert.equal(rewardExplanation({...event,sourceAccount:null}),'下级付费奖励')
})
test('order formulas require actual order evidence and display returned totals without recalculating them',()=>{
  const row={type:'REFERRAL_REWARD',grossAmount:'100.00',parentRewardRate:20,childRewardRate:10,rewardAmount:'9.99'}
  assert.equal(rewardCalculation(row),null)
  assert.equal(rewardCalculation({...row,orderNo:'RN1',rewardAmount:null}),null)
  const result=rewardCalculation({...row,orderNo:'RN1',planPrice:'120.00',creditAmount:'20.00'})
  assert.match(result.formula,/20.00% − 10.00%/);assert.match(result.formula,/9.99/);assert.match(result.credit,/120.00.*20.00.*100.00/)
  assert.match(rewardCalculation({orderNo:'RN2',type:'RENEWAL_PAYMENT',grossAmount:'123.45',rewardAmount:'6.78',netAmount:'116.67'}).formula,/123.45.*6.78.*116.67/)
})

test('rebate editing requires a direct versioned node, server capability and rate space',()=>{
  const org={self:{id:'root',rewardRate:20}},node={id:'child',parentId:'root',rewardRate:5,revision:1,editable:true}
  assert.equal(canEditRebate(org,node),true)
  for(const change of [{parentId:'other'},{rewardRate:20},{revision:undefined},{editable:false},{editable:'true'}])assert.equal(canEditRebate(org,{...node,...change}),false)
  assert.equal(canEditRebate({self:{id:'root',rewardRate:0}},node),false)
})
test('inline rate inputs allow only exact hundredths above the current rate and at most the owner ceiling',()=>{
  const org={self:{id:'root',rewardRate:'20.00'}},node={id:'child',parentId:'root',rewardRate:'5.00',revision:1}
  assert.equal(validateRebateIncrease(org,node,'5.01'),5.01);assert.equal(validateRebateIncrease(org,node,'20'),20)
  for(const value of ['',null,true,'5','4.99','20.01','6.001','1e1','NaN',Infinity])assert.throws(()=>validateRebateIncrease(org,node,value))
})
test('invalid organization rates and capability types cannot replace a valid organization',()=>{
  const org={self:{...root,rewardRate:20},items:[{...row('child','root'),rewardRate:5,revision:1,editable:true}],directCount:1,total:1,nodes:[{...row('child','root'),rewardRate:5,revision:1,editable:true}],ownRate:20,totalCount:1}
  assert.equal(validateRewardsResponse('rebates',org),org)
  for(const change of [{rewardRate:101},{rewardRate:null},{rewardRate:NaN},{editable:'true'}])assert.throws(()=>validateRewardsResponse('rebates',{...org,items:[{...org.items[0],...change}]}))
})

const inviteSelf = { ...root, membershipStatus:'PAID', revision:1, parentId:null }
const inviteChild = (id, membershipStatus='TRIAL', remark='') => ({ ...row(id,'root'), membershipStatus, revision:1, remark })
const completeInvites = items => ({ complete:true, self:inviteSelf, summary:{walletAmount:'0.00',invitedCount:items.length}, items:[inviteSelf,...items] })
test('invitation snapshots require explicit completeness, the current owner and only its direct accounts',()=>{
  assert.throws(()=>invitationSnapshot({self:inviteSelf,items:[inviteSelf],summary:{},total:1,page:1,pages:1}))
  for(const items of [[inviteChild('a'),inviteChild('a')],[{...inviteChild('a'),parentId:'other'}],[{...inviteChild('a'),status:'DELETED'}]])assert.throws(()=>invitationSnapshot(completeInvites(items)))
  assert.throws(()=>invitationSnapshot(completeInvites([]),{},'other'))
  assert.throws(()=>invitationSnapshot({...completeInvites([]),items:[]}))
  assert.throws(()=>invitationSnapshot({...completeInvites([]),summary:{invitedCount:10}}))
  for(const change of [{membershipStatus:'__proto__'},{membershipStatus:['TRIAL']},{revision:undefined}])assert.throws(()=>invitationSnapshot(completeInvites([{...inviteChild('a'),...change}])))
})
test('invitation snapshot accepts source aliases without changing the local canonical list',()=>{
  const raw=completeInvites([inviteChild('alias-child')]);raw.ownAccount=raw.self;raw.invites=[raw.items[1]];raw.invitedCount=1;raw.currentRewardRate=20
  const result=invitationSnapshot(raw)
  assert.deepEqual(result.items.map(row=>row.id),['root','alias-child']);assert.equal(result.self.id,'root');assert.equal(result.counts.all,2)
})
test('invitation counts include self, remain unfiltered and use ten-row local pagination',()=>{
  const raw=completeInvites(Array.from({length:21},(_,i)=>inviteChild('child-'+i,i===20?'EXPIRED':'TRIAL'))),first=invitationSnapshot(raw)
  assert.deepEqual(first.counts,{all:22,paid:1,trial:20,expired:1});assert.equal(first.items.length,10)
  const third=invitationPage(first,{page:3});assert.equal(third.items.length,2);assert.equal(first.page,1)
  const filtered=invitationPage(third,{status:'expired',keyword:'child-20',page:3})
  assert.equal(filtered.page,1);assert.equal(filtered.items[0].id,'child-20');assert.equal(filtered.counts.all,22)
  assert.equal(raw.items.length,22)
})
test('invitation search matches login, name and remark without changing counts or the stored complete list',()=>{
  const snapshot=invitationSnapshot(completeInvites([inviteChild('Alpha','TRIAL','手机备注'),{...inviteChild('beta','PAID'),displayName:'代理乙'}]))
  for(const keyword of ['ALPHA@example','手机备注','代理乙'])assert.equal(invitationPage(snapshot,{keyword}).total,1)
  assert.equal(invitationPage(snapshot,{keyword:'no-match'}).total,0);assert.equal(snapshot.allItems.length,3);assert.equal(snapshot.counts.all,3)
})
test('refreshed invitation data clamp the latest requested page and keep the latest filters',()=>{
  const snapshot=invitationSnapshot(completeInvites(Array.from({length:11},(_,i)=>inviteChild('a'+i))),{page:2,status:'trial'})
  assert.equal(snapshot.page,2)
  const refreshed=invitationSnapshot(completeInvites([inviteChild('a0')]),{page:2,status:'trial',keyword:'a0'})
  assert.equal(refreshed.page,1);assert.equal(refreshed.items[0].id,'a0');assert.deepEqual(refreshed.query,{status:'trial',keyword:'a0'})
})
