import { dataCenterSettlement } from './dataCenterSettlement.js'
import { orderValue, salesRaw } from './orderDisplay.js'

export function orderQuery(context, page = 1, pageSize = 50) {
  return new URLSearchParams({ lotteryCode: context.lotteryCode, issueNumber: context.issueNumber,
    ...(context.periodScope ? { periodScope: context.periodScope } : {}),
    salespersonId: context.salespersonId || '', allSalespeople: context.salespersonId ? 'false' : 'true',
    keyword: context.keyword || '', status: context.status || '', page: String(page), pageSize: String(pageSize) }).toString()
}

export async function collectOrderPages(readPage) {
  const rows = [], ids = new Set()
  let first
  for (let page = 1; ; page++) {
    const result = await readPage(page, 200)
    first ??= result
    if (!result.viewRevision || result.viewRevision !== first.viewRevision || result.total !== first.total || result.visibleTotal !== first.visibleTotal) {
      throw new Error('可查看范围已变化，请刷新后重新导出')
    }
    if (result.page !== page || !Array.isArray(result.items) || (result.hasMore && !result.items.length)) throw new Error('订单分页不完整，请刷新后重试')
    for (const row of result.items) {
      if (!row.id || ids.has(row.id)) throw new Error('订单分页重复，请刷新后重试')
      ids.add(row.id); rows.push(row)
    }
    if (!result.hasMore) break
    if (rows.length >= first.visibleTotal) throw new Error('订单分页数量不一致，请刷新后重试')
  }
  if (rows.length !== first.visibleTotal) throw new Error('订单分页不完整，请刷新后重试')
  return { rows, summary: first.summary, viewRevision: first.viewRevision }
}

export function salesOrdersCsv(rows, summary, showRebate = true) {
  const headers = ['业务员','期号','原文','金额',...(showRebate?['退水']:[]),'中奖','结算','','中奖玩法','金额','中奖金额','','全部汇总：','']
  const totals = [['金额',summary.amount],...(showRebate?[['退水',summary.rebate??'—']]:[]),['中奖',summary.win??'—'],['结算',summary.settlement??'—']]
  const lines = [headers], ordered = [...rows].reverse()
  for(let index=0;index<Math.max(ordered.length,totals.length);index++) {
    const row=ordered[index]
    const settled=row?.status==='SETTLED'&&row.winAmount!=null
    let result=settled?(Number(row.winAmount)-Number(row.totalAmount)+(showRebate?Number(row.rebateAmount||0):0)).toFixed(2):'—'
    if(row&&Object.hasOwn(row,'settlementRead')){
      const receipt=dataCenterSettlement(row.settlementRead)
      if(receipt.status==='SETTLED'&&(row.status!=='SETTLED'||String(row.totalAmount)!==receipt.money.stake||String(row.winAmount)!==receipt.money.payout||String(row.rebateAmount)!==receipt.money.rebate))throw new Error('导出金额与已保存结算回执不一致')
      result=receipt.status==='SETTLED'?receipt.money.playerNet:'—'
    }
    const values=row?[row.salespersonName,`${row.issueNumber} (${row.lotteryCode==='MACAU'?'澳':'港'})`,salesRaw(row).replace(/\s+/g,' ').trim(),orderValue(row,'amount'),
      ...(showRebate?[orderValue(row,'rebate')??'—']:[]),row.winAmount??'—',result,'','','','','',...(totals[index]||['',''])]:[...Array(headers.length-2).fill(''),...(totals[index]||['',''])]
    lines.push(values)
  }
  return '\ufeff'+lines.map(line=>line.map(csvCell).join(',')).join('\r\n')
}

export function csvCell(value) {
  let text = String(value ?? '')
  if (typeof value !== 'number' && /^\s*[=+\-@]/.test(text)) text = "'" + text
  return `"${text.replaceAll('"', '""')}"`
}

export function ordersCsv(rows, summary, showRebate = true) {
  const output = [['#', '期号', '业务员', '处理时间', '原文', '金额', ...(showRebate ? ['退水'] : []), '中奖']]
  rows.forEach((row, index) => output.push([rows.length-index,
    `${row.lotteryCode === 'HONGKONG' ? '港' : '澳'}${row.issueNumber}`, row.salespersonName,
    row.createdAt, row.rawText || row.selectionText, row.totalAmount,
    ...(showRebate ? [row.rebateAmount ?? '—'] : []), row.winAmount ?? '—']))
  output.push(['合计', '', '', '', '', summary.amount, ...(showRebate ? [summary.rebate ?? '—'] : []), summary.win ?? '—'])
  output.push(['结算金额', summary.settlement ?? '—'], ['记录数', rows.length])
  return '\ufeff' + output.map(row => row.map(csvCell).join(',')).join('\r\n')
}
