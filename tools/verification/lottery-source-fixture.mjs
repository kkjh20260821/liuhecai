// Owned loopback HTTP replay of the retained, public provider GET evidence.
import http from 'node:http'
import fs from 'node:fs/promises'
import path from 'node:path'
import {fileURLToPath} from 'node:url'
const root=path.resolve(path.dirname(fileURLToPath(import.meta.url)),'../..')
const evidence=JSON.parse(await fs.readFile(path.join(root,'docs/evidence/lottery-provider-runtime-2026-11-26.json'),'utf8'))
const data=new Map(evidence.responses.filter(row=>row.status===200).map(row=>[row.response.data.lotteryType===2?'/macau':'/hongkong',row.response]))
const server=http.createServer((request,response)=>{
 response.setHeader('X-DFH-Test-Fixture','retained-public-feed');response.setHeader('Content-Type','application/json')
 if(request.method!=='GET'){response.writeHead(405).end('{}');return}
 if(request.url==='/health'){response.end('{"status":"fixture"}');return}
 if(request.url==='/redirect'){response.writeHead(302,{Location:'/macau'}).end('{}');return}
 if(request.url==='/oversize'){response.end(JSON.stringify({padding:'x'.repeat(600*1024)}));return}
 if(request.url==='/bad'){response.end('{"code":10000,"data":{}}');return}
 if(request.url==='/sync-macau'){
  const now=new Date(),date=offset=>new Date(now.getTime()+offset*86400000+8*3600000).toISOString().slice(0,10),year=date(-1).slice(0,4),nextYear=date(1).slice(0,4)
  response.end(JSON.stringify({lotteryCode:'MACAU',drawnIssueNumber:year+'801',drawDate:date(-1),numbers:[1,2,3,4,5,6,7],nextIssueNumber:nextYear+'802',nextDrawDate:date(1)}));return
 }
 if(request.url==='/standard'){const d=data.get('/macau').data;response.end(JSON.stringify({lotteryCode:'MACAU',drawnIssueNumber:String(d.year)+String(d.period).padStart(3,'0'),drawDate:d.lotteryTime,numbers:d.numberList.map(row=>row.number),nextIssueNumber:d.nextLotteryTime.slice(0,4)+String(d.nextLotteryNumber).padStart(3,'0'),nextDrawDate:d.nextLotteryTime}));return}
 if(data.has(request.url)){response.end(JSON.stringify(data.get(request.url)));return}
 response.writeHead(404).end('{}')
})
server.listen(8794,'127.0.0.1',()=>console.log('Owned lottery source replay listening on 127.0.0.1:8794'))
