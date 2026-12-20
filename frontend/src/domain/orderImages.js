import { playLabel, zodiacs } from './plays.js'
import { dataCenterSettlement } from './dataCenterSettlement.js'
import { workbenchRows } from './workbenchOrders.js'
import { salesRaw } from './orderDisplay.js'

const font = '-apple-system,BlinkMacSystemFont,"PingFang SC","Microsoft YaHei",Arial,sans-serif'
const bodyFont = `16px ${font}`
const textColor = '#30343b', lineColor = '#dfe2e7', headerColor = '#f5f6f8', red = '#e24b52'
const money = value => value == null ? '—' : Number(value).toFixed(2)
const compactMoney = value => Number(Number(value).toFixed(2)).toString()
const activeStatus = status => ['PENDING', 'SETTLED', 'RECORDED'].includes(status)

export function exportCents(value) {
  if (!['string', 'number'].includes(typeof value) || !/^\d{1,12}(?:\.\d{1,2})?$/.test(String(value))) throw new Error('导出金额不完整，请刷新后重试')
  const [whole, fraction = ''] = String(value).split('.')
  const cents = Number(whole) * 100 + Number(fraction.padEnd(2, '0'))
  if (!Number.isSafeInteger(cents)) throw new Error('导出金额超出可精确统计的范围')
  return cents
}
function signedCents(value) {
  if(typeof value!=='string')throw new Error('结算金额必须为精确字符串')
  return value.startsWith('-')?-exportCents(value.slice(1)):exportCents(value)
}

/** Validate the whole aggregate before filtering, then account only for the selected export rows. */
export function prepareSalesReport(payload, { keyword = '', showRebate = true, salesperson = '统计明细', variant = 'detail' } = {}) {
  if (!Array.isArray(payload.rows) || payload.rows.length !== payload.total || new Set(payload.rows.map(row => row.id)).size !== payload.total || payload.rows.some(row => !row.id)) throw new Error('导出单据未完整加载，请重试')
  if (!Array.isArray(payload.details)) throw new Error('导出单据明细未完整加载')
  const details = new Map()
  for (const entry of payload.details) {
    if (details.has(entry.orderId)) throw new Error('导出单据明细重复，请重试')
    details.set(entry.orderId, entry)
  }
  const tokens = keyword.toLowerCase().split(/\s+/).filter(Boolean)
  const rows = workbenchRows(payload.rows, payload).map(row => ({ ...row, displayRaw: salesRaw(row) })).filter(row => tokens.every(token => row.displayRaw.toLowerCase().includes(token))).map(row => ({ ...row, items: details.get(row.id)?.items || [], itemError: details.get(row.id)?.error })).reverse()
  if (!rows.length) throw new Error('当前筛选条件下没有可导出的数据')
  const ids = new Set(), plays = new Map(), wins = new Map()
  let amount = 0, rebate = 0, win = 0, itemRebate = 0, pending = 0, derived = false
  let savedTotal=0,hasSaved=false,savedComplete=true
  for (const row of rows) {
    if (!['PENDING', 'SETTLED', 'ERROR', 'CANCELLED'].includes(row.status)) throw new Error('单据状态不完整')
    if (!activeStatus(row.status)) continue
    if(Object.hasOwn(row,'settlementRead')){
      const receipt=dataCenterSettlement(row.settlementRead);hasSaved=true
      if(row.status!=='SETTLED'||receipt.status!=='SETTLED')throw new Error('已保存结算回执尚未完整核对')
      const originalAmount=Object.hasOwn(row,'accountedAmount')?row.accountedAmount:row.amount
      const originalRebate=Object.hasOwn(row,'accountedRebate')?row.accountedRebate:row.rebate
      if(exportCents(originalAmount)!==exportCents(receipt.money.stake)||exportCents(row.win)!==exportCents(receipt.money.payout)||exportCents(originalRebate)!==exportCents(receipt.money.rebate)||row.settlement!==receipt.money.playerNet)throw new Error('导出金额与已保存结算回执不一致')
      savedTotal+=signedCents(receipt.money.playerNet)
    }else if(row.status==='SETTLED')savedTotal+=exportCents(row.win)+exportCents(row.rebate)-exportCents(row.amount)
    else savedComplete=false
    if (row.itemError || !row.items.length) throw new Error(`第 ${row.id} 条单据明细未完整加载，请重试导出`)
    let rowAmount = 0
    for (const item of row.items) {
      if (!['PENDING', 'SETTLED', 'ERROR', 'CANCELLED'].includes(item.orderStatus)) throw new Error('明细接口缺少订单状态')
      if (!activeStatus(item.orderStatus)) continue
      if (!item.id || ids.has(item.id)) throw new Error('导出明细重复，请刷新列表后重试')
      ids.add(item.id)
      const cents = exportCents(item.amount), itemRate = Number(item.rebateRate), savedRebate = exportCents(item.rebateAmount)
      if (item.rebateRate == null || !Number.isFinite(itemRate) || itemRate < 0 || itemRate > 100) throw new Error('明细返水比例异常')
      if (variant === 'detail' && (item.odds == null || !Number.isFinite(Number(item.odds)))) throw new Error('详情图赔率未完整加载，请重试')
      rowAmount += cents
      const play = playLabel(item.playCode), key = JSON.stringify([play, showRebate ? itemRate : null])
      const group = plays.get(key) || { play, rate: itemRate, amount: 0, rebate: 0 }
      group.amount += cents; group.rebate += showRebate ? savedRebate : 0; plays.set(key, group)
      itemRebate += showRebate ? savedRebate : 0
      if (item.orderStatus === 'SETTLED') {
        const won = exportCents(item.winAmount)
        if (won > 0 || row.settlementRead&&item.resultStatus==='WON') {
          const winner = wins.get(play) || { play, amount: 0, win: 0 }
          winner.amount += cents; winner.win += won; wins.set(play, winner)
        }
      }
    }
    if (rowAmount !== exportCents(row.amount)) throw new Error(`第 ${row.id} 条单据与子项金额不一致，请刷新后重试`)
    amount += rowAmount; rebate += showRebate ? exportCents(row.rebate) : 0
    if (row.status === 'SETTLED') win += exportCents(row.win)
    else pending++
    derived ||= row.rebateDerivedFromSnapshot === true
  }
  if ([...wins.values()].reduce((sum, row) => sum + row.win, 0) !== win) throw new Error('中奖明细与汇总不一致，请刷新后重试')
  if (![amount, rebate, win, itemRebate,savedTotal].every(Number.isSafeInteger)) throw new Error('导出汇总金额超出精度范围')
  return { rows, draws: payload.draws || [], showRebate, salesperson, pending, derived,
    amount: amount / 100, rebate: rebate / 100, win: win / 100, settlement: hasSaved?(savedComplete?savedTotal/100:null):(win + rebate - amount) / 100,
    savedSettlement:hasSaved,
    rebateDifference: (rebate - itemRebate) / 100,
    plays: [...plays.values()].map(row => ({ ...row, amount: row.amount / 100, rebate: row.rebate / 100 })),
    wins: [...wins.values()].map(row => ({ ...row, amount: row.amount / 100, win: row.win / 100 })) }
}

function canvas(width, height) {
  const element = document.createElement('canvas'); element.width = width; element.height = height
  const context = element.getContext('2d')
  if (!context) throw new Error('当前浏览器不支持图片导出')
  return { element, context }
}
function png(element) { return new Promise((resolve, reject) => element.toBlob(blob => blob ? resolve(blob) : reject(new Error('图片生成失败')), 'image/png')) }
function check(signal) { signal?.throwIfAborted() }
function wrap(context, value, width) {
  const lines = []
  for (const paragraph of String(value ?? '').replaceAll('\r', '').split('\n')) {
    const normalized = paragraph.replace(/[\t \u3000]+/g, ' ').trim()
    if (!normalized) continue
    const tokens = (normalized.match(/[A-Za-z0-9.+%\-]+|./gu) || []).flatMap(token => context.measureText(token).width > width ? [...token] : [token])
    let line = ''
    for (const token of tokens) {
      if (line && context.measureText(line + token).width > width) { lines.push(line); line = token } else line += token
    }
    lines.push(line)
  }
  return lines.length ? lines : ['—']
}
function columns(rebate, variant) {
  const cols = rebate
    ? [['sequence', '#', 48], ['raw', '原文', 340], ['amount', '金额', 90], ['situation', '中奖情况', 280], ['win', '中奖', 120], ['rebate', '返水', 100], ['settlement', '结算', 166]]
    : [['sequence', '#', 48], ['raw', '原文', 400], ['amount', '金额', 90], ['situation', '中奖情况', 310], ['win', '中奖', 120], ['settlement', '结算', 176]]
  return cols.filter(([key]) => variant === 'detail' || key !== 'situation').map(([key, label, width]) => ({ key, label, width }))
}
export function situation(row) {
  if (row.status === 'ERROR') return [`解析失败：${row.errorMessage || '未返回失败原因'}`]
  if (row.status === 'CANCELLED') return ['已取消']
  if (row.status === 'PENDING') return ['等待开奖']
  if (row.settlementRead?!row.items.some(item=>item.resultStatus==='WON'):Number(row.win)<=0) return ['未中奖']
  const groups = new Map()
  for (const item of row.items.filter(item => row.settlementRead?item.resultStatus==='WON':Number(item.winAmount)>0)) {
    const key = JSON.stringify([item.playCode, row.settlementRead?item.settlementOdds:item.odds, item.amount])
    const group = groups.get(key) || { item, selections: [], count: 0 }
    group.selections.push(item.selectionText || item.label || String(item.betNumber ?? '—')); group.count++; groups.set(key, group)
  }
  return [...groups.values()].map(({ item, selections, count }) => `${playLabel(item.playCode)}：${selections.join('、')}｜下注 ${compactMoney(item.amount)} × ${count}｜赔率 ${row.settlementRead?item.settlementOdds:item.odds}${row.settlementRead||item.oddsB==null?'':` / ${item.oddsB}`}`)
}
function box(context, x, y, width, height, fill = '#fff') {
  context.fillStyle = fill; context.fillRect(x, y, width, height); context.strokeStyle = lineColor; context.lineWidth = 1; context.strokeRect(x, y, width, height)
}
function cellText(context, text, x, y, width, height, align = 'right', color = textColor) {
  context.font = bodyFont; context.fillStyle = color; context.textAlign = align; context.textBaseline = 'middle'
  context.fillText(String(text), align === 'left' ? x + 10 : align === 'center' ? x + width / 2 : x + width - 10, y + height / 2)
}
function settlement(value) { return value==null?'结算待核对':value > 0 ? `庄亏-${money(value)}` : value < 0 ? `庄赢+${money(-value)}` : '庄平0.00' }
function rowValue(row, key, showRebate) {
  if (key === 'amount') return compactMoney(row.amount)
  if (key === 'rebate') return money(row.rebate)
  if (key === 'win') return row.status === 'SETTLED' ? money(row.win) : '—'
  if(row.settlementRead)return row.settlementRead.status==='SETTLED'?row.settlementRead.money.playerNet:'—'
  return row.status === 'SETTLED' ? money(Number(row.win) - Number(row.amount) + (showRebate ? Number(row.rebate) : 0)) : ({ PENDING: '待结算', ERROR: '解析错误', CANCELLED: '已取消' })[row.status]
}
function drawHeader(context, draws, width) {
  const redNumbers = new Set([1, 2, 7, 8, 12, 13, 18, 19, 23, 24, 29, 30, 34, 35, 40, 45, 46])
  const blueNumbers = new Set([3, 4, 9, 10, 14, 15, 20, 25, 26, 31, 36, 37, 41, 42, 47, 48])
  for (const [index, market] of ['MACAU', 'HONGKONG'].entries()) {
    const draw = draws.find(row => row.lotteryCode === market), x = 18 + index * width / 2, title = market === 'MACAU' ? '澳门' : '香港'
    context.font = bodyFont; context.fillStyle = textColor; context.textAlign = 'left'; context.textBaseline = 'middle'
    if (!draw) { context.fillText(`${title}开奖信息暂不可用`, x, 80); continue }
    const numbers = [...draw.numbers, draw.special].filter(number => number != null)
    const drawn = numbers.length === 7 && new Set(numbers).size === 7
    const date = draw.drawAt ? String(draw.drawAt).slice(0, 10) : ''
    context.fillText(`${title} ${draw.issueNumber}期 · ${date}${drawn ? '' : draw.status === 'CLOSED' ? ' · 已关盘 · 待开奖' : ' · 待开奖'}`, x, 68)
    if (!drawn) continue
    let offset = x
    for (const [i, number] of numbers.entries()) {
      if (i === 6) { context.fillStyle = textColor; context.fillText('+', offset, 100); offset += 20 }
      context.fillStyle = redNumbers.has(number) ? '#d93943' : blueNumbers.has(number) ? '#2468c9' : '#138550'
      const year = Number(draw.issueNumber.slice(0, 4)), zodiac = Array.isArray(draw.winningNumbers)
        ? draw.winningNumbers.find(row => Number(row.number) === Number(number))?.zodiac || ''
        : zodiacs[((year - 4 - (number - 1)) % 12 + 12) % 12]
      const label = `${String(number).padStart(2, '0')}${zodiac}`; context.fillText(label, offset, 100); offset += context.measureText(label).width + 20
    }
  }
}

export async function renderSalesImage(report, variant = 'detail', signal) {
  check(signal)
  const cols = columns(report.showRebate, variant), width = cols.reduce((sum, col) => sum + col.width, 0)
  const { context: measure } = canvas(1, 1); measure.font = bodyFont
  const rawWidth = cols.find(col => col.key === 'raw').width - 20, situationWidth = (cols.find(col => col.key === 'situation')?.width || 20) - 20
  const rows = report.rows.map(row => {
    const raw = wrap(measure, row.displayRaw ?? row.rawText, rawWidth), explanation = situationWidth > 0 ? situation(row).flatMap(line => wrap(measure, line, situationWidth)) : []
    return { row, raw, explanation, height: Math.max(44, 14 + raw.length * 20, 14 + explanation.length * 20) }
  })
  const leftWidth = Math.round(width * 644 / 1144), rightWidth = width - leftWidth - 20, nameWidth = Math.round(leftWidth * .28)
  const notes = [`总金额 ${money(report.amount)}${report.showRebate ? ` · 返水合计 ${money(report.rebate)}` : ''}`]
  for (const group of report.plays) {
    const near = Math.abs(Number((group.amount * group.rate / 100).toFixed(2)) - group.rebate) >= .005
    notes.push(report.showRebate ? `${group.play}：总金额 ${compactMoney(group.amount)} × ${compactMoney(group.rate)}% ${near ? '≈' : '='} ${money(group.rebate)}${near ? '（逐项取整汇总）' : ''}` : `${group.play}：总金额 ${compactMoney(group.amount)}`)
  }
  if (!report.plays.length) notes.push('暂无有效记录')
  if (report.showRebate) {
    notes.push('返水金额按各子项汇总')
    if (report.rebateDifference) notes.push(`订单与子项返水尾差：${money(report.rebateDifference)}（合计以订单为准）`)
    if (report.derived) notes.push('历史手工单返水按原单保存参数计算')
  }
  if (report.savedSettlement)notes.push('结算读取已保存净额，隐藏退水列不改变结算')
  if (report.pending) notes.push(report.savedSettlement?`含 ${report.pending} 条待结算单，结算合计待核对`:`含 ${report.pending} 条待结算单，汇总为当前展示差额`)
  const noteLines = notes.flatMap(line => wrap(measure, line, leftWidth - nameWidth - 40))
  measure.font = `28px ${font}`
  const nameLines = wrap(measure, report.salesperson, nameWidth)
  const noteHeight = Math.max(noteLines.length * 26, nameLines.length * 34)
  const footerHeight = Math.max(40 + noteHeight + 16, 40 + Math.max(1, report.wins.length) * 42)
  const tableHeight = 40 + rows.reduce((sum, row) => sum + row.height, 0) + 46
  const height = 132 + tableHeight + 20 + footerHeight + 48, scale = Math.min(2, 30000 / height)
  const { element, context } = canvas(Math.max(1, Math.round((width + 16) * scale)), Math.max(1, Math.round(height * scale)))
  context.scale(scale, scale); context.fillStyle = '#fff'; context.fillRect(0, 0, width + 16, height)
  drawHeader(context, report.draws, width)
  let y = 132, x = 8
  for (const col of cols) { box(context, x, y, col.width, 40, headerColor); cellText(context, col.label, x, y, col.width, 40, ['raw', 'situation'].includes(col.key) ? 'left' : ['sequence', 'amount', 'settlement'].includes(col.key) ? 'center' : 'right'); x += col.width }
  y += 40
  for (const [index, layout] of rows.entries()) {
    check(signal); x = 8
    for (const col of cols) {
      box(context, x, y, col.width, layout.height, layout.row.status === 'ERROR' ? '#fffafb' : '#fff')
      if (['raw', 'situation'].includes(col.key)) {
        const lines = col.key === 'raw' ? layout.raw : layout.explanation
        context.fillStyle = textColor; context.font = bodyFont; context.textAlign = 'left'; context.textBaseline = 'alphabetic'
        const top = y + (layout.height - lines.length * 20) / 2 + 15
        lines.forEach((line, i) => context.fillText(line, x + 10, top + i * 20))
      } else cellText(context, col.key === 'sequence' ? index + 1 : rowValue(layout.row, col.key, report.showRebate), x, y, col.width, layout.height, ['sequence', 'amount', 'settlement'].includes(col.key) ? 'center' : 'right', col.key === 'win' && Number(layout.row.win) > 0 ? red : textColor)
      x += col.width
    }
    y += layout.height
  }
  const labelWidth = cols.filter(col => ['sequence', 'raw'].includes(col.key)).reduce((sum, col) => sum + col.width, 0)
  box(context, 8, y, labelWidth, 46); cellText(context, `全部汇总（共 ${rows.length} 条）`, 8, y, labelWidth, 46)
  x = 8 + labelWidth
  for (const col of cols.filter(col => !['sequence', 'raw'].includes(col.key))) {
    box(context, x, y, col.width, 46)
    const value = col.key === 'amount' ? compactMoney(report.amount) : col.key === 'rebate' ? money(report.rebate) : col.key === 'win' ? money(report.win) : col.key === 'settlement' ? settlement(report.settlement) : ''
    cellText(context, value, x, y, col.width, 46, ['amount', 'settlement'].includes(col.key) ? 'center' : 'right', col.key === 'win' && report.win > 0 ? red : textColor); x += col.width
  }
  y += 66
  context.fillStyle = headerColor; context.fillRect(8, y, leftWidth, 40)
  cellText(context, report.showRebate ? '各玩法总金额及返水明细' : '各玩法总金额', 8, y, leftWidth, 40, 'left')
  context.font = bodyFont; context.fillStyle = textColor; context.textAlign = 'left'; context.textBaseline = 'middle'
  noteLines.forEach((line, i) => context.fillText(line, 18, y + 56 + i * 26))
  const winCols = [['中奖玩法', rightWidth - 240], ['中奖项金额', 110], ['中奖金额', 130]]; x = 28 + leftWidth
  for (const [label, cellWidth] of winCols) { box(context, x, y, cellWidth, 40, headerColor); cellText(context, label, x, y, cellWidth, 40, label === '中奖玩法' ? 'left' : 'right'); x += cellWidth }
  report.wins.forEach((row, i) => {
    x = 28 + leftWidth
    for (const [j, [, cellWidth]] of winCols.entries()) { box(context, x, y + 40 + i * 42, cellWidth, 42); cellText(context, [row.play, compactMoney(row.amount), money(row.win)][j], x, y + 40 + i * 42, cellWidth, 42, j === 0 ? 'left' : 'right', j === 2 ? red : textColor); x += cellWidth }
  })
  if (!report.wins.length) cellText(context, '暂无中奖记录', 28 + leftWidth, y + 40, rightWidth, 42, 'left', '#8b929c')
  context.font = `28px ${font}`; context.fillStyle = '#18a9d6'; context.textAlign = 'right'; context.textBaseline = 'middle'
  nameLines.forEach((line, i) => context.fillText(line, 8 + leftWidth - 10, y + 40 + (noteHeight - nameLines.length * 34) / 2 + 17 + i * 34))
  check(signal); const blob = await png(element); check(signal)
  return blob
}

export async function renderStatisticsImages(rows, summary, showRebate = true, signal) {
  if (!rows.length) throw new Error('当前没有可导出的订单')
  const pages = Math.ceil(rows.length / 250), results = []
  for (let page = 0; page < pages; page++) {
    check(signal)
    const subset = rows.slice(page * 250, (page + 1) * 250), { element, context } = canvas(1500, 150 + 34 * (subset.length + 1))
    context.fillStyle = '#fff'; context.fillRect(0, 0, element.width, element.height)
    context.fillStyle = '#1f2937'; context.font = 'bold 25px sans-serif'; context.fillText('统计明细', 24, 38)
    context.font = '16px sans-serif'; context.fillText(`金额 ${money(summary.amount)}${showRebate ? `　退水 ${money(summary.rebate)}` : ''}　中奖 ${money(summary.win)}　结算 ${money(summary.settlement)}　共 ${rows.length} 条　${page + 1}/${pages} 页`, 24, 74)
    const cols = [['#', 24, 60], ['期号', 84, 150], ['业务员', 234, 130], ['处理时间', 364, 120], ['原文', 484, showRebate ? 650 : 760], ['金额', showRebate ? 1134 : 1244, 110], ...(showRebate ? [['退水', 1244, 110]] : []), ['中奖', 1354, 120]]
    context.fillStyle = '#f2f5f8'; context.fillRect(16, 104, 1468, 34); context.fillStyle = '#000'; context.font = 'bold 15px sans-serif'
    cols.forEach(([label, x]) => context.fillText(label, x, 126)); context.font = '15px sans-serif'
    subset.forEach((row, index) => {
      const y = 104 + 34 * (index + 1)
      if (index % 2) { context.fillStyle = '#fafbfc'; context.fillRect(16, y, 1468, 34) }
      const values = [rows.length - (page * 250 + index), `${row.lotteryCode === 'MACAU' ? '澳' : '港'}${row.issueNumber}`, row.salespersonName, row.createdAt, row.rawText || row.selectionText,
        money(row.totalAmount), ...(showRebate ? [money(row.rebateAmount)] : []), row.status === 'SETTLED' ? money(row.winAmount) : '—']
      cols.forEach(([, x, width], i) => {
        const original = String(values[i] ?? '').replace(/\s+/g, ' '), chars = [...original]
        let low=0,high=chars.length
        while(low<high){const mid=Math.ceil((low+high)/2),candidate=chars.slice(0,mid).join('')+(mid<chars.length?'…':'');if(context.measureText(candidate).width<=width-12)low=mid;else high=mid-1}
        const text = chars.slice(0,low).join('') + (low < chars.length ? '…' : '')
        context.fillStyle = '#000'; context.fillText(text, x, y + 22)
      })
    })
    results.push({ name: `统计明细-${page + 1}.png`, blob: await png(element) })
  }
  check(signal); return results
}

export function downloadFile(name, blob) {
  const url = URL.createObjectURL(blob), anchor = document.createElement('a')
  anchor.href = url; anchor.download = name; anchor.click(); setTimeout(() => URL.revokeObjectURL(url), 1000)
}
