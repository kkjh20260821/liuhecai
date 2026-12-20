export const inviteFeatures={AUTO_PROCESS:'快捷解析',WECHAT_AUTOMATION:'全自动化',IMAGE_BET:'图片投注',SALESPERSON_VIEW:'按业务员查看',FREQUENCY_RANK:'次数排行',ADMIN_REPLENISHMENT:'管理员补货',ORDER_REVIEW:'订单核对'}
const integer=(v,min=0)=>Number.isSafeInteger(v)&&v>=min
export function validateInvite(row){
 if(!row||typeof row.id!=='string'||!row.id||typeof row.account!=='string'||typeof row.displayName!=='string'||typeof row.version!=='string'||!['TRIAL','PAID','EXPIRED'].includes(row.status)||!['ACTIVE','DISABLED','DELETED'].includes(row.accountStatus)||!integer(row.revision,1)||typeof row.remark!=='string'||typeof row.rewardRate!=='number'||!Number.isFinite(row.rewardRate)||row.rewardRate<0||row.rewardRate>100||[row.invitedAt,row.expiresAt].some(v=>v!==null&&!Number.isFinite(Date.parse(v))))throw Error('代理资料不完整，请重新读取')
 return row
}
export function validateInvites(value){
 if(!value||!Array.isArray(value.invites)||['invitedCount','trialCount','inviteLimit','usedInviteCount','remainingInviteCount'].some(k=>!integer(value[k]))||typeof value.canCreateTrialAccount!=='boolean'||typeof value.currentRewardRate!=='number'||!Number.isFinite(value.currentRewardRate)||value.currentRewardRate<0||value.currentRewardRate>100||typeof value.catalogVersion!=='string'||value.remainingInviteCount!==Math.max(0,value.inviteLimit-value.usedInviteCount)||value.trialCount>value.usedInviteCount||value.usedInviteCount>value.invitedCount||value.invites.length>value.invitedCount)throw Error('邀请列表或名额响应不完整，请重新读取')
 const ids=new Set();for(const row of value.invites){validateInvite(row);if(row.accountStatus==='DELETED'||ids.has(row.id))throw Error('邀请列表包含无效记录');ids.add(row.id)}
 const p=value.trialPlan
 if(p!==null&&(!p||p.planCode!=='TRIAL'||p.price!=='0.00'||p.active!==true||typeof p.planName!=='string'||!integer(p.durationDays,1)||!integer(p.revision,1)||!integer(p.rankingLimit)||!Array.isArray(p.permissions)||p.permissions.some(code=>!inviteFeatures[code])))throw Error('试用套餐响应不完整，请重新读取')
 if(value.canCreateTrialAccount&&!p)throw Error('试用套餐缺失，请重新读取')
 return value
}
export function validateInviteHistory(value){
 if(!value||!Array.isArray(value.items)||!integer(value.total)||!integer(value.page,1)||![20,50,100].includes(value.pageSize)||value.items.length>value.pageSize||value.items.length>value.total||value.page>Math.max(1,Math.ceil(value.total/value.pageSize)))throw Error('邀请操作记录响应不完整，请重试')
 const ids=new Set();for(const row of value.items){if(!row||typeof row.id!=='string'||ids.has(row.id)||!Number.isFinite(Date.parse(row.createdAt))||!['MEMBER_INVITED','TEMPORARY_MEMBER_DELETED'].includes(row.actionCode)||['operatorAccount','operatorDisplayName','targetAccount','targetDisplayName','summary'].some(k=>typeof row[k]!=='string')||(row.ipAddress!==null&&typeof row.ipAddress!=='string'))throw Error('邀请操作记录格式无效，请重试');ids.add(row.id)}
 return value
}
