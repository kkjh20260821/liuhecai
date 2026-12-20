// Read-only source/local layout measurement. No feedback is sent or marked read.
const fs=require('node:fs'),path=require('node:path'),crypto=require('node:crypto')
const {chromium}=require('../../frontend/node_modules/playwright')
const root=path.resolve(__dirname,'../..'),phase=process.argv[2]||'before'
if(!['before','baseline','after'].includes(phase))throw Error('Use before, baseline or after')
const out=path.join(root,'docs/verification/feedback-layout-20261128')
const sizes=[{name:'desktop',width:1440,height:1000},{name:'medium',width:980,height:1000},{name:'narrow',width:690,height:1000},{name:'mobile',width:390,height:844}]
const selectors={root:'.fc-center',hero:'.fc-hero',eyebrow:'.fc-eyebrow',title:'.fc-hero h1',subtitle:'.fc-hero p',private:'.fc-private',actions:'.fc-hero-actions',refresh:'.fc-hero-actions .fc-button:not(.fc-primary)',publish:'.fc-hero-actions .fc-primary',stats:'.fc-stats',stat:'.fc-stats>button',statLabel:'.fc-stats>button>span',statValue:'.fc-stats strong',statHint:'.fc-stats small',filters:'.fc-filters',tabs:'.fc-tabs',tab:'.fc-tabs button',search:'.fc-search',searchInput:'.fc-search input',layout:'.fc-layout',sidebar:'.fc-sidebar',list:'.fc-list-panel',listHeader:'.fc-list-panel>header',listTitle:'.fc-list-panel h2',listEmpty:'.fc-list-empty',workspace:'.fc-workspace',empty:'.fc-detail-empty',tip:'.fc-guide',create:'.fc-create',createHeader:'.fc-create>header',createTitle:'.fc-create h2',categories:'.fc-categories',category:'.fc-categories button',field:'.fc-field',input:'.fc-field input',textarea:'.fc-field textarea',upload:'.fc-upload',submit:'.fc-create footer',createNote:'.fc-recipient'}
const sourceSelectors={root:'.fb-main',hero:'.fb-page-head',eyebrow:'.fb-eyebrow',title:'.fb-page-head h1',subtitle:'.fb-subtitle',private:'.fb-private-label',actions:'.fb-head-actions',refresh:'.fb-head-actions .fb-button:not(.primary)',publish:'.fb-head-actions .primary',stats:'.fb-stats',stat:'.fb-stat',statLabel:'.fb-stat-label',statValue:'.fb-stat strong',statHint:'.fb-stat small',filters:'.fb-toolbar',tabs:'.fb-filter-tabs',tab:'.fb-filter-tabs button',search:'.fb-search',searchInput:'.fb-search input',layout:'.fb-columns',sidebar:'.fb-list',list:'.fb-list',listHeader:'.fb-list-title',listTitle:'.fb-list-title strong',listEmpty:'.fb-list .fb-empty',workspace:'.fb-detail',empty:'.fb-detail-empty',tip:'.fb-writing-guide',create:'.fb-compose',createHeader:'.fb-compose>.fb-detail-title',createTitle:'.fb-compose h2',categories:'.fb-category-options',category:'.fb-category-options button',field:'.fb-compose .fb-field',input:'.fb-compose .fb-field input',textarea:'.fb-compose .fb-field textarea',upload:'.fb-compose .feedback-image-input',submit:'.fb-compose .fb-action-row',createNote:'.fb-compose .fb-recipient'}
;(async()=>{
 fs.mkdirSync(out,{recursive:true});const browser=await chromium.launch({channel:'msedge',headless:true})
 const result={capturedAt:new Date().toISOString(),phase,scope:'Feedback empty-state and create form geometry only; auth writes allowed, all business writes blocked; local GET empty projection only',pages:[],sessions:[]}
 try{
  for(const name of phase==='before'?['source','local']:['local']){
   const origin=name==='source'?'https://www.dafuhao.co':'http://127.0.0.1:5180'
   const credentials=name==='source'?[process.env.SOURCE_ACCESS,process.env.SOURCE_EMAIL,process.env.SOURCE_PASSWORD]:[process.env.DEMO_ACCESS_CODE||'local-demo-gate',process.env.DEMO_LOGIN||'demo@example.test',process.env.DEMO_PASSWORD||'ChangeMe_12345']
   if(credentials.some(v=>!v))throw Error('Missing login environment')
   const context=await browser.newContext({viewport:{width:1440,height:1000},locale:'zh-CN',timezoneId:'Asia/Shanghai'}),page=await context.newPage()
   const map=name==='source'?sourceSelectors:selectors
   const errors=[],blocked=[],styles=[],pending=[];let authenticated=false,slot=null
   page.on('pageerror',e=>errors.push(e.message));page.on('request',r=>{if(new URL(r.url()).pathname==='/api/auth/login')slot=r.headers()['x-dfh-account-slot']||null})
   page.on('response',r=>{if(name==='source'&&/Feedback.*\.css/.test(r.url()))pending.push(r.body().then(body=>styles.push({path:new URL(r.url()).pathname,status:r.status(),sha256:crypto.createHash('sha256').update(body).digest('hex')})).catch(()=>{}))})
   await page.route('**/api/**',async route=>{
    const request=route.request(),url=new URL(request.url())
    if(!['GET','HEAD','OPTIONS'].includes(request.method())&&!['/api/auth/access','/api/auth/login','/api/auth/logout'].includes(url.pathname)){blocked.push({method:request.method(),path:url.pathname});return route.abort('blockedbyclient')}
    if(name==='local'&&request.method()==='GET'&&['/api/feedback','/api/feedback/overview'].includes(url.pathname)){
     const response=await route.fetch(),body=await response.json()
     if(url.pathname.endsWith('/overview')){body.data.archived=0;body.data.unread=0;body.data.counts={open:0,processing:0,confirm:0,closed:0,adminClosed:0}}
     else{body.data.items=[];body.data.total=0}
     return route.fulfill({response,json:body})
    }
    return route.continue()
   })
   try{
    await page.goto(origin+'/login',{waitUntil:'domcontentloaded'});await page.getByRole('textbox',{name:'access',exact:true}).fill(credentials[0]);await page.getByRole('button',{name:'下一步',exact:true}).click();await page.locator('input[type=password]').waitFor();await page.locator('input[type=email],input[autocomplete=email],input').first().fill(credentials[1]);await page.locator('input[type=password]').fill(credentials[2]);await page.getByRole('button',{name:'登录',exact:true}).click();await page.waitForURL(u=>u.pathname==='/');authenticated=true
    for(const viewport of sizes){
     await page.setViewportSize({width:viewport.width,height:viewport.height});const response=await page.goto(origin+'/feedback',{waitUntil:'domcontentloaded'});await page.locator(map.hero).waitFor();await page.waitForFunction(selector=>{const button=document.querySelector(selector);return button&&!button.disabled&&!button.textContent.includes('读取')},map.refresh);await page.waitForFunction(({root,refresh})=>{const n=document.querySelector(root);return n&&n.querySelector('.fc-hero-actions>small,.fb-live')?.textContent.trim()==='实时更新'&&!n.textContent.includes('正在加载反馈')&&!n.textContent.includes('正在读取反馈')&&!document.querySelector(refresh)?.disabled},{root:map.root,refresh:map.refresh},{timeout:15000});await page.waitForTimeout(300);await page.evaluate(()=>document.fonts.ready)
     for(const state of ['empty','create']){
      if(state==='create'){await page.getByRole('button',{name:/发布反馈/}).click();await page.locator(map.create).waitFor()}
      await page.waitForTimeout(180)
      const measured=await page.evaluate(map=>{
       const boxes=Object.fromEntries(Object.entries(map).map(([key,selector])=>[key,[...document.querySelectorAll(selector)].map(n=>{const r=n.getBoundingClientRect(),s=getComputedStyle(n);return{x:r.x+scrollX,y:r.y+scrollY,width:r.width,height:r.height,text:n.innerText,css:Object.fromEntries(['fontFamily','fontSize','fontWeight','lineHeight','padding','margin','boxSizing','display','minHeight','gridTemplateColumns','gap','borderWidth','borderRadius'].map(k=>[k,s[k]]))}})]))
       const parents=[];for(let n=document.querySelector(map.root);n&&parents.length<4;n=n.parentElement){const r=n.getBoundingClientRect(),s=getComputedStyle(n);parents.push({tag:n.tagName,classes:n.className,x:r.x+scrollX,y:r.y+scrollY,width:r.width,height:r.height,padding:s.padding,lineHeight:s.lineHeight,fontSize:s.fontSize})}
       return {boxes,parents,scrollY,overflow:document.documentElement.scrollWidth>innerWidth}
      },map)
      const file=`${name}-${phase}-${viewport.name}-${state}.png`;await page.screenshot({path:path.join(out,file),fullPage:true,animations:'disabled'});result.pages.push({name,viewport,state,status:response.status(),file,...measured})
     }
    }
   }finally{
    let logout=null;if(authenticated){const r=await context.request.post(origin+'/api/auth/logout',{data:{},headers:slot?{'X-DFH-Account-Slot':slot}:{}});const body=await r.json();logout=r.status()===200&&String(body.code)==='0'}
    await Promise.allSettled(pending);result.sessions.push({name,errors,blocked,logout,styles});await context.close()
   }
  }
  fs.writeFileSync(path.join(out,phase+'.json'),JSON.stringify(result,null,2));console.log(JSON.stringify({phase,pages:result.pages.length,sessions:result.sessions,overflowCount:result.pages.filter(v=>v.overflow).length}))
 }finally{await browser.close()}
})().catch(e=>{console.error(e.message);process.exitCode=1})
