const object=v=>v!==null&&typeof v==='object'&&!Array.isArray(v)
const clock=v=>typeof v==='string'&&/^(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d$/.test(v)
const issue=v=>v===null||typeof v==='string'&&/^20\d{5}$/.test(v)&&!v.endsWith('000')
function requireValue(ok){if(!ok)throw Error('组织开盘时间响应不完整，请重新读取')}
export function openingCurrent(v,market){requireValue(object(v)&&v.lotteryCode===market&&clock(v.openTime)&&typeof v.canManage==='boolean'&&typeof v.allAccounts==='boolean'&&Number.isSafeInteger(v.affectedAccounts)&&v.affectedAccounts>=0);return v}
export function openingPreview(v,market){requireValue(object(v)&&v.lotteryCode===market&&clock(v.openTime)&&typeof v.allAccounts==='boolean'&&typeof v.autoMode==='boolean'&&Number.isSafeInteger(v.affectedAccounts)&&v.affectedAccounts>=0&&issue(v.effectiveIssueNumber)&&issue(v.effectiveAfterIssue)&&typeof v.previewToken==='string'&&/^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]{43}$/.test(v.previewToken)&&Number.isFinite(Date.parse(v.expiresAt)));return v}
export function openingEffect(v){return v.effectiveIssueNumber?v.effectiveIssueNumber+'期起生效':v.effectiveAfterIssue?v.effectiveAfterIssue+'期之后的下一期起生效':'沿用默认时间'}
export function openingApplied(v,market){requireValue(object(v)&&v.lotteryCode===market&&clock(v.openTime)&&Number.isSafeInteger(v.affectedAccounts)&&v.affectedAccounts>=0&&issue(v.effectiveIssueNumber)&&issue(v.effectiveAfterIssue));return v}
