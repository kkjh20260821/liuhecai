import test from 'node:test'
import assert from 'node:assert/strict'
import { shanghaiReportDate, validateSalesReport, sortSalesReportRows, formatSalesReportMoney, salesReportSettlementTone } from '../src/domain/salesReport.js'

const day = '2026-11-25'
const metrics = (amount = 10) => ({ amount, rebate: null, win: null, settlement: null })
const person = (id, amount) => ({ salespersonId: id, salesperson: `业务员${id}`, ...metrics(amount) })
const payload = () => ({ date: day, summary: metrics(30), rows: [person('a', 10), person('b', 20)] })

test('report day uses Shanghai midnight and remains an explicit request value', () => {
  assert.equal(shanghaiReportDate(new Date('2026-11-24T15:59:59Z')), '2026-11-24')
  assert.equal(shanghaiReportDate(new Date('2026-11-24T16:00:00Z')), day)
})

test('report validation preserves nullable settlement and API ordering without recalculating the summary', () => {
  const original = payload(); original.summary.amount = '1000.10'; original.rows[0].amount = '10.25'
  const report = validateSalesReport(original, day)
  assert.deepEqual(report.rows.map(row => row.salespersonId), ['a', 'b'])
  assert.equal(report.rows[0].amount, 10.25); assert.equal(report.rows[0].rebate, null)
  assert.equal(report.summary.amount, 1000.1); assert.notEqual(report.rows, original.rows)
  report.rows[0].amount = 999; assert.equal(original.rows[0].amount, '10.25')
})

test('missing structures and invalid dates fail instead of becoming an empty report', () => {
  for (const value of [null, [], {}, { date: day, rows: [] }, { date: day, rows: [], summary: {} }, { ...payload(), date: '2026-02-30' }, { ...payload(), date: '25/11/2026' }, { ...payload(), rows: null }, { ...payload(), summary: [] }]) {
    assert.throws(() => validateSalesReport(value, day))
  }
  assert.throws(() => validateSalesReport({ ...payload(), date: '2026-11-24' }, day), /日期不一致/)
  assert.equal(validateSalesReport({ date: day, summary: metrics(0), rows: [] }, day).rows.length, 0)
})

test('invalid people, duplicate ids and malformed money are rejected rather than silently dropped', () => {
  for (const row of [null, {}, { ...person('a', 10), salesperson: '' }, { ...person('a', 10), salespersonId: undefined }, { ...person('a', 10), salespersonId: -1 }, person('a', ''), person('a', ' '), person('a', true), person('a', Infinity), person('a', 'NaN')]) {
    assert.throws(() => validateSalesReport({ ...payload(), rows: [row] }, day))
  }
  for (const rows of [[person('a', 10), person('a', 20)], [person(1, 10), person('1', 20)], [person(null, 10), person('manager', 20)]]) {
    assert.throws(() => validateSalesReport({ ...payload(), rows }, day))
  }
  assert.equal(validateSalesReport({ ...payload(), rows: [person(null, 10)] }, day).rows[0].salespersonId, null)
})

test('sorting copies rows, retains source order for ties and puts null last in both directions', () => {
  const rows = [person('a', 20), person('b', null), person('c', -5), person('d', 20), person('e', null)]
  assert.deepEqual(sortSalesReportRows(rows).map(row => row.salespersonId), ['a', 'b', 'c', 'd', 'e'])
  assert.deepEqual(sortSalesReportRows(rows, 'amount', 'desc').map(row => row.salespersonId), ['a', 'd', 'c', 'b', 'e'])
  assert.deepEqual(sortSalesReportRows(rows, 'amount', 'asc').map(row => row.salespersonId), ['c', 'a', 'd', 'b', 'e'])
  assert.deepEqual(rows.map(row => row.salespersonId), ['a', 'b', 'c', 'd', 'e'])
  assert.throws(() => sortSalesReportRows(rows, 'unknown', 'desc'))
})

test('money distinguishes unknown from known zero and uses fixed decimals with grouping', () => {
  assert.equal(formatSalesReportMoney(null), '—'); assert.equal(formatSalesReportMoney(undefined), '—')
  assert.equal(formatSalesReportMoney(0), '0.00'); assert.equal(formatSalesReportMoney(1234.5), '1,234.50')
  assert.equal(formatSalesReportMoney(-12.05), '-12.05'); assert.equal(formatSalesReportMoney(NaN), '—')
  assert.equal(salesReportSettlementTone(null), 'unknown'); assert.equal(salesReportSettlementTone(0), 'positive')
  assert.equal(salesReportSettlementTone(-1), 'negative')
})
