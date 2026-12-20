// Source returns a bare array; older local servers returned { items, total }.
export function normalizeSalespeople(payload, { includeManager = false } = {}) {
  const rows = Array.isArray(payload) ? payload : payload?.items
  if (!Array.isArray(rows)) throw new Error('业务员列表响应格式无效，请重试')
  const ids = new Set()
  const people = rows.map(row => {
    if (!row || typeof row !== 'object' || Array.isArray(row) ||
        !['string', 'number'].includes(typeof row.id) ||
        (typeof row.id === 'number' && !Number.isSafeInteger(row.id)) ||
        String(row.id).trim() === '' || typeof row.name !== 'string' || !row.name.trim()) {
      throw new Error('业务员列表记录无效，请重试')
    }
    const id = String(row.id)
    if (ids.has(id)) throw new Error('业务员列表存在重复记录，请重试')
    ids.add(id)
    return { ...row, id }
  })
  if (includeManager && !ids.has('manager')) {
    people.unshift({ id: 'manager', name: '管理员', shortName: '管理', accountType: 'ADMIN_REPLENISHMENT', synthetic: true })
  }
  return people
}
