<?php
require __DIR__.'/bootstrap.php';

$base=$argv[1]??'http://127.0.0.1:8788';
if(!in_array(parse_url($base,PHP_URL_HOST),['127.0.0.1','localhost'],true))throw new RuntimeException('Smoke tests only target localhost');
$statePath=getenv('DFH_STATE_PATH');
if(getenv('DB_DRIVER')!=='json'||!$statePath||!preg_match('/^verification-finance-[A-Za-z0-9_-]+\.json$/D',basename($statePath))||realpath(dirname($statePath))!==realpath(__DIR__.'/../runtime'))throw new RuntimeException('Set DB_DRIVER=json and DFH_STATE_PATH to backend/runtime/verification-finance-<run>.json; start an isolated server with the same environment');
$store=new app\support\JsonStore($statePath);
$passed=0;$marker='smoke_'.bin2hex(random_bytes(8));$jars=[];
function check_admin(bool $condition,string $label): void { global $passed;if(!$condition)throw new RuntimeException('FAIL '.$label);$passed++;echo "PASS $label\n"; }
function jar_admin(): string {global $jars;return $jars[]=tempnam(sys_get_temp_dir(),'dfh-finance-');}
function call_admin(string $method,string $path,?array $data=null,?string $jar=null,?string $key=null): array {
    global $base;$ch=curl_init($base.$path);$headers=['Accept: application/json','Content-Type: application/json'];if($key!==null)$headers[]='Idempotency-Key: '.$key;
    $options=[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_TIMEOUT=>15,CURLOPT_HTTPHEADER=>$headers];
    if($jar){$options[CURLOPT_COOKIEJAR]=$jar;$options[CURLOPT_COOKIEFILE]=$jar;}
    if($data!==null)$options[CURLOPT_POSTFIELDS]=json_encode($data,JSON_UNESCAPED_UNICODE);curl_setopt_array($ch,$options);$raw=curl_exec($ch);$status=curl_getinfo($ch,CURLINFO_RESPONSE_CODE);if($raw===false)throw new RuntimeException(curl_error($ch));curl_close($ch);return [$status,json_decode($raw,true,512,JSON_THROW_ON_ERROR)];
}
$store->update(function(array $s)use($marker){
    $s=app\support\JsonStore::upgrade(app\support\JsonStore::seed());
    $s['orders']=[
        ['id'=>$marker.'_order_1','salespersonId'=>'manager','salespersonName'=>'管理员/补货','lotteryCode'=>'MACAU','issueNumber'=>'2026327','playName'=>'三中三','totalAmount'=>'10.10','status'=>'RECORDED','createdAt'=>'2026-11-24 08:44:38'],
        ['id'=>$marker.'_order_2','salespersonId'=>'manager','salespersonName'=>'管理员/补货','lotteryCode'=>'HONG_KONG','issueNumber'=>'2026327','playName'=>'特码','status'=>'ERROR','createdAt'=>'2026-11-24 09:44:38'],
        ['id'=>$marker.'_order_deleted','lotteryCode'=>'MACAU','issueNumber'=>'2026326','status'=>'DELETED','createdAt'=>'2026-11-23 08:44:38'],
    ];
    $template=$s['members'][0];$s['members']=[];
    for($i=0;$i<23;$i++)$s['members'][]=array_merge($template,['id'=>$marker.'_'.$i,'displayName'=>'测试会员 '.$i,'login'=>'member'.$i.'@example.test','balance'=>'0.00','parentName'=>'测试上级','createdAt'=>'2026-11-24 08:00:00','status'=>$i===22?'SUSPENDED':'ACTIVE']);
    $s['adminAudit']=[['id'=>$marker.'_audit_admin','actor'=>'admin@example.test','action'=>'ACCOUNTING_GRANT_CREATED','entityId'=>'grant-test','createdAt'=>'2026-11-24T08:00:00+08:00','reason'=>'do not return']];
    $s['adminMemberAudit']=[['id'=>$marker.'_audit_member','actor'=>'admin@example.test','action'=>'DISPLAY_NAME','accountId'=>$marker.'_0','requestId'=>$marker.'_request','createdAt'=>'2026-11-24T09:00:00+08:00','reason'=>'private reason','before'=>['displayName'=>'旧名','passwordHash'=>'secret-hash'],'after'=>['displayName'=>'新名','passwordHash'=>'secret-hash']]];
    $child=array_merge(app\support\AccountDirectory::primary($s),['id'=>$marker.'_agent','login'=>'audit-agent@example.test','displayName'=>'本地代理','parentId'=>'demo-account','depth'=>1]);
    app\support\AccountDirectory::save($s,$child);
    $s['accountBusiness'][$child['id']]=['orders'=>[['id'=>$marker.'_child_order','issueNumber'=>'2026327','lotteryCode'=>'MACAU','status'=>'RECORDED','totalAmount'=>'3.00']]];
    $s['pairingSessions']=[['id'=>'pair-audit','status'=>'PENDING']];
    $s['clientDevices']=[['id'=>'device-audit','label'=>'本地测试设备','status'=>'PAIRED']];
    $s['preprocessRules']=[['enabled'=>true,'sourceText'=>'PRIVATE_RULE_TEXT','replacementText'=>'PRIVATE_RULE_REPLACEMENT']];
    $s['quickTasks']=[['id'=>'task-audit','rawText'=>'PRIVATE_ORDER_TEXT','status'=>'COMPLETED']];
    $s['zodiacConfig']=['2026'=>['鼠'=>1]];
    return $s;
});
$admin=jar_admin();$guest=jar_admin();$business=jar_admin();
try {
    [$status]=call_admin('GET','/api/admin/finance-members');check_admin($status===401,'anonymous admin denied');
    [$status]=call_admin('POST','/api/auth/access',['accessCode'=>getenv('DEMO_ACCESS_CODE')?:'local-demo-gate'],$business);check_admin($status===200,'business gate');
    [$status]=call_admin('POST','/api/auth/login',['username'=>getenv('DEMO_LOGIN')?:'demo@example.test','password'=>getenv('DEMO_PASSWORD')?:'ChangeMe_12345'],$business);check_admin($status===200,'business login');
    [$status]=call_admin('GET','/api/admin/finance-members',null,$business);check_admin($status===401,'business session cannot read admin members');
    [$status]=call_admin('GET','/api/admin/data-management/status',null,$business);check_admin($status===401,'business session cannot read platform runtime status');
    [$status]=call_admin('POST','/api/admin/auth/login',['login'=>getenv('DEMO_ADMIN_LOGIN')?:'admin@example.test','password'=>getenv('DEMO_ADMIN_PASSWORD')?:'ChangeAdmin_12345'],$admin);check_admin($status===200,'admin login');
    [$status,$body]=call_admin('GET','/api/admin/data-management/status',null,$admin);check_admin($status===200&&$body['data']['readOnly']===true&&$body['data']['telemetry']['cpu']===null&&$body['data']['queue']['status']==='UNINSTRUMENTED','runtime status is read-only and missing telemetry stays explicit');
    [$status]=call_admin('GET','/api/admin/audit',null,$business);check_admin($status===401,'business session cannot read admin audit');
    [$status,$body]=call_admin('GET','/api/admin/audit?page=1&pageSize=20',null,$admin);
    $auditJson=json_encode($body,JSON_UNESCAPED_UNICODE);
    check_admin($status===200&&$body['data']['readOnly']===true&&$body['data']['total']===2&&$body['data']['items'][0]['source']==='MEMBER'&&!str_contains($auditJson,'secret-hash')&&!str_contains($auditJson,'private reason'),'audit readback is normalized and excludes sensitive values');
    [$status,$body]=call_admin('GET','/api/admin/audit?action=ACCOUNTING_GRANT_CREATED&source=ADMIN',null,$admin);
    check_admin($status===200&&$body['data']['total']===1&&$body['data']['items'][0]['id']===$marker.'_audit_admin','audit action and source filters');
    [$status,$body]=call_admin('GET','/api/admin/audit-logs?actionCode=ACCOUNTING_GRANT_CREATED&keyword=grant-test&page=1&pageSize=50',null,$admin);
    check_admin($status===200&&$body['data']['total']===1&&$body['data']['items'][0]['targetId']==='grant-test','source audit-logs read alias maps actionCode and keyword filters');
    [$status]=call_admin('GET','/api/admin/audit-logs?action=FIRST&actionCode=SECOND',null,$admin);check_admin($status===422,'audit alias rejects conflicting action filters');
    [$status]=call_admin('GET','/api/admin/audit?password=secret',null,$admin);check_admin($status===422,'audit rejects unknown scope parameters');
    [$status]=call_admin('GET','/api/admin/module-snapshot?module=data-center',null,$business);check_admin($status===401,'business session cannot read platform module snapshot');
    [$status,$body]=call_admin('GET','/api/admin/module-snapshot?module=data-center',null,$admin);
    check_admin($status===200&&$body['data']['readOnly']===true&&count($body['data']['rows'])===2&&$body['data']['rows'][1]['orderCount']===1,'admin data center snapshot maps account-separated local orders');
    foreach(['wechat-config','security-config','parser-rules','regression-cases','zodiac','roles'] as $module){
        [$status,$body]=call_admin('GET','/api/admin/module-snapshot?module='.$module,null,$admin);
        check_admin($status===200&&$body['data']['module']===$module&&$body['data']['readOnly']===true,'read-only admin module snapshot '.$module);
    }
    [$status,$body]=call_admin('GET','/api/admin/module-snapshot?module=parser-rules',null,$admin);
    $snapshotJson=json_encode($body,JSON_UNESCAPED_UNICODE);
    check_admin(!str_contains($snapshotJson,'PRIVATE_RULE_TEXT')&&!str_contains($snapshotJson,'PRIVATE_RULE_REPLACEMENT'),'parser snapshot omits rule source and replacement text');
    [$status,$body]=call_admin('GET','/api/admin/module-snapshot?module=regression-cases',null,$admin);
    check_admin(!str_contains(json_encode($body,JSON_UNESCAPED_UNICODE),'PRIVATE_ORDER_TEXT'),'regression snapshot omits raw incoming order text');
    [$status]=call_admin('GET','/api/admin/module-snapshot?module=data-center&ownerId=other',null,$admin);check_admin($status===422,'module snapshot rejects arbitrary account scope parameters');
    [$status,$body]=call_admin('GET','/api/admin/order-statistics?lotteryCode=ALL',null,$admin);check_admin($status===200&&$body['data']['scope']['settlementVerified']===false&&$body['data']['summary']['orderCount']===3&&$body['data']['summary']['amount']==='13.10'&&$body['data']['summary']['unknownAmountCount']===1,'order statistics preserve known/unknown amounts across the full local fixture and exclude deleted rows');
    [$status,$body]=call_admin('GET','/api/admin/order-statistics?lotteryCode=MACAU',null,$admin);check_admin($status===200&&$body['data']['summary']['orderCount']===2&&$body['data']['issues'][0]['errors']===0,'order statistics filters single market');
    [$status]=call_admin('GET','/api/admin/order-statistics?lotteryCode=UNKNOWN',null,$admin);check_admin($status===422,'order statistics rejects unknown market');
    [$status]=call_admin('GET','/api/admin/order-statistics?lotteryCode=ALL&ownerId=other',null,$admin);check_admin($status===422,'order statistics rejects unverified arbitrary owner scope');
    [$status,$body]=call_admin('GET','/api/admin/issues',null,$admin);check_admin($status===200&&$body['data']['readOnly']===true&&count($body['data']['markets'])===2,'admin issue overview is read-only and includes both markets');
    [$status]=call_admin('GET','/api/admin/issues?lotteryCode=MACAU',null,$admin);check_admin($status===422,'admin issue overview rejects query scope');
    [$status,$body]=call_admin('GET','/api/admin/finance-members?page=1&pageSize=20',null,$admin);
    check_admin($status===200&&$body['data']['total']===23&&count($body['data']['items'])===20&&str_starts_with($body['data']['items'][0]['id'],$marker),'HTTP server uses isolated fixture before any wallet mutation');
    $firstIds=array_column($body['data']['items'],'id');
    [$status,$body]=call_admin('GET','/api/admin/finance-members?page=2&pageSize=20',null,$admin);check_admin(count($body['data']['items'])===3&&!array_intersect($firstIds,array_column($body['data']['items'],'id')),'member second page without overlaps');
    [$status,$body]=call_admin('GET','/api/admin/finance-members?keyword=member2%40example.test',null,$admin);check_admin($body['data']['total']===1,'member keyword search');
    [$status,$body]=call_admin('GET','/api/admin/finance-members?status=SUSPENDED',null,$admin);check_admin($body['data']['total']===1,'member status filter');
    $path='/api/admin/members/'.$marker.'_0/wallet/';$key=$marker.'_first';
    [$status,$body]=call_admin('POST',$path.'recharge',['amount'=>'0.10','remark'=>'精确入账'],$admin,$key);check_admin($status===201&&$body['data']['member']['balance']==='0.10','first recharge exact response');$firstPayment=$body['data']['payment']['id'];
    [$status,$body]=call_admin('GET','/api/admin/finance-members?keyword=member0%40example.test',null,$admin);check_admin($body['data']['items'][0]['balance']==='0.10','first recharge persisted readback');
    [$status,$body]=call_admin('POST',$path.'recharge',['amount'=>'0.10','remark'=>'精确入账'],$admin,$key);check_admin($status===200&&$body['data']['payment']['id']===$firstPayment&&$body['data']['replayed']===true,'retry returns same receipt');
    [$status]=call_admin('POST',$path.'recharge',['amount'=>'0.20','remark'=>'精确入账'],$admin,$key);check_admin($status===409,'changed payload with same key rejected');
    [$status,$body]=call_admin('POST',$path.'recharge',['amount'=>'0.20','remark'=>'精确入账'],$admin,$marker.'_second');check_admin($status===201&&$body['data']['member']['balance']==='0.30','0.10 plus 0.20 exact balance');
    [$status,$body]=call_admin('POST',$path.'debit',['amount'=>'0.10','remark'=>'测试下分'],$admin,$marker.'_debit');check_admin($status===201&&$body['data']['member']['balance']==='0.20'&&$body['data']['payment']['balanceBefore']==='0.30','debit records before and after');
    [$status,$body]=call_admin('GET','/api/admin/finance-members?keyword=member0%40example.test',null,$admin);check_admin($body['data']['items'][0]['balance']==='0.20','debit persisted readback');
    [$status,$body]=call_admin('GET','/api/admin/dashboard',null,$admin);check_admin($status===200&&$body['data']['paymentCount']===3&&$body['data']['grossAmount']==='0.30'&&$body['data']['debitAmount']==='0.10'&&$body['data']['netAmount']==='0.20','dashboard equals persisted wallet delta');
    foreach(['0','-1','0.001','1e2',[],true,'1000000000.01'] as $invalid){[$status]=call_admin('POST',$path.'recharge',['amount'=>$invalid],$admin,$marker.'_invalid');check_admin($status===422,'invalid wallet amount '.json_encode($invalid));}
    [$status]=call_admin('POST',$path.'debit',['amount'=>'1.00'],$admin,$marker.'_excess');check_admin($status===409,'insufficient balance rejected');
    [$status]=call_admin('POST',$path.'recharge',['amount'=>'1.00'],$admin);check_admin($status===422,'missing idempotency key rejected');
    [$status]=call_admin('POST','/api/admin/members/missing/wallet/recharge',['amount'=>'1.00'],$admin,$marker.'_missing');check_admin($status===404,'missing member rejected');
    [$status]=call_admin('POST','/api/admin/members/'.$marker.'_22/wallet/recharge',['amount'=>'1.00'],$admin,$marker.'_suspended');check_admin($status===409,'suspended member rejected');
    $s=$store->read();check_admin(count($s['payments'])===3&&count($s['walletReceipts'])===3&&count($s['adminAudit'])===4&&$s['members'][0]['balance']==='0.20','rejected and duplicate writes do not alter persisted ledger');
    foreach(['10.00','100.00'] as $i=>$v)call_admin('POST',$path.'recharge',['amount'=>$v,'remark'=>'分页测试'],$admin,$marker.'_sort'.$i);
    [$status,$body]=call_admin('GET','/api/admin/payments?page=1&pageSize=1&sortBy=amount&sortDirection=desc',null,$admin);check_admin($status===200&&count($body['data']['items'])===1&&$body['data']['items'][0]['amount']==='100.00'&&$body['data']['grossAmount']==='110.30'&&$body['data']['total']===5,'numeric sort with full filtered totals across pages');
    [$status,$body]=call_admin('GET','/api/admin/payments?keyword='.urlencode('精确入账'),null,$admin);check_admin($body['data']['total']===2&&$body['data']['grossAmount']==='0.30','keyword searches remarks');
    [$status,$body]=call_admin('GET','/api/admin/payments?transactionType=DEBIT',null,$admin);check_admin($body['data']['total']===1&&$body['data']['netAmount']==='-0.10','negative net amount preserves sign');
    [$status,$body]=call_admin('GET','/api/admin/payments?minAmount=9&maxAmount=20&memberKeyword=member0&parentKeyword='.urlencode('测试上级').'&payerKeyword=admin&channel=MANUAL&planCode=STANDARD',null,$admin);check_admin($body['data']['total']===1&&$body['data']['grossAmount']==='10.00','combined amount member parent payer channel and plan filters');
    [$status,$body]=call_admin('GET','/api/admin/payments?startDate=2000-01-01&endDate=2000-12-31',null,$admin);check_admin($body['data']['total']===0&&$body['data']['netAmount']==='0.00','empty date range totals');
    foreach(['page=0','pageSize=101','minAmount=no','minAmount=10&maxAmount=1','startDate=2026-02-30','startDate=2026-12-01&endDate=2026-01-01','sortBy=unknown','status=unknown','keyword[]=x'] as $q){[$status]=call_admin('GET','/api/admin/payments?'.$q,null,$admin);check_admin($status===422,'invalid payment query '.$q);}
    [$status]=call_admin('GET','/api/admin/finance-members?accountingGrantId=other-ledger',null,$admin);check_admin($status===403,'unknown ledger grant cannot silently read own ledger');
    [$status]=call_admin('GET','/api/accounting-access/public/payments',null,$admin);check_admin($status===401,'admin cookie cannot substitute for accounting cookie');
    [$status]=call_admin('POST','/api/accounting-access/public/login',['accessCode'=>getenv('ACCOUNTING_DEMO_CODE')?:'LOCAL-LEDGER-DEMO'],$guest);check_admin($status===200,'accounting login');
    [$status,$body]=call_admin('GET','/api/accounting-access/public/payments',null,$guest);check_admin($status===200&&$body['data']['netAmount']==='110.20','guest reads same ledger');
    [$status]=call_admin('GET','/api/admin/finance-members',null,$guest);check_admin($status===401,'guest cookie cannot read admin endpoint');
    [$status]=call_admin('POST',$path.'recharge',['amount'=>'1.00'],$guest,$marker.'_guest');check_admin($status===401,'guest cookie cannot mutate wallet');
    $store->update(function($s){foreach($s['accountingSessions'] as &$v)$v['scopes']=['MEMBERS'];unset($v);return $s;});
    [$status]=call_admin('GET','/api/accounting-access/public/payments',null,$guest);check_admin($status===403,'reduced scope applies to existing guest session');
    [$status]=call_admin('GET','/api/accounting-access/public/members',null,$guest);check_admin($status===200,'remaining scope still readable');
    $store->update(function($s){foreach($s['accountingSessions'] as &$v)$v['expiresAt']=time()-1;unset($v);return $s;});
    [$status]=call_admin('GET','/api/accounting-access/public/members',null,$guest);check_admin($status===401,'expired accounting session denied');
    call_admin('POST','/api/accounting-access/public/logout',[],$guest);
    [$status]=call_admin('GET','/api/accounting-access/public/session',null,$guest);check_admin($status===401,'guest logout invalidates cookie');
    call_admin('POST','/api/admin/auth/logout',[],$admin);
    [$status]=call_admin('GET','/api/admin/finance-members',null,$admin);check_admin($status===401,'admin logout invalidates cookie');
    $s=$store->read();$sum=0;foreach($s['payments'] as $p)$sum+=($p['transactionType']==='RECHARGE'?1:-1)*$p['amountCents'];
    check_admin(app\support\AdminFinance::money($sum)===$s['members'][0]['balance']&&count($s['adminAudit'])>=count($s['payments']),'final persisted balance reconciles to all transactions and audit');
    echo "PASSED $passed assertions. Isolated state: ".basename($statePath)."\n";
} finally {foreach($jars as $file)if(is_file($file))unlink($file);}
