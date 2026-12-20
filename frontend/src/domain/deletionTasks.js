import {validateDeletionJob} from './issueDeletion.js'
export const deletionTaskMarket=market=>market==='HONG_KONG'?'HONGKONG':market
export const deletionTaskActive=job=>['QUEUED','RUNNING'].includes(job?.status)
export function mergeDeletionTasks(previous,incoming,market){
 if(!Array.isArray(incoming))throw Error('删除任务列表无效')
 const ids=new Set(),validated=incoming.map(job=>{
  if(!job||typeof job.id!=='string'||!job.id||typeof job.issueNumber!=='string'||!/^20\d{5}$/.test(job.issueNumber)||ids.has(job.id))throw Error('删除任务列表无效')
  ids.add(job.id);return validateDeletionJob(job,deletionTaskMarket(market),job.issueNumber)
 })
 const all=new Map(previous.map(job=>[job.id,job]))
 for(const job of validated){const old=all.get(job.id);if(old&&(old.issueNumber!==job.issueNumber||old.lotteryCode!==job.lotteryCode||old.generation!==job.generation))throw Error('删除任务归属发生变化，请重新读取');if(!old||job.revision>=old.revision)all.set(job.id,job)}
 return [...all.values()].sort((a,b)=>Number(['COMPLETED','CANCELLED'].includes(a.status))-Number(['COMPLETED','CANCELLED'].includes(b.status))||b.createdAt.localeCompare(a.createdAt)||a.id.localeCompare(b.id))
}
export function createDeletionTaskInbox(){
 let rows=[],seen=new Set(),closed=new Set(),acknowledged=new Set(),pending=[]
 return {
  ingest(incoming,market){
   const next=mergeDeletionTasks(rows,incoming,market),completed=[]
   for(const job of incoming){
    const old=rows.find(row=>row.id===job.id)
    if(old&&job.revision<old.revision)continue
    const active=deletionTaskActive(job),terminalChange=old&&old.status!==job.status&&['COMPLETED','FAILED','CANCELLED'].includes(job.status)
    if(active)seen.add(job.id)
    if((active&&!closed.has(job.id)||terminalChange&&seen.has(job.id))&&!pending.includes(job.id)&&!acknowledged.has(job.id))pending.push(job.id)
    if(old&&old.status!=='COMPLETED'&&job.status==='COMPLETED')completed.push(job.id)
   }
   rows=next;return completed
  },
  rows:()=>rows,
  visible(market){return rows.filter(job=>job.lotteryCode===deletionTaskMarket(market)&&job.status!=='CANCELLED'&&(['QUEUED','RUNNING','FAILED'].includes(job.status)||seen.has(job.id)&&!acknowledged.has(job.id)))},
  open(id){seen.add(id);pending=pending.filter(value=>value!==id)},
  close(job){if(!job)return;closed.add(job.id);pending=pending.filter(id=>id!==job.id);if(['COMPLETED','CANCELLED'].includes(job.status))acknowledged.add(job.id)},
  next(market){const job=pending.map(id=>rows.find(row=>row.id===id)).find(row=>row&&(!market||row.lotteryCode===deletionTaskMarket(market)));if(job)pending=pending.filter(id=>id!==job.id);return job},
  reset(){rows=[];seen=new Set();closed=new Set();acknowledged=new Set();pending=[]}
 }
}
