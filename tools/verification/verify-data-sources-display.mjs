import fs from 'node:fs/promises'
import path from 'node:path'
import vm from 'node:vm'
import crypto from 'node:crypto'
import assert from 'node:assert/strict'
import {fileURLToPath} from 'node:url'

process.env.TZ='Asia/Shanghai'
const root=path.resolve(path.dirname(fileURLToPath(import.meta.url)),'../..')
const asset=await fs.readFile(path.join(root,'docs/evidence/live-assets-2026-11-27/HomeView-DzT5Jejt.js'))
assert.equal(crypto.createHash('sha256').update(asset).digest('hex'),'6263367f3f77a9df6b7cae5402fdeec776061871fcdf6fec8cc09df2da4a1e19')
const text=asset.toString(),source=vm.createContext({Date,Intl}),local=vm.createContext({Date,Intl})
for(const [a,b] of [['function X(','function Z('],['function Z(','function Q('],['function Mi(','function Ni(']]){
 const start=text.indexOf(a),end=text.indexOf(b,start+a.length);assert(start>=0&&end>start);vm.runInContext(text.slice(start,end),source,{timeout:1000})
}
const component=await fs.readFile(path.join(root,'frontend/src/components/DataCenterSources.vue'),'utf8')
vm.runInContext(component.slice(component.indexOf('const money='),component.indexOf('async function load(')),local,{timeout:1000})
const results=[]
for(const value of [0,'0.00','0.10','12345.60','-12345.60','9999999.99']){
 assert.equal(vm.runInContext(`money(${JSON.stringify(value)})`,local),source.X(value));results.push({kind:'money',input:value,passed:true})
}
for(const value of [0,4,'4.125','0.005','100']){
 assert.equal(vm.runInContext(`rate(${JSON.stringify(value)})`,local),source.Z(Number(value))+'%');results.push({kind:'rate',input:value,passed:true})
}
for(const value of ['2026-11-28T00:01:02+08:00','2026-11-27T16:01:02Z','2026-11-24 10:00:00','']){
 assert.equal(vm.runInContext(`time(${JSON.stringify(value)})`,local),source.Mi(value));results.push({kind:'time',input:value,passed:true})
}
for(const name of ['money','odds','rate'])assert.equal(vm.runInContext(`${name}(null)`,local),'—')
assert.equal(vm.runInContext('time("invalid")',local),'—')
const report={observedAt:new Date().toISOString(),scope:'Retained source X/Z/Mi pure function comparison with local inline formatters, TZ Asia/Shanghai; no source module imports or network',sourceSha256:crypto.createHash('sha256').update(asset).digest('hex'),sourceFunctionCases:results,checks:results.length,unknownValueGuards:4,passed:true,sourceNetworkRequests:0}
await fs.writeFile(path.join(root,'docs/verification/data-sources-display-20261128.json'),JSON.stringify(report,null,2)+'\n')
console.log(JSON.stringify({passed:true,sourceFunctionCases:results.length,unknownValueGuards:4}))
