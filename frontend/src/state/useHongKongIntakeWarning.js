import {onBeforeUnmount,ref,watch} from 'vue'
import {api} from '../api'
import {identity} from './account'
import {hongKongRestDay} from '../domain/manualFlow'

export function useHongKongIntakeWarning(){
 const open=ref(false)
 let accepted=false,generation=0,disposed=false,pending,resolve
 const controllers=new Set()
 function settle(value){open.value=false;if(value)accepted=true;resolve?.(value);resolve=undefined;pending=undefined}
 function cancel(){generation++;for(const controller of controllers)controller.abort();controllers.clear();settle(false)}
 async function request(lottery){
  if(disposed)return false
  if(!['HONG_KONG','HONGKONG'].includes(lottery)||accepted)return true
  const own=generation,controller=new AbortController();controllers.add(controller)
  const timeout=setTimeout(()=>controller.abort(),15000)
  let resting
  try{resting=await hongKongRestDay(new Date(),(page,pageSize)=>api.get('/api/issues?'+new URLSearchParams({lotteryCode:'HONG_KONG',page,pageSize,includeBetCount:false}),{signal:controller.signal}))}
  finally{clearTimeout(timeout);controllers.delete(controller)}
  if(disposed||own!==generation)return false
  if(!resting||accepted)return true
  if(!pending){open.value=true;pending=new Promise(done=>resolve=done)}
  return pending
 }
 watch(()=>identity.account?.id,()=>{cancel();accepted=false},{flush:'sync'})
 onBeforeUnmount(()=>{disposed=true;cancel()})
 return {open,request,cancel,accept:()=>settle(true),decline:()=>settle(false)}
}
