import fs from 'node:fs/promises'
import path from 'node:path'
import vm from 'node:vm'
import assert from 'node:assert/strict'
import {createHash} from 'node:crypto'
import {fileURLToPath} from 'node:url'
import {prepareSalesReport} from '../../frontend/src/domain/orderImages.js'
import {salesOrdersCsv,csvCell} from '../../frontend/src/domain/orderRead.js'

const root=fileURLToPath(new URL('../../',import.meta.url)),baseline=process.argv.includes('--baseline')
const file='docs/evidence/live-assets-2026-11-27/SalesView-CYGQki3z.js',raw=await fs.readFile(path.join(root,file)),source=raw.toString('utf8')
const sha256=createHash('sha256').update(raw).digest('hex');assert.equal(sha256,'99a1c2b81f3ef6686f96615ca04c062d9a63510c40a4760f53f4b2b2e05851ca')
function section(begin,end){const start=source.indexOf(begin),stop=source.indexOf(end,start+begin.length);assert.ok(start>=0&&stop>start);return {start,end:stop,text:source.slice(start,stop)}}
const mapping=section('function sl(','function ul('),retained=vm.runInNewContext(mapping.text+'\n({sl})',{}, {timeout:1000})
const cases=[
 ['special-padded','#1. special 1 10元','特码 01'],
 ['normal-case-and-reindex','#12. NORMAL 2 20.50元','平码 02'],
 ['tail','#1. tail 1尾 3元','平特尾'],
 ['zodiac','#1. zhengxiao 鼠 4元','平特肖'],
 ['multiple-types','#7. special 1 10元\n#8. normal 2 20元\n#9. tail 3尾 30元\n#10. zhengxiao 虎 40元','手动投注 特码 平码 平特尾 平特肖'],
 ['matched-subset','前言 #5. special 9 5.25元 未匹配后缀','特码 09'],
 ['fallback-types','special normal tail zhengxiao','平码 平特尾'],
 ['word-boundary','abnormal specialish tailspin zhengxiaox',''],
 ['ordinary-chinese','特码01各10\n复核附言',''],
 ['unicode-plain','😀 原始文本保持',''],
 ['uppercase-fallback','SPECIAL NORMAL TAIL ZHENGXIAO',''],
 ['invalid-manual-shape','#1 special 1 10元','#1 特码']
]
const observations=[]
for(const [name,text,keyword] of cases){
 const expected=retained.sl(text),row={id:name,lotteryCode:'MACAU',issueNumber:'2026328',salespersonName:'人员',createdAt:'2026-11-28T00:00:00Z',rawText:text,status:'ERROR',amount:'0.00',totalAmount:'0.00',rebate:'0.00',rebateAmount:'0.00',win:null}
 const before=JSON.stringify(row),csv=salesOrdersCsv([row],{amount:'0.00',rebate:'0.00',win:null,settlement:null})
 const plain=prepareSalesReport({rows:[row],total:1,details:[]}),actual=plain.rows[0].displayRaw??plain.rows[0].rawText
 let filterMatched=true,filterError=null
 if(keyword)try{const filtered=prepareSalesReport({rows:[row],total:1,details:[]},{keyword});filterMatched=filtered.rows.length===1}catch(e){filterMatched=false;filterError=e.message}
 const observation={name,originalRaw:text,sourceDisplayRaw:expected,localDisplayRaw:actual,
  displayMatched:actual===expected,csvMatched:csv.includes(csvCell(expected.replace(/\s+/g,' ').trim())),keyword,filterMatched,filterError,originalPreserved:JSON.stringify(row)===before}
 observations.push(observation)
}
const failures=observations.filter(row=>!row.displayMatched||!row.csvMatched||!row.filterMatched||!row.originalPreserved)
const report={observedAt:new Date().toISOString(),stage:baseline?'before':'after',kind:'Retained source sl evaluated offline with synthetic manual text; not live source responses or a new REA result',file,sha256,offsetUnit:'zero-based UTF-16 code units; end exclusive',
 snippets:[mapping,section('async function hf()','function gf('),section('async function vf(','function yf(')],observations,cases:observations.length,failedCases:failures.length,
 limitations:['Source persistence, manual-order creation and settlement writes are not executed','Server-side keyword search remains a separate unproven source contract; this comparison covers image client filtering and workbench exports']}
const output=path.join(root,`docs/evidence/manual-display-export-${baseline?'before':'after'}-20261128.json`)
await fs.writeFile(output,JSON.stringify(report,null,2)+'\n')
process.stdout.write(JSON.stringify({evidence:output,cases:report.cases,failedCases:report.failedCases})+'\n')
if(!baseline)assert.equal(failures.length,0)
