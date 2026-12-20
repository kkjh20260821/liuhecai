// Current SalesView prioritizes the visible group of four pages, then merges in page order.
export function refreshGroups(count, visiblePage = 1) {
  if (!Number.isSafeInteger(count) || count < 1 || count > 1000000) throw new Error('刷新页数无效')
  const current = Number.isSafeInteger(visiblePage) ? Math.max(1, Math.min(count, visiblePage)) : 1
  const priority = Math.floor((current - 1) / 4) * 4 + 1
  const starts = Array.from({length: Math.ceil(count / 4)}, (_, i) => i * 4 + 1)
  return [priority, ...starts.filter(start => start !== priority)].map(start =>
    Array.from({length: Math.min(4, count - start + 1)}, (_, i) => start + i))
}

function changed() {
  const error = new Error('单据分页内容已变化，请稍后刷新')
  error.code = 'WORKBENCH_REFRESH_CHANGED'
  return error
}
const signature = data => JSON.stringify([data.viewRevision, data.total, data.visibleTotal, data.viewLimit, data.viewLimited, data.summary])

export async function collectPriorityRefresh(count, visiblePage, readPage, signal) {
  const results = new Map(), groups = refreshGroups(count, visiblePage)
  let first, maximum = count
  for (const group of groups) {
    signal?.throwIfAborted()
    const requested = group.filter(page => page <= maximum)
    const pages = await Promise.all(requested.map(async page => {
      signal?.throwIfAborted()
      const result = await readPage(page)
      signal?.throwIfAborted()
      if (!result || result.page !== page || !Array.isArray(result.items) || typeof result.viewRevision !== 'string' || !result.viewRevision
          || !Number.isSafeInteger(result.total) || result.total < 0 || !Number.isSafeInteger(result.visibleTotal) || result.visibleTotal < 0
          || result.visibleTotal > result.total || typeof result.hasMore !== 'boolean' || !result.summary) throw new Error('单据分页响应不完整，请刷新后重试')
      return result
    }))
    for (const result of pages) {
      first ??= result
      if (signature(result) !== signature(first)) throw changed()
      maximum = Math.min(count, Math.max(1, Math.ceil(first.visibleTotal / 50)))
      results.set(result.page, result)
    }
  }
  signal?.throwIfAborted()
  const ordered = Array.from({length: maximum}, (_, i) => results.get(i + 1))
  if (ordered.some(page => !page)) throw changed()
  const ids = new Set()
  for (const page of ordered) {
    const expected = Math.max(0, Math.min(50, first.visibleTotal - (page.page - 1) * 50))
    if (page.items.length !== expected || page.hasMore !== (page.page * 50 < first.visibleTotal)) throw changed()
    for (const row of page.items) {
      if (!row?.id || ids.has(row.id)) throw changed()
      ids.add(row.id)
    }
  }
  return {pages: ordered, metadata: ordered.at(-1)}
}

export function visibleWorkbenchPage(table, maximum) {
  if (!table) return 1
  let owner = table
  while (owner && !(['auto', 'scroll'].includes(getComputedStyle(owner).overflowY) && owner.scrollHeight > owner.clientHeight)) owner = owner.parentElement
  const bounds = owner ? owner.getBoundingClientRect() : {top: 0, bottom: innerHeight}
  const top = Math.max(0, bounds.top), bottom = Math.min(innerHeight, bounds.bottom)
  const rows = table.querySelectorAll('tbody tr')
  for (let index = 0; index < rows.length; index++) {
    const rect = rows[index].getBoundingClientRect()
    if (rect.bottom > top && rect.top < bottom) return Math.min(maximum, Math.floor(index / 50) + 1)
  }
  return 1
}
