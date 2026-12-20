const invalid = (message = '续费信息不完整，请重新读取') => { throw new Error(message) }
const object = value => value && typeof value === 'object' && !Array.isArray(value)
const text = value => typeof value === 'string' && value.trim().length > 0
const optionalText = value => value === null || typeof value === 'string'
const revision = value => Number.isSafeInteger(value) && value >= 0
const instant = value => typeof value === 'string' && /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/.test(value) && Number.isFinite(Date.parse(value))

export function renewalCents(value) {
  if (typeof value !== 'string' || !/^(0|[1-9]\d*)\.\d{2}$/.test(value)) invalid()
  const [whole, fraction] = value.split('.')
  const cents = Number(whole) * 100 + Number(fraction)
  if (!Number.isSafeInteger(cents)) invalid()
  return cents
}

function rate(value) {
  if (!['string', 'number'].includes(typeof value) || !/^(?:0|[1-9]\d*)(?:\.\d{1,2})?$/.test(String(value))) invalid()
  const result = Number(value)
  if (!Number.isFinite(result) || result < 0 || result > 100) invalid()
  return result
}

function catalog(value) {
  if (!text(value.catalogVersion) || !['REFERENCE', 'LOCAL_CONFIGURED'].includes(value.catalogMode) || !instant(value.observedAt) || typeof value.paymentAvailable !== 'boolean') invalid()
  if (value.catalogMode === 'LOCAL_CONFIGURED' && !instant(value.updatedAt)) invalid()
  if (value.paymentAvailable && (value.paymentMethod !== 'ACCOUNT_WALLET' || value.externalPayment !== false || value.intentRequired !== true)) invalid('本地钱包购买能力信息不完整，请重新读取')
}

function account(value, id, expected) {
  if (!object(value) || value.id !== id || !text(value.login) || typeof value.displayName !== 'string') invalid()
  rate(value.rewardRate)
  if (expected && (value.login !== expected.login || value.displayName !== expected.displayName)) invalid('购买账号信息已变化，请重新读取')
}
function publicIdentity(value, expected) {
  if (!object(value) || value.id !== expected.id || value.login !== expected.login || value.displayName !== expected.displayName) invalid('购买账号信息已变化，请重新读取')
}

export function validateRenewalOptions(value, accountId, payerId) {
  if (!object(value)) invalid()
  catalog(value)
  account(value.account, accountId)
  account(value.payer, payerId)
  renewalCents(value.walletAmount)
  if (!instant(value.asOf) || typeof value.activePaid !== 'boolean' ||
    !optionalText(value.unavailableReason) || !optionalText(value.account.planCode) ||
    !optionalText(value.account.planName) || !optionalText(value.account.expiresAt) ||
    (value.paymentAvailable && !revision(value.membershipRevision)) || !Array.isArray(value.plans)) invalid()
  const codes = new Set()
  for (const plan of value.plans) {
    if (!object(plan) || !text(plan.planCode) || plan.planCode === 'TRIAL' || codes.has(plan.planCode) || !text(plan.planName) ||
      plan.active !== true || !Number.isSafeInteger(plan.durationDays) || plan.durationDays <= 0 ||
      !Number.isSafeInteger(plan.rankingLimit) || plan.rankingLimit < 0 || !Number.isFinite(plan.sortOrder) ||
      !Array.isArray(plan.permissions) || !plan.permissions.every(text) || new Set(plan.permissions).size !== plan.permissions.length ||
      (value.paymentAvailable && !revision(plan.revision ?? plan.planRevision))) invalid()
    renewalCents(plan.price)
    codes.add(plan.planCode)
  }
  return value
}

function validateAmounts(value, selectedPlan) {
  const [price, credit, payment, reward, net, wallet] = ['planPrice', 'creditAmount', 'paymentAmount', 'rewardAmount', 'netCost', 'walletAmount'].map(key => renewalCents(value[key]))
  if (price !== renewalCents(selectedPlan.price) || credit > price || price - credit !== payment || reward > payment || payment - reward !== net) invalid('报价金额不一致，请重新读取')
  return { price, credit, payment, reward, net, wallet }
}

export function validateRenewalQuote(value, options, selectedPlan) {
  if (!object(value) || !selectedPlan) invalid()
  if (value.paymentAvailable === true && (value.paymentMethod !== 'ACCOUNT_WALLET' || value.externalPayment !== false || value.intentRequired !== true)) invalid('本地钱包购买能力信息不完整，请重新读取')
  if (value.catalogVersion !== options.catalogVersion ||
      (value.catalogMode !== undefined && value.catalogMode !== options.catalogMode) ||
      (value.observedAt !== undefined && value.observedAt !== options.observedAt) ||
      (value.updatedAt !== undefined && value.updatedAt !== options.updatedAt) ||
      (value.planRevision !== undefined && value.planRevision !== (selectedPlan.revision ?? selectedPlan.planRevision))) {
    const error = new Error('套餐目录已更新，请重新读取套餐后核对报价')
    error.code = 'CATALOG_CHANGED'
    throw error
  }
  if (value.accountId !== options.account.id || value.payerId !== options.payer.id ||
    value.targetPlanCode !== selectedPlan.planCode || value.targetPlanName !== selectedPlan.planName ||
    !optionalText(value.currentPlanCode) || !optionalText(value.currentPlanName) ||
    !['RENEWAL', 'UPGRADE', 'SUBSCRIPTION'].includes(value.action) || !instant(value.quotedAt ?? value.asOf) || !instant(value.expiresAt) ||
    Date.parse(value.expiresAt) <= Date.parse(value.quotedAt ?? value.asOf) || typeof value.canAfford !== 'boolean') invalid()
  if (options.activePaid || value.currentPlanCode !== null) {
    if (value.currentPlanCode !== options.account.planCode || value.currentPlanName !== options.account.planName) invalid()
  } else if (value.currentPlanName !== null) invalid()
  const amounts = validateAmounts(value, selectedPlan)
  if (value.canAfford !== (amounts.wallet >= amounts.payment)) invalid()
  rate(value.rewardRate)
  if (value.quotePolicy !== undefined && (!object(value.quotePolicy) || !text(value.quotePolicy.id) || typeof value.quotePolicy.sourceVerified !== 'boolean' ||
      (value.quotePolicy.description !== undefined && !text(value.quotePolicy.description)))) invalid()
  if (value.valuationBasis !== undefined && !text(value.valuationBasis)) invalid()
  return value
}

export function validateRenewalIntent(value, { options, selectedPlan, request }) {
  if (!object(value) || !selectedPlan || !object(request)) invalid('锁价报价响应不完整，请使用原请求重试')
  if (!text(value.quoteId) || value.requestId !== request.requestId || value.catalogVersion !== request.catalogVersion ||
      value.membershipRevision !== request.membershipRevision || value.catalogVersion !== options.catalogVersion ||
      value.membershipRevision !== options.membershipRevision || value.planRevision !== (selectedPlan.revision ?? selectedPlan.planRevision) ||
      !instant(value.quotedAt) || !instant(value.validUntil) || Date.parse(value.validUntil) <= Date.parse(value.quotedAt) ||
      Date.parse(value.validUntil) - Date.parse(value.quotedAt) > 120001 || value.paymentAvailable !== true ||
      value.paymentMethod !== 'ACCOUNT_WALLET' || value.externalPayment !== false || value.intentRequired !== true ||
      typeof value.canAfford !== 'boolean' || typeof value.replayed !== 'boolean' ||
      !['RENEWAL', 'UPGRADE', 'SUBSCRIPTION'].includes(value.action)) invalid('锁价报价响应与所选账号或套餐不匹配')
  publicIdentity(value.account, options.account)
  if (value.targetPlanCode !== selectedPlan.planCode || value.targetPlanName !== selectedPlan.planName ||
      !optionalText(value.currentPlanCode) || !optionalText(value.currentPlanName) || !instant(value.expiresAt)) invalid('锁定套餐信息与当前选择不匹配')
  if (options.activePaid || value.currentPlanCode !== null) {
    if (value.currentPlanCode !== options.account.planCode || value.currentPlanName !== options.account.planName) invalid()
  } else if (value.currentPlanName !== null) invalid()
  const amounts = validateAmounts(value, selectedPlan)
  if (value.canAfford !== (amounts.wallet >= amounts.payment)) invalid('钱包余额或报价状态已变化，请重新读取')
  return value
}

export function validateRenewalReceipt(value, intent, accountId) {
  if (!object(value) || !intent) invalid('购买回执不完整；请使用原请求重试核对，不要新建购买')
  if (accountId !== intent.account.id) invalid('购买目标与锁价账号不匹配')
  if (typeof value.account === 'string') {
    if (![intent.account.id, intent.account.login].includes(value.account)) invalid('购买回执账号与本次请求不匹配')
  } else publicIdentity(value.account, intent.account)
  for (const key of ['action', 'creditAmount', 'expiresAt', 'paymentAmount', 'planPrice', 'rewardAmount']) {
    if (value[key] !== intent[key]) invalid('购买回执金额与锁价条款不一致；请使用原请求重试核对')
  }
  renewalCents(value.walletAmount)
  if (!text(value.purchaseId) || !text(value.orderNo) || value.status !== 'SUCCESS' ||
      value.origin !== 'LOCAL_WALLET_PURCHASE' || value.paymentMethod !== 'ACCOUNT_WALLET' ||
      value.externalPayment !== false || !text(value.bindingId) || !revision(value.membershipRevision) ||
      typeof value.replayed !== 'boolean') invalid('购买回执状态不完整；请使用原请求重试核对')
  return value
}

const features = {
  ADMIN_REPLENISHMENT: ['管理员补货', '显示管理员补货账号'],
  AUTO_PROCESS: ['快捷解析', '允许使用快捷解析'],
  FREQUENCY_RANK: ['次数排行', '按投注条数排行'],
  IMAGE_BET: ['图片投注', '处理微信图片投注'],
  ORDER_REVIEW: ['订单核对', '只读核对入库明细'],
  SALESPERSON_VIEW: ['按业务员查看', '数据中心单人筛选'],
  WECHAT_AUTOMATION: ['全自动化', '微信会话采集与自动记账']
}
export const renewalFeatureName = code => features[code]?.[0] || code
export const renewalFeatureDescription = code => features[code]?.[1] || code
