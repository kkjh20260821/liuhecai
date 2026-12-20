import test from 'node:test'
import assert from 'node:assert/strict'
import {validateInvite,validateInvites,validateInviteHistory} from '../src/domain/adminInvites.js'
const row=()=>({id:'trial-a',account:'cc123456@qq.com',displayName:'代理',version:'TRIAL',status:'TRIAL',accountStatus:'ACTIVE',revision:1,remark:'',rewardRate:0,invitedAt:'2026-11-25T00:00:00Z',expiresAt:'2026-11-28T00:00:00Z'})
const summary=()=>({invitedCount:1,trialCount:1,inviteLimit:5,usedInviteCount:1,remainingInviteCount:4,canCreateTrialAccount:true,currentRewardRate:0,catalogVersion:'v1',invites:[row()],trialPlan:{planCode:'TRIAL',price:'0.00',active:true,planName:'试用',durationDays:3,revision:1,rankingLimit:99,permissions:['AUTO_PROCESS']}})
test('inconsistent quotas, duplicate identities and deleted users cannot authorize invitation writes',()=>{
 assert.equal(validateInvites(summary()).remainingInviteCount,4)
 for(const change of [{remainingInviteCount:5},{trialCount:2},{usedInviteCount:2},{inviteLimit:-1},{currentRewardRate:NaN},{invites:[row(),row()],invitedCount:2},{invites:[{...row(),accountStatus:'DELETED'}]}])assert.throws(()=>validateInvites({...summary(),...change}))
})
test('trial capability requires a free active versioned entitlement catalog',()=>{
 assert.equal(validateInvites({...summary(),trialPlan:null,canCreateTrialAccount:false}).trialPlan,null)
 for(const change of [null,{...summary().trialPlan,price:'1.00'},{...summary().trialPlan,active:false},{...summary().trialPlan,revision:0},{...summary().trialPlan,permissions:['UNKNOWN_FEATURE']}])assert.throws(()=>validateInvites({...summary(),trialPlan:change}))
})
test('partial mutation success and malformed event responses remain unknown instead of clearing drafts',()=>{
 for(const change of [{revision:undefined},{status:'UNKNOWN'},{accountStatus:'UNKNOWN'},{rewardRate:Infinity},{expiresAt:'bad'}])assert.throws(()=>validateInvite({...row(),...change}))
 assert.throws(()=>validateInvite({id:'trial-a'}))
 const event={id:'event-a',createdAt:'2026-11-25T00:00:00Z',operatorAccount:'admin',operatorDisplayName:'管理员',targetAccount:row().account,targetDisplayName:'代理',summary:'创建代理',actionCode:'MEMBER_INVITED',ipAddress:null}
 assert.equal(validateInviteHistory({items:[event],total:1,page:1,pageSize:20}).total,1)
 for(const change of [{total:0},{page:2},{pageSize:10},{items:[event,event],total:2},{items:[{...event,actionCode:'DELETE'}]}])assert.throws(()=>validateInviteHistory({items:[event],total:1,page:1,pageSize:20,...change}))
})
