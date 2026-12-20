import test from 'node:test'
import assert from 'node:assert/strict'
import {lotteryInput,lotteryIso,lotteryRow,lotteryList,lotteryCurrent,lotterySettings} from '../src/domain/lotteryManual.js'
const row={issueNumber:'2026330',lotteryCode:'MACAU',status:'CLOSED',current:true,revision:0,openAt:'2026-11-26T09:30:00Z',drawAt:'2026-11-26T13:34:00Z',businessDate:'2026-11-26',winningNumbers:[],betCount:0}
test('manual issue wall clock is explicitly Shanghai regardless of browser locale',()=>{assert.equal(lotteryInput(row.drawAt),'2026-11-26T21:34:00');assert.equal(lotteryIso('2026-11-26T21:34:00'),'2026-11-26T13:34:00.000Z');assert.throws(()=>lotteryIso('not a time'))})
test('manual issue DTOs reject invalid rows and duplicate or wrong-market page data',()=>{
 assert.equal(lotteryRow(row),row);assert.throws(()=>lotteryRow({...row,winningNumbers:[{number:1}]}));assert.throws(()=>lotteryRow({...row,issueNumber:'2026000'}))
 const page={items:[row],total:1,page:1,pageSize:20};assert.equal(lotteryList(page,'MACAU'),page);assert.throws(()=>lotteryList(page,'HONG_KONG'));assert.throws(()=>lotteryList({...page,items:[row,row],total:2},'MACAU'))
 assert.throws(()=>lotteryCurrent({...row,scheduledIssueNumber:'2026330',drawnIssueNumber:null,winningNumbers:[{}]},'MACAU'))
})

test('removed current is explicit null with no fabricated draw or active issue',()=>{
 const empty={lotteryCode:'MACAU',issueNumber:null,status:null,drawDate:null,drawAt:null,drawnIssueNumber:null,scheduledIssueNumber:null,revision:2,winningNumbers:[]}
 assert.equal(lotteryCurrent(empty,'MACAU'),empty)
 for(const invalid of [{...empty,status:'OPEN'},{...empty,drawAt:row.drawAt},{...empty,issueNumber:''},{...empty,drawnIssueNumber:'2026801'}])assert.throws(()=>lotteryCurrent(invalid,'MACAU'))
})

test('automatic settings reject malformed heartbeat fields instead of displaying a healthy worker',()=>{
 const settings={lotteryCode:'MACAU',revision:1,autoMode:true,canManage:true,schedulingAvailable:true,automaticSynchronizationAvailable:true,openTime:'17:30:00',drawTime:'21:34:00',syncStatus:{enabled:true,workerAlive:true,state:'IDLE',intervalSeconds:30,lastAttemptAt:null,lastSuccessAt:row.drawAt}}
 assert.equal(lotterySettings(settings,'MACAU'),settings)
 for(const syncStatus of [null,{...settings.syncStatus,workerAlive:'false'},{...settings.syncStatus,state:'COMPLETE'},{...settings.syncStatus,lastSuccessAt:'invalid'}])assert.throws(()=>lotterySettings({...settings,syncStatus},'MACAU'))
})
