import test from 'node:test'
import assert from 'node:assert/strict'
import fs from 'node:fs'
import { createHash } from 'node:crypto'
import vm from 'node:vm'
import { parseNumbers, netHolding, planAverage, planMaxLoss, formatPlan } from '../src/domain/replenishment.js'

const evidence = JSON.parse(fs.readFileSync(new URL('../../docs/evidence/dashboard-contract-audit.json', import.meta.url), 'utf8'))
const original = fs.readFileSync(new URL('../../docs/evidence/source-assets/HomeView-9y-hh3Ar.js', import.meta.url))
const digest = value => createHash('sha256').update(value).digest('hex')
const expectedHash = '8c062aa9e7a12ae205888735bbf427f056672fd3d054ca933e637dee9da38c32'
assert.equal(digest(original), expectedHash, 'Reference resource changed; re-audit before using it as an oracle')
const originalText = original.toString('utf8')
const snippets = ['je', 'Me', 'Ne', 'Fe'].map(symbol => {
  const reference = evidence.snippets.find(row => row.symbol === symbol && row.file === 'HomeView-9y-hh3Ar.js')
  assert.ok(reference, `Missing source reference ${symbol}`)
  const fragment = originalText.slice(reference.charOffset, reference.end)
  assert.equal(digest(fragment), reference.sha256)
  assert.equal(fragment, reference.source)
  return fragment
})
// Execute only four audited pure functions, not the module, imports or app code.
// Every invocation has a timeout and no filesystem/network bindings.
function source(symbol, args) {
  const sandbox = vm.createContext({ input: JSON.stringify(args) }, { codeGeneration: { strings: false, wasm: false } })
  return JSON.parse(vm.runInContext(`${snippets.join('\n')}\nJSON.stringify(${symbol}(...JSON.parse(input)))`, sandbox, { timeout: 1000 }))
}
const rows = (overrides = {}) => Array.from({ length: 49 }, (_, index) => ({ number: index + 1, amount: '0.00', replenishmentAmount: '0.00', projectedProfitLoss: '0.00', ...overrides }))
const withProfits = profits => rows().map((row, index) => ({ ...row, projectedProfitLoss: profits[index] }))
function compareMax(profits, limit, odds) {
  let expected
  try { expected = source('Ne', [profits, odds, limit]) }
  catch (error) {
    assert.throws(() => planMaxLoss(withProfits(profits), limit, odds), candidate => candidate.message === error.message)
    return
  }
  const actual = planMaxLoss(withProfits(profits), limit, odds)
  assert.deepEqual(actual.items, expected.flatMap((amount, index) => amount > 0 ? [{ number: index + 1, amount }] : []))
  assert.equal(actual.total, expected.reduce((sum, amount) => sum + amount, 0))
  assert.deepEqual({ mode: actual.mode, value: actual.value, odds: actual.odds }, { mode: 'MAX_LOSS', value: limit, odds })
  // Independent outcome inequality: payout on each hedge minus all hedge costs.
  profits.forEach((profit, index) => assert.ok(profit + expected[index] * odds - actual.total >= -limit - 1e-7))
}

test('source evidence: number token parsing matches normalization, deduplication and invalid tokens', () => {
  for (const text of ['', '01 08 49 8 001', '澳门01/02、03，49', '0 00 50 050 50 999999999999999999999', 'a-1 1.5 3e2', '１２ 1\n2\t3']) {
    const expected = source('je', [text])
    assert.deepEqual(parseNumbers(text), { numbers: expected.numbers.map(Number), invalid: expected.invalid })
  }
  assert.throws(() => parseNumbers(null), /格式无效/)
})

test('net holding rejects unknown inputs and never turns a known overhedge negative', () => {
  assert.equal(netHolding('100.50', '40.25'), 60.25)
  assert.equal(netHolding(10, 20), 0)
  for (const value of [null, undefined, '', ' ', false, true, NaN, Infinity, 'bad', [], {}]) {
    assert.throws(() => netHolding(value, 0))
    assert.throws(() => netHolding(0, value))
  }
  assert.throws(() => netHolding(-1, 0)); assert.throws(() => netHolding(0, -1))
})

test('average and selected-number plans match source rounding and preserve original rows', () => {
  const input = rows().map((row, index) => ({ ...row, amount: (index * 15.75).toFixed(2), replenishmentAmount: (index * 0.25).toFixed(2) })).reverse()
  const before = structuredClone(input)
  for (const target of [0.01, 20, 20.01, 20.49, 20.5, 20.51, 1000]) {
    const expected = input.map(row => ({ number: row.number, amount: source('Me', [Number(row.amount), Number(row.replenishmentAmount), target]) })).sort((a, b) => a.number - b.number)
    const actual = planAverage(input, String(target), '47.125')
    assert.deepEqual(actual.items, expected.filter(row => row.amount > 0))
    assert.equal(actual.total, expected.reduce((sum, row) => sum + row.amount, 0))
    assert.deepEqual({ mode: actual.mode, odds: actual.odds, value: actual.value }, { mode: 'AVERAGE', odds: 47.125, value: target })
    const selected = planAverage(input, target, 47.125, [49, '20', 1])
    assert.deepEqual(selected.items, expected.filter(row => [1, 20, 49].includes(row.number) && row.amount > 0))
    assert.equal(selected.mode, 'NUMBERS')
  }
  assert.deepEqual(input, before)
  for (const amount of [9.49, 9.5, 9.51, 10.49, 10.5, 10.51]) {
    const plan = planAverage([{ number: 1, amount, replenishmentAmount: 0 }], 10, 47)
    assert.equal(plan.total, source('Me', [amount, 0, 10]))
  }
})

test('average validation prevents ambiguous selections, unknown amounts and unsafe aggregate totals', () => {
  const input = rows()
  for (const selection of [[], [0], [50], [1.5], [1, '01'], [null], '1']) assert.throws(() => planAverage(input, 1, 47, selection))
  assert.throws(() => planAverage(input.slice(0, 1), 1, 47, [2]), /数据缺失/)
  for (const value of [null, undefined, '', false, NaN, Infinity, -1, 0]) {
    assert.throws(() => planAverage(input, value, 47))
    assert.throws(() => planAverage(input, 1, value))
  }
  assert.throws(() => planAverage(input, 1, 1))
  for (const value of [null, undefined, '', false, NaN, Infinity, -1]) {
    assert.throws(() => planAverage([{ number: 1, amount: value, replenishmentAmount: 0 }], 1, 47))
    assert.throws(() => planAverage([{ number: 1, amount: 1, replenishmentAmount: value }], 1, 47))
  }
  assert.throws(() => planAverage([{ number: 1, amount: 1, replenishmentAmount: 0 }, { number: '01', amount: 1, replenishmentAmount: 0 }], 1, 47), /重复/)
  assert.throws(() => planAverage(rows({ amount: Number.MAX_SAFE_INTEGER }), 1, 47), /可精确计算范围/)
  // This calculation needs holdings, not projected P/L, so null is not filled or used.
  assert.equal(planAverage(rows({ amount: 10, projectedProfitLoss: null }), 5, 47).total, 245)
})

test('max loss matches independent source oracle on empty, concentrated, decimal and mixed outcomes', () => {
  compareMax(Array(49).fill(0), 0.01, 47)
  compareMax([-200, ...Array(48).fill(1000)], 100, 47)
  compareMax([-200.5, -100.5, ...Array(47).fill(500)], 100.01, 47.125)
  compareMax([-146.99999999, ...Array(48).fill(1000)], 100, 47)
  compareMax(Array.from({ length: 49 }, (_, index) => index < 12 ? -1500.25 + index * 20.01 : 3000.5), 50.5, 20.125)
  let seed = 3191
  for (let run = 0; run < 40; run++) {
    const random = () => { seed = (Math.imul(seed, 1664525) + 1013904223) >>> 0; return seed / 2 ** 32 }
    const profits = Array.from({ length: 49 }, () => Math.round((random() * 5000 - 1000) * 100) / 100)
    compareMax(profits, 10 + run * 7.25, 47 + (run % 3) * 0.125)
  }
})

test('max loss matches source rejection for impossible and unrepresentable goals', () => {
  compareMax(Array(49).fill(-1000), 50, 47)
  compareMax(Array(49).fill(-10), 1, 1.01)
  compareMax(Array(49).fill(-Number.MAX_SAFE_INTEGER), 1, 1.01)
})

test('max loss requires complete, unique, known outcomes and does not mutate input', () => {
  const input = rows({ amount: 10, projectedProfitLoss: 1000 }).reverse()
  input[0].projectedProfitLoss = -200
  const before = structuredClone(input)
  assert.deepEqual(planMaxLoss(input, '100', '47').items, [{ number: 49, amount: 3 }])
  assert.deepEqual(input, before)
  assert.throws(() => planMaxLoss(input.slice(1), 100, 47), /49/)
  assert.throws(() => planMaxLoss([...input.slice(1), input[1]], 100, 47), /重复/)
  for (const number of [0, 50, 1.5, null, undefined, '']) assert.throws(() => planMaxLoss([{ ...input[0], number }, ...input.slice(1)], 100, 47))
  for (const projectedProfitLoss of [null, undefined, '', ' ', false, NaN, Infinity, 'not-known']) {
    assert.throws(() => planMaxLoss([{ ...input[0], projectedProfitLoss }, ...input.slice(1)], 100, 47), /预计输赢/)
  }
  for (const value of [null, undefined, '', false, NaN, Infinity, -1, 0]) {
    assert.throws(() => planMaxLoss(input, value, 47))
    assert.throws(() => planMaxLoss(input, 100, value))
  }
  assert.throws(() => planMaxLoss(input, 100, 1))
})

test('copy format matches source labels, tabs, LF, fractional unit and ungrouped amounts', () => {
  const items = [{ number: 49, amount: 1000 }, { number: '01', amount: '1.25' }, { number: 8, amount: 10.125 }]
  const sourceItems = items.map(row => ({ number: String(Number(row.number)).padStart(2, '0'), suggestedReplenishment: Number(row.amount) }))
  assert.equal(formatPlan('MACAU', items), source('Fe', ['澳门', sourceItems]))
  assert.equal(formatPlan('HONGKONG', items), source('Fe', ['香港', sourceItems]))
  assert.equal(formatPlan('HONG_KONG', items), formatPlan('HONGKONG', items))
  assert.equal(formatPlan('MACAU', items), '澳门\t49\t1000\n澳门\t01\t1.25元\n澳门\t08\t10.13元')
  assert.equal(formatPlan('MACAU', []), '')
  assert.throws(() => formatPlan('UNKNOWN', items))
  assert.throws(() => formatPlan('toString', items))
  assert.throws(() => formatPlan('MACAU', [{ number: 1, amount: null }]))
  assert.throws(() => formatPlan('MACAU', [{ number: 1, amount: 0 }]))
  assert.throws(() => formatPlan('MACAU', [{ number: 1, amount: 1 }, { number: 1, amount: 2 }]))
})
