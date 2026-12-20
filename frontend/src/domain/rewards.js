export function organizationRows(organization) {
  const root = organization.self, children = new Map(), ids = new Set([root.id])
  for (const row of organization.items) {
    if (ids.has(row.id)) throw new Error('组织结构包含重复账号，请刷新重试')
    ids.add(row.id)
    if (!children.has(row.parentId)) children.set(row.parentId, [])
    children.get(row.parentId).push(row)
  }
  const stack = (children.get(root.id) || []).map(row => ({ row, level: 1, parent: root })).reverse()
  const result = []
  while (stack.length) {
    const { row, level, parent } = stack.pop()
    result.push({ ...row, level, parentLogin: parent.login, directChildren: (children.get(row.id) || []).length })
    for (const child of [...(children.get(row.id) || [])].reverse()) stack.push({ row: child, level: level + 1, parent: row })
  }
  if (result.length !== organization.items.length) throw new Error('组织结构关系不完整，请刷新重试')
  return result
}

const account = row => row && ['id', 'login', 'displayName'].every(key => typeof row[key] === 'string')
const pagination = data => Number.isInteger(data.page) && data.page > 0 && Number.isInteger(data.pages) && data.pages >= data.page && Number.isInteger(data.total) && data.total >= 0
export function validateRewardsResponse(tab, data) {
  let valid = data && typeof data === 'object' && Array.isArray(data.items)
  if (tab === 'invite') valid &&= account(data.self) && data.items.every(account) && pagination(data) && data.summary && data.counts && ['all','trial','paid','expired'].every(key => Number.isInteger(data.counts[key]))
  else if (tab === 'rebates') {
    valid &&= account(data.self) && data.items.every(account) && Number.isInteger(data.directCount) && data.total === data.items.length
    valid &&= Array.isArray(data.nodes) && data.nodes.length === data.items.length && Number.isFinite(Number(data.ownRate)) && Number.isInteger(data.totalCount) && data.totalCount === data.items.length
    valid &&= rateCents(data.self.rewardRate) !== null && data.items.every(row => rateCents(row.rewardRate) !== null && (!('editable' in row) || typeof row.editable === 'boolean'))
    if (valid) organizationRows(data)
  } else valid &&= pagination(data) && data.items.every(row => row && typeof row.id === 'string' && typeof row.type === 'string')
  if (!valid) throw new Error('邀请奖励信息格式不完整，请重试')
  return data
}

export function membershipLabel(row) {
  if (row.status === 'DISABLED') return '已停用'
  return { TRIAL: '试用中', EXPIRED: '已过期', DEMO: '本地演示', PAID: '已付费/正式' }[row.membershipStatus] || '待核对'
}
export function invitationPlan(row) {
  return row.planName || ({ TRIAL: '试用', DEMO: '演示套餐' })[row.membershipStatus] || '—'
}

const invitationError = () => new Error('邀请账号列表不完整，请刷新重试')
const invitationClasses = new Map([['TRIAL','trial'],['EXPIRED','expired'],['PAID','paid'],['DEMO','paid']])
const invitationClass = row => invitationClasses.get(row.membershipStatus)
export function invitationSnapshot(raw, query = {}, expectedOwner) {
  if (!raw || raw.complete !== true || !account(raw.self) || !Array.isArray(raw.items) || !raw.summary || typeof raw.summary !== 'object' || Array.isArray(raw.summary)) throw invitationError()
  if (expectedOwner !== undefined && raw.self.id !== expectedOwner) throw invitationError()
  if (!Number.isSafeInteger(raw.summary.invitedCount) || raw.summary.invitedCount < 0 || raw.items.length !== raw.summary.invitedCount + 1) throw invitationError()
  const ids = new Set()
  for (const row of raw.items) {
    if (!account(row) || !row.id || !row.login || !Number.isSafeInteger(row.revision) || row.revision < 1 || !invitationClass(row) || ids.has(row.id) || row.id !== raw.self.id && row.parentId !== raw.self.id || row.status === 'DELETED') throw invitationError()
    ids.add(row.id)
  }
  const own = raw.items.find(row => row.id === raw.self.id)
  if (!own || ['id','login','displayName','parentId','membershipStatus','revision'].some(key => own[key] !== raw.self[key])) throw invitationError()
  const allItems = raw.items.map(row => ({ ...row })), counts = { all:allItems.length, trial:0, paid:0, expired:0 }
  for (const row of allItems) counts[invitationClass(row)]++
  return invitationPage({ self:{ ...raw.self }, summary:{ ...raw.summary }, allItems, counts }, query)
}
export function invitationPage(snapshot, query = {}) {
  const { page:requestedPage = 1, status = 'all', keyword = '' } = query
  if (!Array.isArray(snapshot?.allItems) || !Number.isInteger(requestedPage) || requestedPage < 1 || !['all','trial','paid','expired'].includes(status) || typeof keyword !== 'string') throw invitationError()
  const needle = keyword.toLowerCase(), rows = snapshot.allItems.filter(row => (status === 'all' || invitationClass(row) === status) && `${row.login} ${row.displayName} ${row.remark ?? ''}`.toLowerCase().includes(needle))
  const pages = Math.max(1, Math.ceil(rows.length / 10)), page = Math.min(requestedPage, pages)
  return { ...snapshot, items:rows.slice((page - 1) * 10, page * 10), total:rows.length, pages, page, query:{ status, keyword } }
}

const rateCents = value => {
  if (!['string', 'number'].includes(typeof value) || !/^\d{1,3}(?:\.\d{1,2})?$/.test(String(value))) return null
  const [whole, fraction = ''] = String(value).split('.'), cents = Number(whole) * 100 + Number(fraction.padEnd(2, '0'))
  return cents <= 10000 ? cents : null
}
export function canEditRebate(organization, row) {
  const ceiling = rateCents(organization?.self?.rewardRate), current = rateCents(row?.rewardRate)
  return ceiling !== null && current !== null && ceiling > current && row.parentId === organization.self.id &&
    Number.isInteger(row.revision) && row.revision > 0 && (!('editable' in row) || row.editable === true)
}
export function validateRebateIncrease(organization, row, value) {
  if (!canEditRebate(organization, row)) throw new Error('该节点当前不可调整返利比例，请刷新组织结构')
  const cents = rateCents(value), current = rateCents(row.rewardRate), ceiling = rateCents(organization.self.rewardRate)
  if (cents === null) throw new Error('请输入有效的返利比例，最多两位小数')
  if (cents <= current) throw new Error(`返利比例只能上调，新比例必须大于当前的 ${(current / 100).toFixed(2)}%`)
  if (cents > ceiling) throw new Error(`返利比例不能超过你的可分配比例 ${(ceiling / 100).toFixed(2)}%`)
  return cents / 100
}

const rewardError = () => new Error('邀请奖励信息格式不完整，请重试')
const cash = value => (typeof value === 'number' && Number.isFinite(value) || typeof value === 'string') && /^-?\d+(?:\.\d{1,2})?$/.test(String(value)) && Math.abs(Number(value)) <= Number.MAX_SAFE_INTEGER / 100
const localDebits = new Set(['SUBSCRIPTION_PURCHASE', 'RENEWAL_PAYMENT', 'DOWNLINE_TRANSFER_OUT', 'ADMIN_DEBIT'])
const absoluteCash = value => { const [whole, fraction = ''] = String(value).replace(/^-/, '').split('.'); return whole + '.' + fraction.padEnd(2, '0') }

// Source rows carry a signed amount; existing local events carry an absolute
// amount plus type. Normalize the display without changing either ledger.
export function normalizeRewardEntry(row) {
  if (!row || typeof row !== 'object' || Array.isArray(row)) throw rewardError()
  const source = typeof row.entryType === 'string'
  const type = source ? row.entryType : row.type
  if (!['string', 'number'].includes(typeof row.id) || !String(row.id).trim() || typeof row.id === 'number' && !Number.isSafeInteger(row.id) || typeof type !== 'string' || !type || !cash(row.amount) || typeof row.createdAt !== 'string' || !Number.isFinite(Date.parse(row.createdAt))) throw rewardError()
  if (source && (typeof row.title !== 'string' || !row.title)) throw rewardError()
  for (const key of ['balanceBefore', 'balanceAfter']) if (row[key] != null && !cash(row[key])) throw rewardError()
  for (const key of ['title', 'sourceAccount', 'ownerAccount', 'planName', 'orderNo', 'referenceId', 'transferRecipientAccount', 'transferSourceAccount']) if (row[key] != null && typeof row[key] !== 'string') throw rewardError()
  const value = Number(row.amount)
  if (!source && value < 0) throw rewardError()
  return { ...row, id: String(row.id), type, amount: absoluteCash(row.amount),
    direction: source ? (value > 0 ? '+' : '−') : localDebits.has(type) ? '−' : '+',
    description: source ? (row.sourceAccount ? '来源：' + row.sourceAccount : '') : typeof row.description === 'string' ? row.description : '' }
}

export function rewardSnapshot(entries, requestedPage = 1, walletAmount) {
  if (!Array.isArray(entries) || !Number.isInteger(requestedPage) || requestedPage < 1) throw rewardError()
  const rows = entries.map(normalizeRewardEntry)
  if (new Set(rows.map(row => row.id)).size !== rows.length) throw rewardError()
  return rewardPage({ allItems: rows, walletAmount }, requestedPage)
}

export function rewardPage(snapshot, requestedPage) {
  if (!Array.isArray(snapshot?.allItems) || !Number.isInteger(requestedPage) || requestedPage < 1) throw rewardError()
  const pages = Math.max(1, Math.ceil(snapshot.allItems.length / 10)), page = Math.min(requestedPage, pages)
  return { ...snapshot, total: snapshot.allItems.length, pages, page, items: snapshot.allItems.slice((page - 1) * 10, page * 10) }
}

export function rewardWallet(listing) {
  const amount = listing?.summary?.walletAmount ?? listing?.walletAmount
  if (!cash(amount) || Number(amount) < 0) throw new Error('钱包余额信息不完整，请重试')
  return absoluteCash(amount)
}

export function rewardTitle(row) {
  return row.title || ({ REBATE:'下级返利', REFERRAL_REWARD:'下级付费奖励', CONSUMPTION_REBATE:'消费返利', DEMO_CREDIT:'模拟入账', ADMIN_RECHARGE:'管理员上分', ADMIN_DEBIT:'管理员下分', SUBSCRIPTION_PURCHASE:'套餐续费', RENEWAL_PAYMENT:'套餐开通/续费', DOWNLINE_TRANSFER_OUT:'转给直属下级', DOWNLINE_TRANSFER_IN:'上级转入' })[row.type] || '其他流水'
}

export function rewardExplanation(row) {
  if (!row.entryType) return row.description || rewardTitle(row)
  const amount = absoluteCash(row.amount), source = row.sourceAccount, owner = row.ownerAccount, plan = row.planName || '套餐'
  if (row.type === 'REFERRAL_REWARD' && source) return `${source} 产生了一笔 ${plan}付费，你按上下级比例差额获得 ¥${amount} 奖励。`
  if (row.type === 'CONSUMPTION_REBATE') return `你使用自己的钱包购买了 ${plan}，按分配给你的返利比例获得 ¥${amount} 消费返利。`
  if (row.type === 'RENEWAL_PAYMENT' && source) return `你的奖励钱包为 ${source} 支付了 ¥${amount} 套餐费用；如果同单存在差额返佣，会以另一笔正数奖励流水返还。`
  if (row.type === 'ADMIN_RECHARGE' && source && owner) return `管理员 ${source} 给 ${owner} 钱包上分 ¥${amount}，余额相应增加。`
  if (row.type === 'ADMIN_DEBIT' && source && owner) return `管理员 ${source} 从 ${owner} 钱包下分 ¥${amount}，余额相应减少。`
  if (row.type === 'DOWNLINE_TRANSFER_OUT' && (row.transferRecipientAccount || source)) return `你向直属下级 ${row.transferRecipientAccount || source} 转出 ¥${amount}。`
  if (row.type === 'DOWNLINE_TRANSFER_IN' && (row.transferSourceAccount || source)) return `直属上级 ${row.transferSourceAccount || source} 向你的钱包转入 ¥${amount}。`
  return rewardTitle(row)
}

// These are presentation formulas using returned order fields. Missing fields
// do not become zero, and a wallet event alone is never treated as an order.
export function rewardCalculation(row) {
  if (typeof row.orderNo !== 'string' || !row.orderNo || !cash(row.grossAmount)) return null
  const money = key => (String(row[key]).startsWith('-') ? '-' : '') + absoluteCash(row[key]), rate = key => cash(row[key]) && Number(row[key]) >= 0 && Number(row[key]) <= 100
  let formula
  if (row.type === 'REFERRAL_REWARD') {
    if (!rate('parentRewardRate') || !rate('childRewardRate') || !cash(row.rewardAmount)) return null
    formula = `¥${money('grossAmount')} × (${Number(row.parentRewardRate).toFixed(2)}% − ${Number(row.childRewardRate).toFixed(2)}%) ＝ 奖励 ¥${money('rewardAmount')}`
  } else if (row.type === 'CONSUMPTION_REBATE') {
    if (!rate('childRewardRate') || !cash(row.selfRebateAmount)) return null
    formula = `¥${money('grossAmount')} × ${Number(row.childRewardRate).toFixed(2)}% ＝ 消费返利 ¥${money('selfRebateAmount')}`
  } else {
    const key = cash(row.selfRebateAmount) && Number(row.selfRebateAmount) > 0 ? 'selfRebateAmount' : 'rewardAmount'
    if (!cash(row[key]) || !cash(row.netAmount)) return null
    formula = `钱包实付 ¥${money('grossAmount')} − 返利 ¥${money(key)} ＝ 实际成本 ¥${money('netAmount')}`
  }
  const credit = cash(row.creditAmount) && Number(row.creditAmount) > 0 && cash(row.planPrice)
    ? `套餐原价 ¥${money('planPrice')} − 旧套餐剩余价值 ¥${money('creditAmount')} ＝ 钱包实付 ¥${money('grossAmount')}` : ''
  return { orderNo: row.orderNo, formula, credit }
}
