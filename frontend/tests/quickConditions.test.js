import test from 'node:test'
import assert from 'node:assert/strict'
import { matchConditions, addAmount } from '../src/domain/quickConditions.js'

const conditions = [
  {key:'A',category:'X',numbers:[1,2]},
  {key:'B',category:'X',numbers:[2,3]},
  {key:'C',category:'Y',numbers:[2,4]}
]
test('quick conditions union across selected labels',()=>{
  assert.deepEqual(matchConditions(conditions,['A','B','C']).matched,[1,2,3,4])
})
test('pick mode unions within categories then intersects categories',()=>{
  assert.deepEqual(matchConditions(conditions,['A','B','C'],'intersection').matched,[2])
  assert.deepEqual(matchConditions(conditions,['A','B'],'intersection').matched,[1,2,3])
})
test('kill mode excludes the selected union, including empty selection',()=>{
  const result=matchConditions(conditions,['A','C'],'complement')
  assert.deepEqual(result.excluded,[1,2,4])
  assert.equal(result.matched.length,46)
  assert.ok(result.matched.includes(3))
  assert.equal(matchConditions(conditions,[],'complement').matched.length,49)
  assert.deepEqual(matchConditions(conditions,[]).matched,[])
})
test('quick amount increments independently and preserves unselected values',()=>{
  const before={1:'0.10',2:'20',3:'7.50'}
  assert.deepEqual(addAmount(before,[1,2],'0.20'),{1:'0.30',2:'20.20',3:'7.50'})
  assert.equal(before[1],'0.10')
  assert.deepEqual(addAmount(before,[],10),before)
})
test('quick amount rejects invalid precision and non-positive values',()=>{
  for(const amount of ['0','-1','0.001','Infinity','10000000'])assert.throws(()=>addAmount({},[1],amount))
})
