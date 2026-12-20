import {test} from 'node:test'
import assert from 'node:assert/strict'
import {validateRenewalOptions,validateRenewalQuote,validateRenewalIntent,validateRenewalReceipt} from '../src/domain/membershipRenewal.js'

const time='2026-11-25T00:00:00Z'
function sample(){
  const plan={planCode:'ZERO',planName:'零价格套餐',price:'0.00',durationDays:31,rankingLimit:10,sortOrder:100,permissions:['IMAGE_BET'],active:true}
  const metadata={catalogMode:'LOCAL_CONFIGURED',catalogVersion:'local_v2',observedAt:time,updatedAt:time,paymentAvailable:false}
  const options={...metadata,asOf:time,activePaid:false,unavailableReason:null,walletAmount:'0.00',account:{id:'a',login:'a@test',displayName:'a',rewardRate:0,planCode:null,planName:null,expiresAt:null},payer:{id:'a',login:'a@test',displayName:'a',rewardRate:0},plans:[plan]}
  const quote={...metadata,asOf:time,expiresAt:'2026-12-26T00:00:00Z',accountId:'a',payerId:'a',targetPlanCode:'ZERO',targetPlanName:plan.planName,currentPlanCode:null,currentPlanName:null,action:'RENEWAL',planPrice:'0.00',creditAmount:'0.00',paymentAmount:'0.00',rewardAmount:'0.00',netCost:'0.00',walletAmount:'0.00',rewardRate:0,canAfford:true,quotePolicy:{id:'local',sourceVerified:false,description:'只读预览'}}
  return {plan,options,quote}
}
test('configured zero-price quote validates without enabling payment',()=>{
  const {plan,options,quote}=sample()
  assert.equal(validateRenewalOptions(options,'a','a'),options)
  assert.equal(validateRenewalQuote(quote,options,plan),quote)
  assert.throws(()=>validateRenewalOptions({...options,paymentAvailable:true},'a','a'))
  assert.throws(()=>validateRenewalQuote({...quote,paymentAmount:'0.01'},options,plan))
})
test('catalog version and metadata changes require reread before showing quote',()=>{
  const {plan,options,quote}=sample()
  for(const changed of [{catalogVersion:'local_v3'},{updatedAt:'2026-11-25T01:00:00Z'},{catalogMode:'REFERENCE'}])
    assert.throws(()=>validateRenewalQuote({...quote,...changed},options,plan),error=>error.code==='CATALOG_CHANGED')
})
test('configured metadata requires an update time while reference snapshots remain compatible',()=>{
  const {options}=sample()
  assert.throws(()=>validateRenewalOptions({...options,updatedAt:null},'a','a'))
  assert.throws(()=>validateRenewalOptions({...options,updatedAt:'broken'},'a','a'))
  assert.doesNotThrow(()=>validateRenewalOptions({...options,catalogMode:'REFERENCE',updatedAt:null},'a','a'))
})

test('enabled wallet catalog accepts authoritative planRevision and quote DTOs',()=>{
  const {plan,options,quote}=sample()
  const paidPlan={...plan,planRevision:4}
  delete paidPlan.revision
  const enabledOptions={...options,paymentAvailable:true,paymentMethod:'ACCOUNT_WALLET',externalPayment:false,intentRequired:true,membershipRevision:8,plans:[paidPlan]}
  const enabledQuote={...quote,paymentAvailable:true,paymentMethod:'ACCOUNT_WALLET',externalPayment:false,intentRequired:true,
    planRevision:4,membershipRevision:8,quotedAt:time,accountId:'a',payerId:'a',
    account:{id:'a',login:'a@test',displayName:'a'},currentPlanCode:null,currentPlanName:null}
  assert.equal(validateRenewalOptions(enabledOptions,'a','a'),enabledOptions)
  assert.equal(validateRenewalQuote(enabledQuote,enabledOptions,paidPlan),enabledQuote)
  assert.throws(()=>validateRenewalOptions({...enabledOptions,plans:[{...paidPlan,planRevision:undefined}]},'a','a'))
})

test('locked wallet intent and receipt must match the target, revision, and immutable amounts',()=>{
  const {plan,options}=sample()
  const selectedPlan={...plan,planRevision:4}
  const enabledOptions={...options,paymentAvailable:true,paymentMethod:'ACCOUNT_WALLET',externalPayment:false,intentRequired:true,
    membershipRevision:8,plans:[selectedPlan]}
  const request={planCode:'ZERO',requestId:'request-1',catalogVersion:options.catalogVersion,membershipRevision:8}
  const intent={quoteId:'quote_123456789012',requestId:'request-1',quotedAt:time,validUntil:'2026-11-25T00:02:00Z',catalogVersion:options.catalogVersion,
    planRevision:4,membershipRevision:8,account:{id:'a',login:'a@test',displayName:'a'},action:'RENEWAL',currentPlanCode:null,currentPlanName:null,
    targetPlanCode:'ZERO',targetPlanName:selectedPlan.planName,planPrice:'0.00',creditAmount:'0.00',paymentAmount:'0.00',rewardAmount:'0.00',
    netCost:'0.00',expiresAt:'2026-12-26T00:00:00Z',walletAmount:'0.00',canAfford:true,paymentAvailable:true,
    paymentMethod:'ACCOUNT_WALLET',externalPayment:false,intentRequired:true,replayed:false}
  assert.equal(validateRenewalIntent(intent,{options:enabledOptions,selectedPlan,request}),intent)
  const receipt={purchaseId:'purchase-1',orderNo:'purchase-1',status:'SUCCESS',origin:'LOCAL_WALLET_PURCHASE',paymentMethod:'ACCOUNT_WALLET',
    externalPayment:false,account:intent.account,action:intent.action,creditAmount:intent.creditAmount,expiresAt:intent.expiresAt,
    paymentAmount:intent.paymentAmount,planPrice:intent.planPrice,rewardAmount:intent.rewardAmount,walletAmount:'0.00',bindingId:'binding-1',membershipRevision:9,replayed:false}
  assert.equal(validateRenewalReceipt(receipt,intent,'a'),receipt)
  assert.throws(()=>validateRenewalReceipt({...receipt,paymentAmount:'0.01'},intent,'a'))
  assert.throws(()=>validateRenewalReceipt({...receipt,account:{...intent.account,id:'other'}},intent,'a'))
  assert.throws(()=>validateRenewalIntent({...intent,membershipRevision:7},{options:enabledOptions,selectedPlan,request}))
})
