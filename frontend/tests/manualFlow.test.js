import test from 'node:test'
import assert from 'node:assert/strict'
import {combinationPreview,hongKongRestDay} from '../src/domain/manualFlow.js'

test('combination preview uses number order, exact groups and the source first-100 boundary',()=>{
 const normal=combinationPreview('三中三',{mode:'NORMAL',selected:['4','1','3','2']},{oddsA:'600.1234'})
 assert.deepEqual(normal.rows.map(row=>row.label),['01、02、03','01、02、04','01、03、04','02、03、04'])
 assert.equal(normal.rows[0].oddsLabel,'A · 600.123')
 const large=combinationPreview('三中三',{mode:'NORMAL',selected:Array.from({length:10},(_,i)=>String(i+1))})
 assert.equal(large.count,120);assert.equal(large.rows.length,100);assert.equal(large.rows[99].label,'04、09、10')
})
test('drag preview preserves every head and source option order, while unhit remains one union',()=>{
 const drag=combinationPreview('三中三',{mode:'DRAG',heads:['4'],tails:['3','2','1']},{oddsA:600})
 assert.deepEqual(drag.rows.map(row=>row.label),['01、02、04','01、03、04','02、03、04'])
 assert.deepEqual(combinationPreview('四不中',{mode:'DRAG',heads:['4'],tails:['3','2','1']}).rows.map(row=>row.label),['01、02、03、04'])
 assert.equal(combinationPreview('四不中',{mode:'NORMAL',selected:['1','2','3','4','5']}).rows.length,0)
})
test('zodiac preview follows the issue year order and B boundary; zero-tail variant stays stable',()=>{
 const zodiac=combinationPreview('二肖连',{mode:'NORMAL',selected:['马','鼠','牛']},{oddsA:10,oddsB:9},'马')
 assert.deepEqual(zodiac.rows.map(row=>[row.label,row.oddsLabel]),[['马、牛','B · 9'],['马、鼠','B · 9'],['牛、鼠','A · 10']])
 const rotated=combinationPreview('二肖连',{mode:'NORMAL',selected:['马','鼠','牛']},{oddsA:10,oddsB:9},'鼠')
 assert.deepEqual(rotated.rows.map(row=>[row.label,row.oddsLabel]),[['鼠、马','B · 9'],['鼠、牛','B · 9'],['马、牛','A · 10']])
 const tail=combinationPreview('二尾连',{mode:'NORMAL',selected:['2尾','0尾','1尾']},{oddsA:8,oddsB:7})
 assert.deepEqual(tail.rows.map(row=>row.oddsLabel),['B · 7','B · 7','A · 8'])
 assert.equal(combinationPreview('三中二',{mode:'NORMAL',selected:['1','2','3']},{oddsA:20,oddsB:200}).rows[0].oddsLabel,'A/B 开奖判定')
})
test('oversized and overlapping drag selections never produce a confirmable preview',()=>{
 assert.equal(combinationPreview('三中三',{mode:'NORMAL',selected:Array.from({length:33},(_,i)=>String(i+1))}).rows.length,0)
 assert.equal(combinationPreview('三中三',{mode:'DRAG',heads:['1'],tails:['1','2','3']}).rows.length,0)
})

const now='2026-11-28T04:00:00Z'
const row=(issueNumber,drawAt,lotteryCode='HONG_KONG')=>({issueNumber,drawAt,lotteryCode})
const past=row('2026123','2026-11-27T21:30:00+08:00'),future=row('2026124','2026-11-29T21:30:00+08:00')
test('Hong Kong resting day needs a complete, stable calendar bracketing Shanghai today',async()=>{
 const calls=[]
 assert.equal(await hongKongRestDay(now,async(page,size)=>{calls.push([page,size]);return {total:2,items:page===1?[past]:[future]}}),true)
 assert.deepEqual(calls,[[1,100],[2,100]])
})
test('a draw on the same Shanghai day suppresses the warning even across a UTC date boundary',async()=>{
 assert.equal(await hongKongRestDay(now,async()=>({total:3,items:[past,row('2026125','2026-11-27T17:00:00Z'),future]})),false)
})
test('one-sided, empty or invalid calendars establish no resting-day warning',async()=>{
 for(const items of [[],[past],[future],[past,row('bad','invalid')]])assert.equal(await hongKongRestDay(now,async()=>({total:items.length,items})),false)
})
test('changed totals, duplicate issues, wrong markets and missing pages invalidate the whole calendar',async()=>{
 for(const read of [async page=>page===1?{total:2,items:[past]}:{total:3,items:[future]},async()=>({total:2,items:[past,past]}),async()=>({total:2,items:[past,{...future,lotteryCode:'MACAU'}]}),async page=>({total:2,items:page===1?[past]:[]})])assert.equal(await hongKongRestDay(now,read),false)
})
test('network failure and malformed pages remain unknown rather than inventing a closing policy',async()=>{
 assert.equal(await hongKongRestDay(now,async()=>{throw new Error('offline')}),false)
 assert.equal(await hongKongRestDay(now,async()=>({total:'2',items:[past,future]})),false)
 assert.equal(await hongKongRestDay(now,async()=>({total:2,items:null})),false)
})
