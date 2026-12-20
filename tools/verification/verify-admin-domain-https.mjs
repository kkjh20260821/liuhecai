// Real loopback HTTPS transport and webman Host routing; isolated state, no source requests.
import assert from 'node:assert/strict'
import fs from 'node:fs/promises'
import path from 'node:path'
import https from 'node:https'
import http from 'node:http'
import net from 'node:net'
import {spawn,execFileSync} from 'node:child_process'
const root=path.resolve('.'),run=crypto.randomUUID(),directory=path.join(root,'backend/runtime','domain-https-'+run)
const state=path.join(directory,'state.json'),children=[],evidence={observedAt:new Date().toISOString(),scope:'Isolated loopback TLS, private test CA, actual PHP cURL and two webman processes; no external DNS/network',success:false,checks:[]}
const check=(ok,label)=>{assert.ok(ok,label);evidence.checks.push(label)}
async function available(port){const server=net.createServer();await new Promise((resolve,reject)=>server.once('error',reject).listen(port,'127.0.0.1',resolve));await new Promise(resolve=>server.close(resolve))}
for(const port of [443,8792,8793])await available(port)
await fs.mkdir(directory,{recursive:false})
const configuration=path.join(directory,'openssl.cnf'),cert=path.join(directory,'cert.pem'),key=path.join(directory,'key.pem'),untrustedCert=path.join(directory,'untrusted-cert.pem'),untrustedKey=path.join(directory,'untrusted-key.pem')
await fs.writeFile(configuration,'[req]\ndistinguished_name=dn\nx509_extensions=v3\nprompt=no\n[dn]\nCN=127.0.0.1\n[v3]\nsubjectAltName=IP:127.0.0.1\nbasicConstraints=critical,CA:TRUE\nkeyUsage=critical,digitalSignature,keyEncipherment,keyCertSign\n')
const php='$options=["config"=>$argv[1],"private_key_bits"=>2048,"private_key_type"=>OPENSSL_KEYTYPE_RSA,"digest_alg"=>"sha256","x509_extensions"=>"v3"]; $key=openssl_pkey_new($options);$csr=openssl_csr_new(["commonName"=>"127.0.0.1"],$key,$options);$crt=openssl_csr_sign($csr,null,$key,2,$options);if(!$crt||!openssl_pkey_export_to_file($key,$argv[2],null,$options)||!openssl_x509_export_to_file($crt,$argv[3]))throw new RuntimeException("Test certificate generation failed");'
execFileSync('php',['-r',php,configuration,key,cert],{windowsHide:true,stdio:'pipe'})
execFileSync('php',['-r',php,configuration,untrustedKey,untrustedCert],{windowsHide:true,stdio:'pipe'})
let tls,tlsMode='valid'
async function start(port){const child=spawn('php',['windows.php'],{cwd:path.join(root,'backend'),windowsHide:true,env:{...process.env,DB_DRIVER:'json',DFH_STATE_PATH:state,APP_HOST:'127.0.0.1',APP_PORT:String(port),APP_ENV:'local',WEBMAN_WORKERS:'1',QUICK_WORKER_ENABLED:'false',DEMO_ADMIN_LOGIN:'tls-root@example.test',DEMO_ADMIN_PASSWORD:'TlsRoot_12345',DEMO_ACCESS_CODE:'local-demo-gate',DEMO_LOGIN:'tls-primary@example.test',DEMO_PASSWORD:'TlsPrimary_12345',DOMAIN_PLATFORM_HOSTS:'localhost',DOMAIN_TARGET_ADDRESSES:'127.0.0.1',DOMAIN_BINDABLE_IPS:'127.0.0.1',DOMAIN_CA_FILE:cert}});children.push(child);let logs='';child.stdout.on('data',d=>logs+=d);child.stderr.on('data',d=>logs+=d)
 for(let i=0;i<60;i++){if(child.exitCode!==null)throw Error('Webman exited: '+logs);try{const r=await fetch('http://127.0.0.1:'+port+'/health',{signal:AbortSignal.timeout(500)});if(r.ok)return}catch{}await new Promise(r=>setTimeout(r,100))}throw Error('Webman health timeout')}
const jar=()=>new Map(),rootCookies=jar()
async function request(port,host,url,{cookies=rootCookies,method='GET',body,expected=200,headers={}}={}){
 const payload=body===undefined?undefined:JSON.stringify(body)
 const response=await new Promise((resolve,reject)=>{const req=http.request({hostname:'127.0.0.1',port,path:url,method,headers:{Host:host,Accept:'application/json','Content-Type':'application/json',...(payload===undefined?{}:{'Content-Length':Buffer.byteLength(payload)}),Cookie:[...cookies].map(([k,v])=>k+'='+v).join('; '),...headers}},res=>{let raw='';res.on('data',d=>raw+=d);res.on('end',()=>resolve({status:res.statusCode,headers:res.headers,raw}))});req.setTimeout(15000,()=>req.destroy(Error('HTTP request timeout')));req.on('error',reject);req.end(payload)})
 for(const value of response.headers['set-cookie']||[]){const pair=value.split(';')[0],i=pair.indexOf('=');cookies.set(pair.slice(0,i),pair.slice(i+1))}
 let result;try{result=JSON.parse(response.raw)}catch{throw Error(`${method} ${url}: HTTP ${response.status}, invalid JSON: ${response.raw.slice(0,200)}`)}assert.equal(response.status,expected,method+' '+url+': '+result.message);return result.data??result
}
const call=(url,options)=>request(8792,'localhost',url,options)
async function business(cookies,username,password,host='localhost'){await request(8792,host,'/api/auth/access',{cookies,method:'POST',body:{accessCode:'local-demo-gate'}});return request(8792,host,'/api/auth/login',{cookies,method:'POST',body:{username,password}})}
try{
 await start(8792);await start(8793)
 const options={key:await fs.readFile(key),cert:await fs.readFile(cert)}
 tls=https.createServer(options,async(req,res)=>{
  if(tlsMode==='wrong-probe'&&req.url==='/api/domain-routing/probe'){res.writeHead(200,{'Content-Type':'application/json'});res.end(JSON.stringify({data:{hostname:'127.0.0.1',adminId:'other',challenge:'wrong'}}));return}
  if(tlsMode==='wrong-home'&&req.url==='/'){res.writeHead(200,{'Content-Type':'text/html'});res.end('<html>Unrelated site</html>');return}
  if(tlsMode==='timeout'){setTimeout(()=>res.end('late'),4500).unref();return}
  if(req.url==='/'){res.writeHead(200,{'Content-Type':'text/html'});res.end(await fs.readFile(path.join(root,'frontend/index.html')));return}
  const upstream=http.request({host:'127.0.0.1',port:8793,path:req.url,method:req.method,headers:{...req.headers,host:'127.0.0.1'}},r=>{res.writeHead(r.statusCode,r.headers);r.pipe(res)})
  upstream.on('error',()=>{res.writeHead(502);res.end()});req.pipe(upstream)
 });await new Promise((resolve,reject)=>tls.once('error',reject).listen(443,'127.0.0.1',resolve))
 await call('/api/admin/auth/login',{method:'POST',body:{username:'tls-root@example.test',password:'TlsRoot_12345'}})
 const role=await call('/api/admin/roles/admins',{method:'POST',headers:{'Idempotency-Key':'tls-create-role-one'},expected:201,body:{username:'tls_role_one',displayName:'TLS验证管理员',password:'TlsRole_12345',permissions:['ADMIN_MEMBERS','ADMIN_OVERVIEW','ADMIN_DATA_CENTER','ADMIN_INVITES','ADMIN_PAYMENTS','ADMIN_ISSUES','ADMIN_AUDIT','BUSINESS_DATA_CENTER']}})
 const p='/api/admin/roles/admins/'+role.userId+'/domain'
 const saved=await call(p,{method:'PUT',body:{hostname:'127.0.0.1',failureRedirectUrl:'https://example.test/failure',expectedRevision:0}});check(saved.status==='PENDING','HTTP save stays pending')
 let verified=await call(p+'/verify',{method:'POST',body:{expectedRevision:saved.revision}});check(verified.status==='ACTIVE'&&verified.checks.length===4,'actual certificate-checked cURL validates TLS homepage and backend probe')
 tls.setSecureContext({key:await fs.readFile(untrustedKey),cert:await fs.readFile(untrustedCert)})
 verified=await call(p+'/verify',{method:'POST',body:{expectedRevision:verified.revision}});check(verified.status==='ERROR'&&verified.lastError.includes('证书'),'actual HTTPS rejects an untrusted certificate')
 tls.setSecureContext(options)
 for(const mode of ['wrong-home','wrong-probe','timeout']){
  tlsMode=mode;const started=performance.now();verified=await call(p+'/verify',{method:'POST',body:{expectedRevision:verified.revision}});check(verified.status==='ERROR'&&verified.lastError&&performance.now()-started<12000,'actual HTTPS rejects '+mode+' within bounded time')
 }
 tlsMode='valid';verified=await call(p+'/verify',{method:'POST',body:{expectedRevision:verified.revision}});check(verified.status==='ACTIVE','valid complete transport recovers from verification errors')
 const own=jar();await business(own,'tls_role_one','TlsRole_12345','127.0.0.1');const center=await request(8792,'127.0.0.1','/api/data-center/snapshot',{cookies:own});check(center.rows.length===49,'dedicated Host accepts linked administrator business login and data')
 const unrelated=jar();await business(unrelated,'tls-primary@example.test','TlsPrimary_12345');await request(8792,'127.0.0.1','/api/data-center/snapshot',{cookies:unrelated,expected:403});check(true,'primary account cookie cannot read another administrator domain')
 await request(8792,'localhost','/api/data-center/snapshot',{cookies:unrelated,headers:{'X-Forwarded-Host':'127.0.0.1'}});check(true,'forwarded Host does not override actual Host routing')
 const fail=await request(8792,'127.0.0.1','/api/domain-routing/login-failure-redirect');check(fail.redirectUrl==='https://example.test/failure','public login failure lookup returns configured HTTPS redirect')
 const actor=jar();await call('/api/admin/auth/login',{cookies:actor,method:'POST',body:{username:'tls_role_one',password:'TlsRole_12345'}})
 for(const endpoint of ['/api/admin/dashboard','/api/admin/members','/api/admin/accounts','/api/admin/payments','/api/admin/issues','/api/admin/audit-logs','/api/admin/module-snapshot?module=data-center'])await call(endpoint,{cookies:actor})
 check(true,'all granted implemented admin read modules accept the linked identity')
 await call('/api/admin/roles',{cookies:actor,expected:403});check(true,'ordinary administrator cannot access super-only role directory')
 const disabled=await call('/api/admin/roles/admins/'+role.userId,{method:'PUT',headers:{'Idempotency-Key':'tls-disable-role-one'},body:{displayName:role.displayName,status:'DISABLED',permissions:role.permissions,expectedRevision:role.revision}})
 const stopped=await request(8792,'127.0.0.1','/api/domain-routing/login-failure-redirect');check(stopped.redirectUrl===null,'disabled owner cannot redirect failed logins')
 await request(8792,'127.0.0.1','/api/data-center/snapshot',{cookies:own,expected:403});check(true,'disabled owner closes the dedicated Host immediately')
 await call('/api/admin/roles/admins/'+role.userId,{method:'PUT',headers:{'Idempotency-Key':'tls-enable-role-one'},body:{displayName:role.displayName,status:'ENABLED',permissions:role.permissions,expectedRevision:disabled.revision}})
 const before=JSON.parse(await fs.readFile(state,'utf8'))
 await call('/api/admin/accounts/'+role.userId+'/status',{method:'PUT',body:{status:'DISABLED',revision:1},expected:403});check(JSON.stringify(JSON.parse(await fs.readFile(state,'utf8')))===JSON.stringify(before),'role cannot be modified through legacy business account route')
 await call(p,{method:'DELETE',body:{expectedRevision:verified.revision}});await request(8792,'127.0.0.1','/api/data-center/snapshot',{cookies:own,expected:403});check(true,'actual HTTP unbind closes the old Host immediately')
 await request(8792,'unconfigured.example.test','/api/auth/access',{method:'POST',body:{accessCode:'local-demo-gate'},expected:403});check(true,'unknown Host cannot become unrestricted platform entry')
 check(Object.keys(before.adminCredentials).length===2,'single created role plus protected root persisted')
 evidence.success=true
}catch(error){evidence.error=error.message;throw error}finally{
 if(tls)await new Promise(resolve=>tls.close(resolve))
 for(const child of children){child.kill();await new Promise(resolve=>{if(child.exitCode!==null)return resolve();child.once('exit',resolve)})}
 for(const file of [key,cert,untrustedKey,untrustedCert,configuration])await fs.unlink(file).catch(()=>{})
 evidence.cleanedUp=true
 await fs.writeFile(path.join(root,'docs/verification/roles-domain-https.json'),JSON.stringify(evidence,null,2)+'\n')
}
console.log(JSON.stringify(evidence,null,2))
