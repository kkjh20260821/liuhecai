// Source/local tutorial layout comparison; only authentication may send writes.
const fs = require('node:fs')
const path = require('node:path')
const crypto = require('node:crypto')
const { chromium } = require('../../frontend/node_modules/playwright')
const root = path.resolve(__dirname, '../..')
const phase = process.argv[2] || 'before'
if (!['before', 'after'].includes(phase)) throw Error('Use before or after')
const out = path.join(root, 'docs/verification/tutorial-layout-20261127')
const sizes = [{name:'desktop',width:1440,height:900},{name:'medium',width:980,height:900},{name:'narrow',width:690,height:900},{name:'mobile',width:390,height:844}]
const selectors = {
  source: {root:'.account-center',head:'.account-page-head',icon:'.account-page-icon',title:'.account-page-head h1',subtitle:'.account-page-head p',grid:'.tutorial-page',intro:'.tutorial-intro',introTitle:'.tutorial-intro h2',steps:'.tutorial-steps',card:'.tutorial-steps article',number:'.step-number',cardIcon:'.tutorial-steps article>i',cardSvg:'.tutorial-steps article>i .ui-icon',category:'.tutorial-steps small',cardTitle:'.tutorial-steps h3',description:'.tutorial-steps p',link:'.tutorial-steps a',tip:'.tutorial-tip',tipTitle:'.tutorial-tip h3',tipText:'.tutorial-tip p'},
  local: {root:'.help-center',head:'.help-heading',icon:'.help-heading>span',title:'.help-heading h1',subtitle:'.help-heading p',grid:'.help-tutorial',intro:'.help-intro',introTitle:'.help-intro h2',steps:'.help-steps',card:'.help-steps article',number:'.help-step-number',cardIcon:'.help-steps article>i',cardSvg:'.help-steps article>i svg',category:'.help-steps small',cardTitle:'.help-steps h3',description:'.help-steps p',link:'.help-steps a',tip:'.help-tip',tipTitle:'.help-tip h3',tipText:'.help-tip p'}
}
;(async()=>{
  fs.mkdirSync(out,{recursive:true})
  const browser = await chromium.launch({channel:'msedge',headless:true})
  const result = {capturedAt:new Date().toISOString(),phase,scope:'Tutorial page layout; source and local writes blocked except supplied-session authentication; no business writes',pages:[],sessions:[]}
  try {
    for (const name of phase==='before'?['source','local']:['local']) {
      const origin=name==='source'?'https://www.dafuhao.co':'http://127.0.0.1:5180'
      const credentials = name==='source'?[process.env.SOURCE_ACCESS,process.env.SOURCE_EMAIL,process.env.SOURCE_PASSWORD]:[process.env.DEMO_ACCESS_CODE||'local-demo-gate',process.env.DEMO_LOGIN||'demo@example.test',process.env.DEMO_PASSWORD||'ChangeMe_12345']
      if(credentials.some(x=>!x))throw Error('Missing source credentials in environment')
      const context=await browser.newContext({viewport:sizes[0],locale:'zh-CN',timezoneId:'Asia/Shanghai'})
      const page=await context.newPage(),errors=[],blocked=[];let authenticated=false,accountSlot=null
      page.on('request',request=>{if(new URL(request.url()).pathname==='/api/auth/login')accountSlot=request.headers()['x-dfh-account-slot']||null})
      page.on('pageerror',e=>errors.push(e.message))
      await page.route('**/api/**',async route=>{
        const request=route.request(),pathname=new URL(request.url()).pathname
        if(!['GET','HEAD','OPTIONS'].includes(request.method())&&!['/api/auth/access','/api/auth/login','/api/auth/logout'].includes(pathname)){
          blocked.push({method:request.method(),path:pathname});return route.abort('blockedbyclient')
        }
        return route.continue()
      })
      try{
        await page.goto(origin+'/login',{waitUntil:'domcontentloaded'})
        await page.getByRole('textbox',{name:'access',exact:true}).fill(credentials[0]);await page.getByRole('button',{name:'下一步',exact:true}).click()
        await page.locator('input[type=password]').waitFor()
        await page.locator('input[type=email],input[autocomplete=email],input').first().fill(credentials[1]);await page.locator('input[type=password]').fill(credentials[2])
        await page.getByRole('button',{name:'登录',exact:true}).click();await page.waitForURL(url=>url.pathname==='/');authenticated=true
        for(const viewport of sizes){
          await page.setViewportSize({width:viewport.width,height:viewport.height})
          const response=await page.goto(origin+'/tutorials',{waitUntil:'domcontentloaded'})
          await page.locator(selectors[name].card).first().waitFor();await page.evaluate(()=>document.fonts.ready)
          await page.waitForTimeout(350)
          const boxes=await page.evaluate(map=>Object.fromEntries(Object.entries(map).map(([key,selector])=>[key,[...document.querySelectorAll(selector)].map(n=>{
            const r=n.getBoundingClientRect(),s=getComputedStyle(n)
            return {x:r.x,y:r.y,width:r.width,height:r.height,text:n.tagName==='SVG'?'':n.innerText,css:Object.fromEntries(['fontSize','lineHeight','fontWeight','color','backgroundColor','borderRadius','padding','margin','display','position','gridTemplateColumns','gap'].map(k=>[k,s[k]]))}
          })])),selectors[name])
          const file=`${name}-${phase}-${viewport.name}.png`
          await page.screenshot({path:path.join(out,file),fullPage:true,animations:'disabled'})
          const overflow=await page.evaluate(()=>document.documentElement.scrollWidth>innerWidth)
          result.pages.push({name,viewport,status:response.status(),file,overflow,boxes})
        }
      }finally{
        let logout=null
        if(authenticated){
          const response=await context.request.post(origin+'/api/auth/logout',{data:{},headers:accountSlot?{'X-DFH-Account-Slot':accountSlot}:{}})
          const payload=await response.json();logout=response.status()===200&&String(payload.code)==='0'
        }
        result.sessions.push({name,errors,blocked,logout})
        await context.close()
      }
    }
    const hashes={};for(const name of ['index-DcC56Mes.css','AccountCenterView-IoeOmBYU.js'])hashes[name]=crypto.createHash('sha256').update(fs.readFileSync(path.join(root,'docs/evidence/source-assets',name))).digest('hex')
    result.savedSourceHashes=hashes
    fs.writeFileSync(path.join(out,phase+'.json'),JSON.stringify(result,null,2))
    console.log(JSON.stringify({phase,pages:result.pages.length,sessions:result.sessions,overflow:result.pages.filter(x=>x.overflow).length}))
  }finally{await browser.close()}
})().catch(e=>{console.error(e.message);process.exitCode=1})
