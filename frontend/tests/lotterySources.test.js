import test from 'node:test'
import assert from 'node:assert/strict'
import {sourceListing,sourceSnapshot,sourceTestResult,sourceFields} from '../src/domain/lotterySources.js'
const snapshot={lotteryCode:'MACAU',drawnIssueNumber:'2026329',issueNumber:'2026330',drawDate:'2026-11-25',nextDrawDate:'2026-11-26',winningNumbers:[1,2,3,4,5,6,7].map(number=>({number:String(number).padStart(2,'0'),zodiac:'马',color:'red'}))}
test('source transport rejects malformed snapshots instead of rendering valid draw feedback',()=>{
 assert.equal(sourceSnapshot(snapshot),snapshot)
 for(const value of [{...snapshot,winningNumbers:[]},{...snapshot,winningNumbers:[...snapshot.winningNumbers.slice(0,6),snapshot.winningNumbers[0]]},{...snapshot,lotteryCode:'OTHER'}])assert.throws(()=>sourceSnapshot(value))
 assert.throws(()=>sourceTestResult({status:'COMPLETE',sourceName:'missing snapshot',testedAt:new Date().toISOString(),message:'malformed'}))
})
test('source listing rejects a different market and all write payloads omit server metadata',()=>{
 const source={id:'source_'+'a'.repeat(24),name:'a',endpoint:'https://181649.com/feed',format:'UNITE49',priority:20,enabled:false,revision:1,ordinal:0}
 const listing={lotteryCode:'MACAU',canManage:true,autoMode:false,synchronizationAvailable:false,testingAvailable:true,active:{},note:'test fixture',sources:[source],logs:[]}
 assert.equal(sourceListing(listing,'MACAU'),listing);assert.throws(()=>sourceListing(listing,'HONG_KONG'));assert.throws(()=>sourceListing({...listing,sources:[source,source]},'MACAU'))
 assert.deepEqual(Object.keys(sourceFields({...source,createdAt:'server-only',arbitrary:'never forward'})),['name','endpoint','format','priority','enabled','revision'])
})
