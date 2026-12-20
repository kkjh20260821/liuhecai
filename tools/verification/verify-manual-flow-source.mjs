// Compare only retained pure helpers. No module imports or network from source assets.
import fs from 'node:fs/promises'
import path from 'node:path'
import vm from 'node:vm'
import crypto from 'node:crypto'
import assert from 'node:assert/strict'
import {fileURLToPath} from 'node:url'
import {combinationPreview,hongKongRestDay} from '../../frontend/src/domain/manualFlow.js'
import {playRule,selectionValue} from '../../frontend/src/domain/plays.js'

const root=path.resolve(path.dirname(fileURLToPath(import.meta.url)),'../..')
const sourcePath=path.join(root,'docs/evidence/live-assets-2026-11-27/SalesView-CYGQki3z.js')
const buffer=await fs.readFile(sourcePath),source=buffer.toString('utf8'),hash=crypto.createHash('sha256').update(buffer).digest('hex')
assert.equal(hash,'99a1c2b81f3ef6686f96615ca04c062d9a63510c40a4760f53f4b2b2e05851ca')
const take=(from,to)=>{const start=source.indexOf(from);assert(start>=0);const end=source.indexOf(to,start+from.length);assert(end>start);return source.slice(start,end)}
const functions=[take('function nf(','function rf('),take('function rf(','function af('),take('function af(','async function of('),take('function el(','function tl(')]
const cases=[
 ['三中三',{mode:'NORMAL',selected:['4','1','3','2']}],
 ['三中三',{mode:'NORMAL',selected:Array.from({length:10},(_,i)=>String(i+1))}],
 ['三中三',{mode:'DRAG',heads:['4'],tails:['3','2','1']}],
 ['三中二',{mode:'NORMAL',selected:['1','2','3','4']}],
 ['二中特',{mode:'NORMAL',selected:['1','2','3']}],
 ['四不中',{mode:'NORMAL',selected:['1','2','3','4']}],
 ['四不中',{mode:'DRAG',heads:['4'],tails:['3','2','1']}],
 ['二肖连',{mode:'NORMAL',selected:['马','鼠','牛']}],
 ['三肖连',{mode:'DRAG',heads:['马'],tails:['牛','虎','鼠']}],
 ['二尾连',{mode:'NORMAL',selected:['2尾','0尾','1尾']}],
 ['三尾连',{mode:'DRAG',heads:['0尾'],tails:['3尾','1尾','2尾']}],
]
const groupResults=[]
for(const [play,payload] of cases){
 const rule=playRule(play),options=rule.options.map(value=>selectionValue(value,rule.kind)),config={oddsA:600.1234,oddsB:400.5678},year='马'
 const context=vm.createContext({T:fn=>({value:fn()}),cd:{value:payload.mode==='DRAG'?'drag':'normal'},sd:{value:new Set(payload.selected||[])},Z:{value:new Set(payload.heads||[])},Q:{value:new Set(payload.tails||[])},$:{value:rule.size},Fd:{value:rule.single},tf:value=>options.indexOf(value),St:{value:play},N:{value:rule.group},vr:{value:year},K:{value:config}})
 vm.runInContext(functions.join(';')+';var '+take('Ud=T(','function Wd'),context,{timeout:1000})
 const expected=JSON.parse(vm.runInContext('JSON.stringify(Ud.value.slice(0,100).map(e=>({label:rf(e),oddsLabel:af(e)})))',context,{timeout:1000}))
 const actual=combinationPreview(play,payload,config,year)
 assert.equal(actual.count,vm.runInContext('Ud.value.length',context));assert.deepEqual(actual.rows.map(({label,oddsLabel})=>({label,oddsLabel})),expected)
 groupResults.push({play,mode:payload.mode,groups:actual.count,rendered:actual.rows.length,passed:true})
}
const context=vm.createContext({Date,Intl})
vm.runInContext(take('function _r(','function vr(')+take('async function br(','function xr'),context,{timeout:1000})
const now='2026-11-28T04:00:00Z',row=(issueNumber,drawAt,lotteryCode='HONG_KONG')=>({issueNumber,drawAt,lotteryCode}),past=row('2026123','2026-11-27T21:30:00+08:00'),future=row('2026124','2026-11-29T21:30:00+08:00')
const schedules=[
 ['rest',[{total:2,items:[past,future]}]],['paginated',[{total:2,items:[past]},{total:2,items:[future]}]],
 ['today',[{total:3,items:[past,row('2026125','2026-11-27T17:00:00Z'),future]}]],['futureOnly',[{total:1,items:[future]}]],
 ['duplicates',[{total:2,items:[past,past]}]],['changedTotal',[{total:2,items:[past]},{total:3,items:[future]}]],
 ['missingPage',[{total:2,items:[past]},{total:2,items:[]}]],['wrongMarket',[{total:2,items:[past,{...future,lotteryCode:'MACAU'}]}]],
 ['invalidDate',[{total:2,items:[past,{...future,drawAt:'invalid'}]}]],['offline',[]],
]
const calendarResults=[]
for(const [name,pages] of schedules){
 const read=async page=>{if(!pages.length)throw Error('offline');return pages[page-1]}
 const expected=await context.br(new Date(now),(_lottery,page)=>read(page))
 const actual=await hongKongRestDay(now,read);assert.equal(actual,expected)
 calendarResults.push({name,resting:actual,passed:true})
}
const result={observedAt:new Date().toISOString(),scope:'Retained source pure-function execution in VM only, no original module imports or source network; not source successful persistence or settlement',source:path.relative(root,sourcePath),sha256:hash,combinationCases:groupResults,calendarCases:calendarResults,checks:groupResults.length+calendarResults.length,sourceNetworkRequests:0,passed:true}
await fs.writeFile(path.join(root,'docs/verification/manual-flow-source-20261128.json'),JSON.stringify(result,null,2)+'\n')
console.log(JSON.stringify({checks:result.checks,passed:true,sourceNetworkRequests:0}))
