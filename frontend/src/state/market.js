import { computed, reactive } from 'vue'
import { api } from '../api'

// One market context is shared by the header, intake, order list and summaries.
export const market = reactive({ lotteryCode: 'MACAU', issue: null, loading: false, error: '' })
export const lotteryName = computed(()=>market.lotteryCode==='HONGKONG'?'香港':'澳门')
let generation=0
let issueEvents=null
export async function loadIssue() {
  const currentGeneration=++generation
  const lottery=market.lotteryCode
  market.loading=true;market.error=''
  try {
    const issue=await api.get(`/api/current-issue?lotteryCode=${lottery}`)
    if(currentGeneration===generation){market.issue=issue;if(issue?.current===null)market.error='当前期未配置，请由管理员明确开期'}
    return issue
  } catch(error) {
    if(currentGeneration===generation){market.issue=null;market.error=error.message}
    throw error
  } finally {if(currentGeneration===generation)market.loading=false}
}
export function selectLottery(code) {
  if(!['MACAU','HONGKONG'].includes(code)||code===market.lotteryCode)return
  market.lotteryCode=code;market.issue=null
  return loadIssue().catch(()=>{})
}
export function watchIssueEvents() {
  if(typeof EventSource==='undefined'||issueEvents)return ()=>{}
  const stream=new EventSource('/api/current-issue/events')
  const changed=()=>{loadIssue().catch(()=>{})}
  const expired=()=>{stream.close();if(issueEvents===stream)issueEvents=null}
  stream.addEventListener('draw-changed',changed)
  stream.addEventListener('auth-expired',expired)
  issueEvents=stream
  return ()=>{stream.close();if(issueEvents===stream)issueEvents=null}
}
