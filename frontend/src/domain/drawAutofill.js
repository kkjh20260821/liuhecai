import {sourceSnapshot} from './lotterySources.js'

/** Only the selected market/issue/date may supply numbers; next-issue metadata is never a result. */
export function collectedDraw(row, sources, now = Date.now()) {
  if (row.winningNumbers.length === 7) return {numbers: row.winningNumbers.map(ball => String(ball.number).padStart(2, '0')), source: '已保存的本期开奖结果'}
  if (Date.parse(row.drawAt) > now) return null
  const matches = []
  for (const log of sources.logs) {
    if (log.purpose !== 'SYNC' || !['COMPLETE', 'SYNCED'].includes(log.status) || !log.snapshot) continue
    let snapshot
    try { snapshot = sourceSnapshot(JSON.parse(log.snapshot)) } catch { continue }
    if (snapshot.lotteryCode !== row.lotteryCode || snapshot.drawnIssueNumber !== row.issueNumber || snapshot.drawDate !== row.businessDate) continue
    matches.push({numbers: snapshot.winningNumbers.map(ball => String(ball.number).padStart(2, '0')), source: log.sourceName})
  }
  if (!matches.length) return null
  const signature = value => [...value.numbers.slice(0, 6)].sort().join(',')+'+'+value.numbers[6]
  if (matches.some(value => signature(value) !== signature(matches[0]))) throw new Error('本期采集记录存在不同开奖号码，请先核对数据源')
  return matches[0]
}
