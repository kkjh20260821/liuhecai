import test from 'node:test'
import assert from 'node:assert/strict'
import {collectedDraw} from '../src/domain/drawAutofill.js'
const balls=[1,2,3,4,5,6,7].map(number=>({number:String(number).padStart(2,'0'),color:'red',zodiac:'马'}))
const row={lotteryCode:'MACAU',issueNumber:'2026333',businessDate:'2026-11-29',drawAt:'2026-11-29T21:34:00+08:00',winningNumbers:[]}
const snapshot={lotteryCode:'MACAU',drawnIssueNumber:'2026333',issueNumber:'2026334',drawDate:'2026-11-29',nextDrawDate:'2026-11-30',winningNumbers:balls}
const log=value=>({purpose:'SYNC',status:'SYNCED',sourceName:'verified feed',snapshot:JSON.stringify(value)})
const now=Date.parse('2026-11-29T22:00:00+08:00')
test('autofill accepts only exact market, drawn issue and business date, never the next issue',()=>{
 assert.deepEqual(collectedDraw(row,{logs:[log(snapshot)]},now).numbers,['01','02','03','04','05','06','07'])
 for(const value of [{...snapshot,lotteryCode:'HONG_KONG'},{...snapshot,drawnIssueNumber:'2026332',issueNumber:'2026333'},{...snapshot,drawDate:'2026-11-28'}])assert.equal(collectedDraw(row,{logs:[log(value)]},now),null)
})
test('future, incomplete, conflicting and unsuccessful observations do not become a confirmed result',()=>{
 assert.equal(collectedDraw(row,{logs:[log(snapshot)]},now-86400000),null)
 assert.equal(collectedDraw(row,{logs:[log({...snapshot,winningNumbers:balls.slice(0,6)}),{...log(snapshot),status:'CONFLICT'},{...log(snapshot),purpose:'TEST'}]},now),null)
 const changed={...snapshot,winningNumbers:[...balls.slice(0,6),{...balls[6],number:'08'}]}
 assert.throws(()=>collectedDraw(row,{logs:[log(snapshot),log(changed)]},now),/不同开奖号码/)
})
test('saved selected-issue numbers take priority and normal-number ordering alone is not a conflict',()=>{
 assert.equal(collectedDraw({...row,winningNumbers:balls},{logs:[]},now).source,'已保存的本期开奖结果')
 const reordered={...snapshot,winningNumbers:[...balls.slice(0,6)].reverse().concat(balls[6])}
 assert.deepEqual(collectedDraw(row,{logs:[log(snapshot),log(reordered)]},now).numbers,balls.map(b=>b.number))
})
