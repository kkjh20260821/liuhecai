// Header geometry and menu observation; block all business writes on both sites.
const fs=require('node:fs'),path=require('node:path')
const {chromium}=require('../../frontend/node_modules/playwright')
const root=path.resolve(__dirname,'../..'),observeMenus=process.argv.includes('--menus'),out=path.join(root,'docs/verification',observeMenus?'shell-settings-layout-20261127':'shell-layout-20261127')
const phase=process.argv[2]||'before'
if(!['before','after'].includes(phase))throw Error('Use before or after')
const sizes=[{name:'desktop',width:1440,height:900},{name:'medium',width:980,height:900},{name:'narrow',width:690,height:900},{name:'mobile',width:390,height:844}]
const selectors={source:{bar:'.management-header',row:'.header-row',brand:'.dfh-logo',logo:'.dfh-logo img',title:'.dfh-logo b',nav:'.top-nav',link:'.top-nav a',actions:'.account-nav',avatar:'.account-identity>i',name:'.account-identity>b',settings:'.settings-trigger',refresh:'.header-utility-action:not(.is-logout)',logout:'.is-logout',menu:'.settings-menu',menuItem:'.settings-menu-list>button,.settings-menu-list>a'},local:{bar:'.business-header',row:'.business-header-row',brand:'.brand',logo:'.brand-logo',title:'.brand-title',nav:'.main-nav',link:'.main-nav a',actions:'.top-actions',avatar:'.account-avatar',name:'.user-initial',settings:'.settings-anchor>.shell-action',refresh:'.top-actions>.shell-action:not(:last-child)',logout:'.top-actions>.shell-action:last-child',menu:'.account-settings',menuItem:'.settings-item'}}
;(async()=>{
 fs.mkdirSync(out,{recursive:true});const browser=await chromium.launch({channel:'msedge',headless:true})
 const result={capturedAt:new Date().toISOString(),phase,scope:'Source/local shared header; authentication writes only; local GET displayName projection for matching label geometry',pages:[],sessions:[]}
 let sourceDisplayName=phase==='after'?JSON.parse(fs.readFileSync(path.join(out,'before.json'),'utf8')).sourceDisplayName:null
 try{
  for(const name of phase==='before'?['source','local']:['local']){
   const origin=name==='source'?'https://www.dafuhao.co':'http://127.0.0.1:5180'
   const credentials=name==='source'?[process.env.SOURCE_ACCESS,process.env.SOURCE_EMAIL,process.env.SOURCE_PASSWORD]:[process.env.DEMO_ACCESS_CODE||'local-demo-gate',process.env.DEMO_LOGIN||'demo@example.test',process.env.DEMO_PASSWORD||'ChangeMe_12345']
   if(credentials.some(x=>!x))throw Error('Missing supplied source credentials in environment')
   const context=await browser.newContext({viewport:{width:1440,height:900},locale:'zh-CN',timezoneId:'Asia/Shanghai'})
   const page=await context.newPage(),errors=[],blocked=[];let authenticated=false,slot=null
   page.on('pageerror',e=>errors.push(e.message));page.on('request',r=>{if(new URL(r.url()).pathname==='/api/auth/login')slot=r.headers()['x-dfh-account-slot']||null})
   await page.route('**/api/**',async route=>{
    const request=route.request(),url=new URL(request.url())
    if(!['GET','HEAD','OPTIONS'].includes(request.method())&&!['/api/auth/access','/api/auth/login','/api/auth/logout'].includes(url.pathname)){blocked.push({method:request.method(),path:url.pathname});return route.abort('blockedbyclient')}
    if(name==='local'&&request.method()==='GET'&&url.pathname==='/api/auth/me'&&sourceDisplayName){const response=await route.fetch(),body=await response.json();if(body.data)(body.data.account||body.data).displayName=sourceDisplayName;return route.fulfill({response,json:body})}
    return route.continue()
   })
   try{
    await page.goto(origin+'/login',{waitUntil:'domcontentloaded'});await page.getByRole('textbox',{name:'access',exact:true}).fill(credentials[0]);await page.getByRole('button',{name:'下一步',exact:true}).click();await page.locator('input[type=password]').waitFor()
    await page.locator('input[type=email],input[autocomplete=email],input').first().fill(credentials[1]);await page.locator('input[type=password]').fill(credentials[2]);await page.getByRole('button',{name:'登录',exact:true}).click();await page.waitForURL(u=>u.pathname==='/');authenticated=true
    for(const viewport of sizes){
     await page.setViewportSize({width:viewport.width,height:viewport.height})
     await page.goto(origin+'/tutorials',{waitUntil:'domcontentloaded'});await page.locator(name==='source'?'.tutorial-steps':'.help-steps').waitFor();await page.evaluate(()=>document.fonts.ready);await page.waitForTimeout(350)
     const boxes=await page.evaluate(map=>Object.fromEntries(Object.entries(map).map(([key,selector])=>[key,[...document.querySelectorAll(selector)].map(n=>{
      const r=n.getBoundingClientRect(),s=getComputedStyle(n)
      return {x:r.x,y:r.y,width:r.width,height:r.height,text:n.innerText||'',className:n.className,css:Object.fromEntries(['display','position','padding','height','minHeight','gap','fontSize','lineHeight','fontWeight','color','backgroundColor','border','gridTemplateColumns','alignItems','justifyContent','margin','boxShadow'].map(k=>[k,s[k]]))}
     })])),selectors[name])
     if(name==='source'&&!sourceDisplayName)sourceDisplayName=boxes.name[0]?.text||null
     const file=`${name}-${phase}-${viewport.name}.png`;await page.screenshot({path:path.join(out,file),fullPage:false,animations:'disabled'})
     let menuObservation=null
     if(observeMenus){
      const trigger=page.locator(selectors[name].settings),menu=page.locator(selectors[name].menu)
      await trigger.hover();await page.waitForTimeout(200)
      const openedOnHover=await menu.isVisible()
      if(!openedOnHover)await trigger.click()
      await menu.waitFor({state:'visible'});await page.waitForTimeout(200)
      menuObservation=await page.evaluate(({menuSelector,itemSelector})=>{
       const menu=document.querySelector(menuSelector),r=menu.getBoundingClientRect(),s=getComputedStyle(menu)
       const items=[...document.querySelectorAll(itemSelector)].map(n=>{const b=n.getBoundingClientRect(),center={x:b.x+b.width/2,y:b.y+b.height/2};return{x:b.x,y:b.y,width:b.width,height:b.height,text:n.innerText,hit:document.elementFromPoint(center.x,center.y)?.closest('a,button')===n}})
       return {x:r.x,y:r.y,width:r.width,height:r.height,position:s.position,overflowX:s.overflowX,overflowY:s.overflowY,items}
      },{menuSelector:selectors[name].menu,itemSelector:selectors[name].menuItem})
      menuObservation.openedOnHover=openedOnHover
      await page.screenshot({path:path.join(out,`${name}-${phase}-${viewport.name}-menu.png`),fullPage:false,animations:'disabled'})
     }
     result.pages.push({name,viewport,boxes,file,menuObservation,overflow:await page.evaluate(()=>document.documentElement.scrollWidth>innerWidth)})
    }
   }finally{
    let logout=null;if(authenticated){const r=await context.request.post(origin+'/api/auth/logout',{data:{},headers:slot?{'X-DFH-Account-Slot':slot}:{}});const p=await r.json();logout=r.status()===200&&String(p.code)==='0'}
    result.sessions.push({name,errors,blocked,logout});await context.close()
   }
  }
  result.sourceDisplayName=sourceDisplayName;fs.writeFileSync(path.join(out,phase+'.json'),JSON.stringify(result,null,2));console.log(JSON.stringify({phase,pages:result.pages.length,sessions:result.sessions,sourceDisplayName}))
 }finally{await browser.close()}
})().catch(e=>{console.error(e.message);process.exitCode=1})
