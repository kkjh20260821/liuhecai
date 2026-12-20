import test from 'node:test'
import assert from 'node:assert/strict'
import { playGroups, playRule, combinationCount } from '../src/domain/plays.js'

test('observed 8 groups and 29 plays',()=>{
  assert.equal(Object.keys(playGroups).length,8)
  assert.equal(Object.values(playGroups).flat().length,29)
})
test('source evidence 57–62: ordinary and drag combinations',()=>{
  assert.equal(combinationCount('三中三','normal',[1,2,3,4]),4)
  assert.equal(combinationCount('二全中','normal',[1,2,3,4]),6)
  assert.equal(combinationCount('三中三','drag',[],[1],[2,3,4]),3)
  assert.equal(combinationCount('三中三','drag',[],[1,2],[3,4]),2)
  assert.equal(combinationCount('三中三','drag',[],[1],[2]),0)
})
test('source evidence 63–65: exactly four unhit is one bet',()=>{
  assert.equal(combinationCount('四不中','normal',[1,2,3,4]),1)
  assert.equal(combinationCount('四不中','drag',[],[1],[2,3,4]),1)
  assert.equal(combinationCount('四不中','normal',[1,2,3,4,5]),0)
})
test('Chinese count names and domain-specific pickers',()=>{
  assert.equal(playRule('十五不中').size,15)
  assert.equal(playRule('二肖连').options.length,12)
  assert.deepEqual(playRule('二尾连').options,[0,1,2,3,4,5,6,7,8,9])
  assert.equal(combinationCount('二肖连','normal',['鼠','牛','虎']),3)
  assert.equal(combinationCount('二尾连','normal',[0,1,2]),3)
})
test('drag sets cannot overlap',()=>assert.equal(combinationCount('三中三','drag',[],[1],[1,2,3]),0))
