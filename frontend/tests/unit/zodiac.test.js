import test from 'node:test'
import assert from 'node:assert/strict'
import fs from 'node:fs'
import { zodiacGroups, validateZodiac } from '../../src/domain/zodiac.js'
const captured=JSON.parse(fs.readFileSync(new URL('../../../docs/evidence/admin-zodiac-offline-replay.json',import.meta.url)))
test('all annual mappings match the saved release component rendered through twelve selections',()=>{
  assert.equal(captured.selectionPreviews.length,12)
  for(const row of captured.selectionPreviews)assert.deepEqual(zodiacGroups(row.yearZodiac),row.groups)
})
test('annual DTO rejects incorrect year, partial mappings, duplicate numbers and impossible saved versions',()=>{
  const row={year:2026,yearZodiac:'马',revision:1,persisted:true,groups:captured.selectionPreviews.find(r=>r.yearZodiac==='马').groups}
  assert.equal(validateZodiac(row,2026),row)
  for(const patch of [{year:2027},{groups:row.groups.slice(1)},{revision:-1},{persisted:false},{yearZodiac:'龙'}])assert.throws(()=>validateZodiac({...row,...patch},2026))
  const corrupt=structuredClone(row);corrupt.groups[0].numbers[4]=37;assert.throws(()=>validateZodiac(corrupt,2026))
})
