import {nextTick,onBeforeUpdate,onMounted,onUnmounted,onUpdated,ref,watch} from 'vue'

// Keep the first surviving visible row in place; do not anchor a different query scope.
function captureAnchor(viewport){
 if(!viewport)return
 let owner=viewport
 while(owner&&!(['auto','scroll'].includes(getComputedStyle(owner).overflowY)&&owner.scrollHeight>owner.clientHeight))owner=owner.parentElement
 if((owner?owner.scrollTop:window.scrollY)===0)return
 const bounds=owner?owner.getBoundingClientRect():{top:0,bottom:innerHeight}
 const header=owner===viewport?viewport.querySelector('thead')?.getBoundingClientRect().height||0:0
 const rows=[...viewport.querySelectorAll('tbody tr')].map(element=>({element,top:element.getBoundingClientRect().top,bottom:element.getBoundingClientRect().bottom}))
  .filter(row=>row.bottom>bounds.top+header&&row.top<bounds.bottom)
 if(!rows.length)return
 return ()=>{
  const row=rows.find(row=>row.element.isConnected&&viewport.contains(row.element));if(!row)return
  const delta=row.element.getBoundingClientRect().top-row.top
  if(Math.abs(delta)>.5)(owner||window).scrollBy({top:delta,behavior:'instant'})
 }
}

export function useWorkbenchViewport(viewport,{enabled,scope}){
 const scrollbar=ref(null),visible=ref(false),contentWidth=ref(0),viewportWidth=ref(0),leftOffset=ref(0),target=ref(null)
 let observer,scrollOwner,frame=0,restore,lastScope=scope(),disposed=false
 function syncFromTable(){if(viewport.value&&scrollbar.value&&Math.abs(scrollbar.value.scrollLeft-viewport.value.scrollLeft)>1)scrollbar.value.scrollLeft=viewport.value.scrollLeft}
 function syncFromScrollbar(){if(viewport.value&&scrollbar.value&&Math.abs(viewport.value.scrollLeft-scrollbar.value.scrollLeft)>1)viewport.value.scrollLeft=scrollbar.value.scrollLeft}
 function measure(){
  frame=0;if(disposed)return
  const table=viewport.value,workspace=table?.closest('.sales-workspace')
  target.value=workspace||null;contentWidth.value=table?.scrollWidth||0;viewportWidth.value=table?.clientWidth||0
  if(enabled()&&table&&workspace&&scrollOwner&&innerWidth>760){
   const bounds=table.getBoundingClientRect(),scroll=scrollOwner.getBoundingClientRect(),parent=workspace.getBoundingClientRect()
   leftOffset.value=bounds.left+table.clientLeft-parent.left-workspace.clientLeft-parseFloat(getComputedStyle(workspace).paddingLeft||0)
   visible.value=table.scrollWidth>table.clientWidth+1&&bounds.top<scroll.bottom-(visible.value?0:18)&&bounds.bottom>scroll.top
  }else visible.value=false
  nextTick(syncFromTable)
 }
 function schedule(){if(!disposed&&!frame)frame=requestAnimationFrame(measure)}
 function bind(){
  observer?.disconnect();scrollOwner?.removeEventListener('scroll',schedule)
  scrollOwner=viewport.value?.closest('.sales-results-scroll')||null
  scrollOwner?.addEventListener('scroll',schedule,{passive:true})
  for(const element of [viewport.value,viewport.value?.querySelector('table'),scrollOwner])if(element)observer?.observe(element)
  schedule()
 }
 onBeforeUpdate(()=>{const current=scope();restore=enabled()&&current===lastScope?captureAnchor(viewport.value):undefined;lastScope=current})
 onUpdated(()=>{const pending=restore;restore=undefined;pending?.();schedule()})
 watch(viewport,bind,{flush:'post'});watch(enabled,schedule,{flush:'post'})
 onMounted(()=>{observer=new ResizeObserver(schedule);window.addEventListener('resize',schedule,{passive:true});bind()})
 onUnmounted(()=>{disposed=true;restore=undefined;observer?.disconnect();scrollOwner?.removeEventListener('scroll',schedule);window.removeEventListener('resize',schedule);cancelAnimationFrame(frame)})
 return {scrollbar,visible,contentWidth,viewportWidth,leftOffset,target,syncFromTable,syncFromScrollbar}
}
