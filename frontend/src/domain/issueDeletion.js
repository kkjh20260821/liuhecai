const statuses=['QUEUED','RUNNING','FAILED','COMPLETED','CANCELLED']
export function validateDeletionSummary(value,market,issue){
 if(!value||value.lotteryCode!==market||value.issueNumber!==issue||!['orderCount','accountCount','cancelledCount'].every(k=>Number.isSafeInteger(value[k])&&value[k]>=0)||value.accountCount>value.orderCount||value.cancelledCount>value.orderCount||!Number.isFinite(Date.parse(value.observedAt)))throw Error('删除统计响应不完整，请重新读取')
 return value
}
export function validateDeletionJob(value,market,issue){
 if(!value||typeof value.id!=='string'||value.lotteryCode!==market||value.issueNumber!==issue||!statuses.includes(value.status)||!['completed','total','revision','generation'].every(k=>Number.isSafeInteger(value[k])&&value[k]>=0)||value.completed>value.total||typeof value.prepared!=='boolean'||typeof value.fenced!=='boolean'||value.prepared!==value.fenced||!Number.isFinite(Date.parse(value.createdAt))||!Number.isFinite(Date.parse(value.updatedAt))||value.status==='COMPLETED'&&value.completed!==value.total||value.status==='CANCELLED'&&(value.prepared||value.completed!==0)||value.status==='RUNNING'&&!value.prepared)throw Error('删除任务响应不完整，请重新读取')
 return value
}
export function deletionProgress(job){return job?.status==='COMPLETED'?100:job?.prepared?Math.min(99,Math.floor(job.completed/Math.max(1,job.total)*100)):null}

// The local worker commits a fixed logical-record list, without a remote phase code.
export function deletionStep(job){return job?.status==='COMPLETED'?3:job?.prepared?(job.completed>=job.total?2:1):0}
export function deletionPresentation(job,error=''){
 const complete=job?.status==='COMPLETED',cancelled=job?.status==='CANCELLED',failed=job?.status==='FAILED'||!job&&!!error
 return {
  complete,cancelled,failed,step:deletionStep(job),
  title:complete?'删除完成':cancelled?'已取消删除':failed?'删除尚未完成':job?'正在处理删除任务':'正在提交删除任务',
  stage:complete?'删除完成':cancelled?'已取消':job?.status==='FAILED'?'已暂停':job?.status==='QUEUED'?'等待开始':job?.prepared?(job.completed>=job.total?'校验结果并完成删除':'正在分批清理本期记录'):error?'提交结果待确认':'正在连接服务器',
  description:complete?'本期及关联业务记录已清理完成。':cancelled?'任务已取消，尚未开始删除本期数据。':failed?job?.prepared?'已完成的批次会保留，继续删除将接着处理。':job?'删除尚未开始，可以继续执行或取消任务。':'正在核对服务器是否已接收任务。':'任务提交后可以返回列表，服务器会继续处理。'
 }
}
export function deletionDuration(job){if(!job)return '—';const seconds=Math.max(0,Math.floor((Date.parse(job.finishedAt||job.updatedAt)-Date.parse(job.createdAt))/1000));return seconds<60?`${seconds} 秒`:`${Math.floor(seconds/60)} 分 ${seconds%60} 秒`}
export function deletionEntry(row){return row?.deletionState==='FAILED'?'查看删除暂停原因':['QUEUED','RUNNING'].includes(row?.deletionState)?'查看删除进度':row?.deletionState==='COMPLETED'?'查看清理结果':'删除'}
