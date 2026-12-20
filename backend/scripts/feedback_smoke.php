<?php
require __DIR__.'/bootstrap.php';

// Deliberately restricted to the separate feedback verification instance.
$base=rtrim($argv[1]??'http://127.0.0.1:8788','/');
$statePath=getenv('DFH_STATE_PATH');
$attachmentRoot=getenv('DFH_FEEDBACK_STORAGE');
$runtime=realpath(__DIR__.'/../runtime');
if(!in_array(parse_url($base,PHP_URL_HOST),['127.0.0.1','localhost'],true)
    ||(int)parse_url($base,PHP_URL_PORT)!==8788||getenv('DB_DRIVER')!=='json'
    ||!$statePath||!preg_match('/^verification-feedback-[A-Za-z0-9_-]+\.json$/D',basename($statePath))
    ||realpath(dirname($statePath))!==$runtime||!$attachmentRoot
    ||!preg_match('/^verification-feedback-files-[A-Za-z0-9_-]+$/D',basename($attachmentRoot))
    ||realpath(dirname($attachmentRoot))!==$runtime) {
    throw new RuntimeException('Use localhost:8788, DB_DRIVER=json, and dedicated runtime/verification-feedback-* state and attachment paths');
}
echo "RUN base=$base DB_DRIVER=json\n";
echo "RUN DFH_STATE_PATH=$statePath\nRUN DFH_FEEDBACK_STORAGE=$attachmentRoot\n";
$store=new app\support\JsonStore($statePath);
$marker='feedback_test_'.bin2hex(random_bytes(6));
$passed=0;$jars=[];
function fb_verify(bool $ok,string $label): void {
    global $passed;if(!$ok)throw new RuntimeException('FAIL '.$label);echo 'PASS '.$label."\n";$passed++;
}
function fb_jar(?string $name=null,?string $value=null): string {
    global $jars;$path=tempnam(sys_get_temp_dir(),'dfh-feedback-');$jars[]=$path;
    if($name!==null)file_put_contents($path,"# Netscape HTTP Cookie File\n127.0.0.1\tFALSE\t/\tFALSE\t".(time()+3600)."\t$name\t$value\n");
    return $path;
}
function fb_request(string $method,string $path,?array $data=null,?string $jar=null,bool $binary=false): array {
    global $base;$ch=curl_init($base.$path);$headers=[];
    $options=[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_TIMEOUT=>20,
        CURLOPT_HTTPHEADER=>['Accept: '.($binary?'image/*':'application/json'),'Content-Type: application/json'],
        CURLOPT_HEADERFUNCTION=>function($ch,$line)use(&$headers){$pos=strpos($line,':');if($pos!==false)$headers[strtolower(trim(substr($line,0,$pos)))]=trim(substr($line,$pos+1));return strlen($line);}];
    if($jar){$options[CURLOPT_COOKIEJAR]=$jar;$options[CURLOPT_COOKIEFILE]=$jar;}
    if($data!==null)$options[CURLOPT_POSTFIELDS]=json_encode($data,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
    curl_setopt_array($ch,$options);$raw=curl_exec($ch);$status=curl_getinfo($ch,CURLINFO_RESPONSE_CODE);
    if($raw===false)throw new RuntimeException(curl_error($ch));curl_close($ch);
    if($binary)return [$status,$raw,$headers];
    $body=json_decode($raw,true);
    if(!is_array($body))throw new RuntimeException('Non-JSON response at '.$method.' '.$path.' ('.$status.')');
    return [$status,$body,$headers];
}
function fb_id(): string {return 'feedback_smoke_'.bin2hex(random_bytes(12));}
function fb_payload(string $title='反馈测试',string $body='在统计明细页面发现需要核对的结果'): array {
    return ['requestId'=>fb_id(),'title'=>$title,'category'=>'PROBLEM','body'=>$body,'attachments'=>[]];
}
function fb_detail(string $id,string $jar,bool $admin=false): array {
    [$status,$body]=fb_request('GET',($admin?'/api/admin/feedback/':'/api/feedback/').$id,null,$jar);
    fb_verify($status===200&&isset($body['data']['thread'],$body['data']['messages']),'read authoritative '.($admin?'admin':'owner').' detail');
    return $body['data'];
}
function fb_action(string $id,string $action,int $version,string $jar,bool $admin=false,array $extra=[]): array {
    return fb_request('POST',($admin?'/api/admin/feedback/':'/api/feedback/').$id.'/actions',
        array_merge(['requestId'=>fb_id(),'version'=>$version,'action'=>$action],$extra),$jar);
}
function fb_item(array $detail): array {
    $t=$detail['thread'];return ['id'=>$t['id'],'version'=>$t['version'],'organizationVersion'=>$t['organizationVersion']];
}
function fb_organize(string $action,array $items,string $jar,?string $requestId=null): array {
    return fb_request('POST','/api/admin/feedback/organize',['requestId'=>$requestId??fb_id(),'action'=>$action,'items'=>$items],$jar);
}
function fb_state_ticket(string $id): ?array {
    global $store;foreach($store->read()['feedback']??[] as $ticket)if($ticket['id']===$id)return $ticket;return null;
}
function fb_parallel_replies(string $id,int $version,string $jar): array {
    global $base;$multi=curl_multi_init();$handles=[];
    for($i=0;$i<2;$i++){
        $ch=curl_init($base.'/api/feedback/'.$id.'/replies');
        curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_POST=>true,CURLOPT_COOKIEFILE=>$jar,
            CURLOPT_TIMEOUT=>20,CURLOPT_HTTPHEADER=>['Accept: application/json','Content-Type: application/json'],
            CURLOPT_POSTFIELDS=>json_encode(['requestId'=>fb_id(),'version'=>$version,'body'=>'concurrent reply '.$i,'attachments'=>[]])]);
        curl_multi_add_handle($multi,$ch);$handles[]=$ch;
    }
    do {$result=curl_multi_exec($multi,$running);if($running)curl_multi_select($multi,1.0);}while($running&&$result===CURLM_OK);
    $responses=[];
    foreach($handles as $ch){$responses[]=[curl_getinfo($ch,CURLINFO_RESPONSE_CODE),json_decode(curl_multi_getcontent($ch),true)];curl_multi_remove_handle($multi,$ch);curl_close($ch);}
    curl_multi_close($multi);return $responses;
}

// This reset is allowed only after the explicit isolated-path checks above.
$legacyId='legacy_'.$marker;
$store->update(function($state)use($marker,$legacyId){
    $s=app\support\JsonStore::upgrade(app\support\JsonStore::seed());
    $s['members'][0]['id']=$marker;
    $s['feedback']=[['id'=>$legacyId,'title'=>'旧版反馈保留','body'=>'旧版首次描述','category'=>'问题反馈',
        'status'=>'待处理','updatedAt'=>'2026-11-20 08:00',
        'messages'=>[['body'=>'旧版追加内容','author'=>'我','createdAt'=>'2026-11-20 08:05']]]];
    return $s;
});
$user=fb_jar();$admin=fb_jar();$guest=fb_jar();
$otherUserToken=bin2hex(random_bytes(32));$otherAdminToken=bin2hex(random_bytes(24));
$otherUser=fb_jar('dfh_session',$otherUserToken);$otherAdmin=fb_jar('dfh_admin',$otherAdminToken);
$png=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Y9ZlSMAAAAASUVORK5CYII=',true);
$image=['name'=>'步骤截图.png','contentType'=>'image/png','data'=>base64_encode($png)];
try {
    foreach(['/api/feedback','/api/feedback/overview','/api/feedback/events','/api/admin/feedback'] as $path){
        [$status]=fb_request('GET',$path);fb_verify($status===401,'anonymous denied '.$path);
    }
    [$status]=fb_request('POST','/api/auth/access',['accessCode'=>getenv('DEMO_ACCESS_CODE')?:'local-demo-gate'],$user);
    fb_verify($status===200,'business gate accepted');
    [$status,$body]=fb_request('POST','/api/auth/login',['username'=>getenv('DEMO_LOGIN')?:'demo@example.test','password'=>getenv('DEMO_PASSWORD')?:'ChangeMe_12345','remember'=>false],$user);
    fb_verify($status===200,'business login accepted');$userToken=$body['data']['token'];
    [$status]=fb_request('POST','/api/admin/auth/login',['username'=>getenv('DEMO_ADMIN_LOGIN')?:'admin@example.test','password'=>getenv('DEMO_ADMIN_PASSWORD')?:'ChangeAdmin_12345'],$admin);
    fb_verify($status===200,'administrator login accepted');
    [$status,$body]=fb_request('GET','/api/admin/finance-members',null,$admin);
    fb_verify($status===200&&$body['data']['total']===1&&$body['data']['items'][0]['id']===$marker,'server uses exact isolated verification state');
    $store->update(function($s)use($userToken,$otherUserToken,$otherAdminToken){
        $template=$s['sessions']['sha256:'.hash('sha256',$userToken)];$template['accountId']='other-feedback-account';$template['sessionId']='other-feedback-session';
        $s['sessions']['sha256:'.hash('sha256',$otherUserToken)]=$template;
        $s['adminSessions'][$otherAdminToken]=['login'=>'other-feedback-admin@example.test','roles'=>['SUPER_ADMIN'],'expiresAt'=>time()+3600];return $s;
    });
    [$status]=fb_request('GET','/api/admin/feedback',null,$user);fb_verify($status===401,'business cookie cannot read administrator feedback');
    [$status]=fb_request('GET','/api/feedback',null,$admin);fb_verify($status===401,'administrator cookie cannot impersonate business owner');
    [$status]=fb_request('POST','/api/accounting-access/public/login',['accessCode'=>getenv('ACCOUNTING_DEMO_CODE')?:'LOCAL-LEDGER-DEMO'],$guest);
    fb_verify($status===200,'financial visitor login accepted');
    foreach(['/api/feedback','/api/admin/feedback'] as $path){[$status]=fb_request('GET',$path,null,$guest);fb_verify($status===401,'financial visitor denied '.$path);}

    $legacy=fb_detail($legacyId,$user);$legacyBodies=array_column($legacy['messages'],'body');
    fb_verify($legacy['thread']['status']==='OPEN'&&$legacy['thread']['category']==='PROBLEM','legacy localized enums migrated');
    fb_verify(in_array('旧版首次描述',$legacyBodies,true)&&in_array('旧版追加内容',$legacyBodies,true),'legacy description and reply both preserved');
    fb_verify(fb_state_ticket($legacyId)!==null,'legacy migration persisted without changing ID');
    [$status]=fb_request('GET','/api/feedback/'.$legacyId,null,$otherUser);fb_verify($status===404,'other owner cannot read migrated feedback');
    [$status]=fb_request('GET','/api/admin/feedback/'.$legacyId,null,$otherAdmin);fb_verify($status===404,'unassigned administrator cannot read migrated feedback');

    [$status,$body]=fb_request('GET','/api/feedback/events',null,$user);fb_verify($status===200&&array_key_exists('revision',$body['data']),'event revision available');$initialRevision=$body['data']['revision'];
    $badFields=[['title'=>''],['title'=>str_repeat('字',61)],['body'=>''],['body'=>str_repeat('文',1201)],['category'=>'UNKNOWN'],['title'=>[]],['requestId'=>'x']];
    $before=count($store->read()['feedback']);
    foreach($badFields as $fields){[$status]=fb_request('POST','/api/feedback',array_merge(fb_payload(),$fields),$user);fb_verify($status===422,'invalid create input '.array_key_first($fields));}
    $badAttachments=[
        [['name'=>'fake.png','contentType'=>'image/png','data'=>base64_encode('<html>not an image</html>')]],
        [array_merge($image,['contentType'=>'image/jpeg'])],
        [array_merge($image,['contentType'=>'image/svg+xml'])],
        [array_merge($image,['data'=>'not valid base64 !'])],
        [array_merge($image,['name'=>str_repeat('a',161)])],
        [$image,$image,$image,$image],
        [array_merge($image,['data'=>base64_encode(str_repeat('X',5*1024*1024+1))])],
    ];
    foreach($badAttachments as $i=>$attachments){$input=fb_payload();$input['attachments']=$attachments;[$status]=fb_request('POST','/api/feedback',$input,$user);fb_verify(in_array($status,[413,422],true),'invalid attachment rejected '.$i);}
    fb_verify(count($store->read()['feedback'])===$before,'all invalid creates leave ticket count unchanged');
    $input=fb_payload($marker.' 主流程','测试创建、回复与处理');$input['attachments']=[$image];
    [$status,$body]=fb_request('POST','/api/feedback',$input,$user);fb_verify($status===201,'create feedback with screenshot');
    $detail=$body['data'];$id=$detail['thread']['id'];$v=$detail['thread']['version'];
    fb_verify($detail['thread']['status']==='OPEN'&&count($detail['messages'])===1,'creation yields OPEN and first message');
    fb_verify($detail['messages'][0]['body']===$input['body']&&count($detail['messages'][0]['attachments'])===1,'creation response contains authoritative body and screenshot');
    $attachmentId=$detail['messages'][0]['attachments'][0]['id'];
    $fileCount=count(glob($attachmentRoot.DIRECTORY_SEPARATOR.'*')?:[]);
    [$status,$again]=fb_request('POST','/api/feedback',$input,$user);
    fb_verify(in_array($status,[200,201],true)&&$again['data']['thread']['id']===$id&&count($store->read()['feedback'])===$before+1,'identical create request is idempotent');
    fb_verify(count(glob($attachmentRoot.DIRECTORY_SEPARATOR.'*')?:[])===$fileCount,'create retry does not write another attachment');
    $changed=$input;$changed['title']='same request ID with changed content';
    [$status]=fb_request('POST','/api/feedback',$changed,$user);fb_verify($status===409,'request ID reuse with different payload rejected');
    [$status,$body]=fb_request('GET','/api/feedback/events',null,$user);fb_verify($body['data']['revision']!==$initialRevision,'event revision advances after creation');

    foreach([[$user,'/api/feedback'],[$admin,'/api/admin/feedback']] as [$jar,$prefix]){
        [$status,$bytes,$headers]=fb_request('GET',$prefix.'/attachments/'.$attachmentId,null,$jar,true);
        fb_verify($status===200&&hash('sha256',$bytes)===hash('sha256',$png),'authorized screenshot bytes match upload');
        fb_verify(str_starts_with($headers['content-type']??'','image/png')&&($headers['x-content-type-options']??'')==='nosniff','screenshot has verified MIME and nosniff');
        fb_verify(str_contains($headers['cache-control']??'','no-store'),'private screenshot is not cached');
    }
    foreach([[null,'/api/feedback',401],[$otherUser,'/api/feedback',404],[$otherAdmin,'/api/admin/feedback',404],[$guest,'/api/admin/feedback',401]] as [$jar,$prefix,$expected]){
        [$status]=fb_request('GET',$prefix.'/attachments/'.$attachmentId,null,$jar,true);fb_verify($status===$expected,'screenshot authorization denies unrelated viewer');
    }
    [$status]=fb_request('GET','/api/feedback/'.$id,null,$otherUser);fb_verify($status===404,'other owner cannot read new detail');
    [$status]=fb_request('POST','/api/feedback/'.$id.'/read',['version'=>$v],$otherUser);fb_verify($status===404,'other owner cannot mark ticket read');
    [$status]=fb_request('POST','/api/feedback/'.$id.'/replies',['requestId'=>fb_id(),'version'=>$v,'body'=>'unauthorized','attachments'=>[]],$otherUser);fb_verify($status===404,'other owner cannot reply');
    [$status]=fb_action($id,'START',$v,$otherAdmin,true);fb_verify($status===404,'unassigned administrator cannot change status');

    $adminDetail=fb_detail($id,$admin,true);fb_verify($adminDetail['thread']['unread']===true,'new owner message unread for assigned administrator');
    [$status,$read]=fb_request('POST','/api/admin/feedback/'.$id.'/read',['version'=>$v],$admin);fb_verify($status===200,'administrator acknowledges observed version');
    $afterRead=fb_detail($id,$admin,true);fb_verify(!$afterRead['thread']['unread']&&$afterRead['thread']['version']===$v,'read clears unread without modifying thread version');
    [$status]=fb_request('POST','/api/admin/feedback/'.$id.'/read',['version'=>$v+50],$admin);fb_verify(in_array($status,[409,422],true),'future read version cannot acknowledge unseen messages');
    [$status]=fb_action($id,'START',$v,$user);fb_verify(in_array($status,[403,409],true),'owner cannot execute admin START');
    [$status,$body]=fb_action($id,'START',$v,$admin,true);fb_verify($status===200&&$body['data']['thread']['status']==='PROCESSING','administrator starts OPEN ticket');
    $detail=$body['data'];$v=$detail['thread']['version'];
    $messageCount=count($detail['messages']);
    foreach([[$user,'/api/feedback'],[$admin,'/api/admin/feedback']] as [$jar,$prefix]){
        [$status]=fb_request('POST',$prefix.'/'.$id.'/replies',['requestId'=>fb_id(),'version'=>$v,'body'=>'  ','attachments'=>[$image]],$jar);
        fb_verify($status===422,'screenshot-only reply rejected without nonblank text');
    }
    [$status,$body]=fb_request('POST','/api/admin/feedback/'.$id.'/replies',['requestId'=>fb_id(),'version'=>$v-1,'body'=>'stale reply','attachments'=>[$image]],$admin);
    fb_verify($status===409&&($body['code']??'')==='FEEDBACK_CHANGED','stale reply rejected with explicit conflict');
    fb_verify(count(fb_detail($id,$admin,true)['messages'])===$messageCount,'stale reply creates no message');
    fb_verify(count(glob($attachmentRoot.DIRECTORY_SEPARATOR.'*')?:[])===$fileCount,'stale reply leaves no private attachment orphan');
    $reply=['requestId'=>fb_id(),'version'=>$v,'body'=>'已完成修正，请确认处理结果','markProcessed'=>true,'attachments'=>[]];
    [$status,$body]=fb_request('POST','/api/admin/feedback/'.$id.'/replies',$reply,$admin);
    fb_verify(in_array($status,[200,201],true)&&$body['data']['thread']['status']==='CONFIRM','processed administrator reply waits for owner confirmation');
    $detail=$body['data'];$v=$detail['thread']['version'];
    fb_verify(end($detail['messages'])['kind']==='PROCESSED','processed reply is an explicit timeline record');
    [$status,$body]=fb_request('POST','/api/admin/feedback/'.$id.'/replies',$reply,$admin);
    fb_verify(in_array($status,[200,201],true)&&$body['data']['thread']['version']===$v,'same reply retry creates no extra version');
    $ownerDetail=fb_detail($id,$user);fb_verify($ownerDetail['thread']['unread']===true,'administrator update unread for owner');
    [$status,$body]=fb_request('GET','/api/feedback?unreadOnly=true&query='.rawurlencode($marker),null,$user);
    fb_verify($status===200&&$body['data']['total']===1&&$body['data']['items'][0]['id']===$id,'unread list contains administrator response');
    [$status]=fb_request('POST','/api/feedback/'.$id.'/read',['version'=>$v],$user);fb_verify($status===200,'owner reads current version');
    [$status]=fb_request('POST','/api/feedback/'.$id.'/read',['version'=>1],$user);fb_verify($status===200,'older read acknowledgement accepted monotonically');
    fb_verify(!fb_detail($id,$user)['thread']['unread'],'older read cannot restore unread state');
    [$status]=fb_request('POST','/api/feedback/'.$id.'/replies',['requestId'=>fb_id(),'version'=>$v,'body'=>'user cannot mark processed','markProcessed'=>true,'attachments'=>[]],$user);
    fb_verify(in_array($status,[403,422],true),'owner cannot send administrator processed marker');
    [$status,$body]=fb_action($id,'RESOLVE',$v,$user);fb_verify($status===200&&$body['data']['thread']['status']==='CLOSED','owner resolves CONFIRM ticket');
    $detail=$body['data'];$v=$detail['thread']['version'];
    [$status]=fb_request('POST','/api/feedback/'.$id.'/replies',['requestId'=>fb_id(),'version'=>$v,'body'=>'closed reply','attachments'=>[]],$user);fb_verify($status===409,'closed ticket rejects new reply');
    [$status,$body]=fb_action($id,'REOPEN',$v,$user);fb_verify($status===200&&$body['data']['thread']['status']==='PROCESSING','owner reopens resolved ticket');
    $detail=$body['data'];$v=$detail['thread']['version'];
    foreach(['',str_repeat('理',301)] as $reason){[$status]=fb_action($id,'ADMIN_CLOSE',$v,$admin,true,['reason'=>$reason]);fb_verify($status===422,'administrator closing reason required and length limited');}
    [$status,$body]=fb_action($id,'ADMIN_CLOSE',$v,$admin,true,['reason'=>'测试关闭，保留完整记录']);fb_verify($status===200&&$body['data']['thread']['status']==='ADMIN_CLOSED','administrator closes with recorded reason');
    $detail=$body['data'];$v=$detail['thread']['version'];
    fb_verify(end($detail['messages'])['body']==='测试关闭，保留完整记录','close reason persists in timeline');
    [$status]=fb_action($id,'REOPEN',$v,$user);fb_verify(in_array($status,[403,409],true),'owner cannot reopen administrator-closed ticket');
    [$status,$body]=fb_action($id,'ADMIN_REOPEN',$v,$admin,true);fb_verify($status===200&&$body['data']['thread']['status']==='PROCESSING','administrator reopens own closure');
    $detail=$body['data'];$v=$detail['thread']['version'];

    $pageIds=[];
    for($i=0;$i<3;$i++){$payload=fb_payload($marker.' 分页 '.$i,'分页搜索测试内容');$payload['category']='SUGGESTION';[$status,$body]=fb_request('POST','/api/feedback',$payload,$user);fb_verify($status===201,'create paginated suggestion '.$i);$pageIds[]=$body['data']['thread']['id'];}
    [$status,$page1]=fb_request('GET','/api/feedback?query='.rawurlencode($marker).'&category=SUGGESTION&page=1&pageSize=2',null,$user);
    [$status2,$page2]=fb_request('GET','/api/feedback?query='.rawurlencode($marker).'&category=SUGGESTION&page=2&pageSize=2',null,$user);
    fb_verify($status===200&&$status2===200&&$page1['data']['total']===3&&count($page1['data']['items'])===2&&count($page2['data']['items'])===1,'server-side search category and pagination use full count');
    $listed=array_merge(array_column($page1['data']['items'],'id'),array_column($page2['data']['items'],'id'));sort($listed);sort($pageIds);fb_verify($listed===$pageIds,'pagination contains every matching ticket exactly once');
    [$status,$body]=fb_request('GET','/api/feedback?query='.rawurlencode('分页搜索测试内容'),null,$user);fb_verify($status===200&&$body['data']['total']===3,'search matches message bodies');
    [$status,$body]=fb_request('GET','/api/feedback?status=CONFIRM&query='.rawurlencode($marker),null,$user);fb_verify($body['data']['total']===0,'status filter excludes nonmatching tickets');
    [$status,$body]=fb_request('GET','/api/feedback?year=1999&query='.rawurlencode($marker),null,$user);fb_verify($body['data']['total']===0,'year filter excludes other years');
    [$status,$body]=fb_request('GET','/api/feedback',null,$otherUser);fb_verify($status===200&&$body['data']['total']===0,'other owner list excludes all unrelated tickets');
    [$status,$body]=fb_request('GET','/api/admin/feedback',null,$otherAdmin);fb_verify($status===200&&$body['data']['total']===0,'unassigned administrator list excludes all unrelated tickets');
    [$status,$body]=fb_request('GET','/api/feedback/overview',null,$user);
    fb_verify($status===200&&$body['data']['counts']['processing']===1&&$body['data']['counts']['open']===4&&$body['data']['archived']===0,'overview counts all visible active statuses');
    fb_verify(isset($body['data']['recipient']['username'])&&is_array($body['data']['years']),'overview supplies recipient and year choices');

    [$status]=fb_organize('ARCHIVE',[fb_item($detail)],$admin);fb_verify($status===409,'active ticket cannot be archived');
    [$status]=fb_organize('DELETE',[fb_item($detail)],$admin);fb_verify($status===409,'unarchived ticket cannot be deleted');
    [$status,$body]=fb_action($id,'ADMIN_CLOSE',$v,$admin,true,['reason'=>'准备归档']);fb_verify($status===200,'close before archive');$detail=$body['data'];
    $wrong=fb_item($detail);$wrong['organizationVersion']++;
    [$status,$body]=fb_organize('ARCHIVE',[$wrong],$admin);fb_verify($status===409&&($body['code']??'')==='FEEDBACK_ORGANIZATION_CHANGED','stale organization version rejected');
    $activeOther=fb_detail($pageIds[0],$user);$item=fb_item($detail);
    $races=fb_parallel_replies($activeOther['thread']['id'],$activeOther['thread']['version'],$user);
    $successes=array_filter($races,fn($r)=>in_array($r[0],[200,201],true));$conflicts=array_filter($races,fn($r)=>$r[0]===409);
    fb_verify(count($successes)===1&&count($conflicts)===1,'two concurrent writers produce exactly one commit and one conflict');
    $raced=fb_detail($activeOther['thread']['id'],$user);
    fb_verify($raced['thread']['version']===$activeOther['thread']['version']+1&&count($raced['messages'])===count($activeOther['messages'])+1,'concurrent reply commits one authoritative message');
    $activeOther=$raced;
    [$status]=fb_organize('ARCHIVE',[$item,fb_item($activeOther)],$admin);fb_verify($status===409,'mixed eligible and active batch rejected');
    fb_verify(fb_detail($id,$admin,true)['thread']['archivedAt']===null,'batch validation failure performs no partial archive');
    [$status]=fb_organize('ARCHIVE',[$item],$otherAdmin);fb_verify($status===404,'unassigned administrator cannot organize feedback');
    $archiveId=fb_id();[$status,$body]=fb_organize('ARCHIVE',[$item],$admin,$archiveId);fb_verify($status===200&&$body['data']['affected']===1,'eligible closed ticket archived');
    [$status,$body]=fb_organize('ARCHIVE',[$item],$admin,$archiveId);fb_verify($status===200&&$body['data']['affected']===1,'archive retry is idempotent');
    $archived=fb_detail($id,$admin,true);
    fb_verify($archived['thread']['archivedAt']!==null&&$archived['thread']['status']==='ADMIN_CLOSED'&&$archived['thread']['organizationVersion']>$item['organizationVersion'],'archive preserves status and increments organization version');
    [$status,$body]=fb_request('GET','/api/admin/feedback?query='.rawurlencode($marker).'&archived=true',null,$admin);fb_verify($status===200&&$body['data']['total']===1&&$body['data']['items'][0]['id']===$id,'archived view exposes archived thread');
    [$status,$body]=fb_request('GET','/api/feedback?query='.rawurlencode($marker),null,$user);fb_verify($body['data']['total']===4&&in_array($id,array_column($body['data']['items'],'id'),true),'owner default list retains archived feedback');
    [$status,$body]=fb_request('GET','/api/admin/feedback?query='.rawurlencode($marker),null,$admin);fb_verify($body['data']['total']===3&&!in_array($id,array_column($body['data']['items'],'id'),true),'administrator default list excludes archived feedback');
    [$status,$body]=fb_request('GET','/api/feedback/overview',null,$user);fb_verify($body['data']['archived']===1&&$body['data']['counts']['adminClosed']===1,'owner overview retains archived status counts');
    [$status,$body]=fb_request('GET','/api/admin/feedback/overview',null,$admin);fb_verify($body['data']['archived']===1&&$body['data']['counts']['adminClosed']===0,'administrator overview separates archived from active counts');
    [$status,$bytes]=fb_request('GET','/api/feedback/attachments/'.$attachmentId,null,$user,true);fb_verify($status===200&&$bytes===$png,'archiving preserves owner access to screenshot');
    [$status,$body]=fb_organize('UNARCHIVE',[fb_item($archived)],$admin);fb_verify($status===200&&$body['data']['affected']===1,'restore archive');
    $restored=fb_detail($id,$admin,true);fb_verify($restored['thread']['archivedAt']===null&&$restored['thread']['status']==='ADMIN_CLOSED','restore does not change business status');
    [$status]=fb_organize('ARCHIVE',[fb_item($restored)],$admin);fb_verify($status===200,'archive again for deletion flow');
    $archived=fb_detail($id,$admin,true);$deleteRequest=fb_id();
    [$status,$body]=fb_organize('DELETE',[fb_item($archived)],$admin,$deleteRequest);fb_verify($status===200&&$body['data']['affected']===1,'delete archived ticket');
    [$status,$body]=fb_organize('DELETE',[fb_item($archived)],$admin,$deleteRequest);fb_verify($status===200&&$body['data']['affected']===1,'delete retry returns receipt without another mutation');
    foreach([[$user,'/api/feedback'],[$admin,'/api/admin/feedback']] as [$jar,$prefix]){
        [$status]=fb_request('GET',$prefix.'/'.$id,null,$jar);fb_verify($status===404,'deleted thread unavailable to previous participant');
        [$status]=fb_request('GET',$prefix.'/attachments/'.$attachmentId,null,$jar,true);fb_verify($status===404,'deleted screenshot immediately inaccessible');
    }
    $deleted=fb_state_ticket($id);fb_verify($deleted!==null&&!empty($deleted['deletedAt']),'deletion preserves recoverable private tombstone');
    fb_verify(count(array_filter($store->read()['adminAudit'],fn($a)=>str_starts_with($a['action']??'','FEEDBACK_')))===4,'successful organization operations create one audit each despite retries');

    // Reopening also restores the local active list; this is a documented local design,
    // while source evidence establishes that archived conversations remain user-visible.
    $reopenPayload=fb_payload('归档重新打开独立流程','检查用户和管理员重新打开已归档工单');$reopenPayload['category']='OTHER';
    [$status,$body]=fb_request('POST','/api/feedback',$reopenPayload,$user);fb_verify($status===201,'create independent archive-reopen scenario');$reopen=$body['data'];$reopenId=$reopen['thread']['id'];
    [$status,$body]=fb_request('POST','/api/admin/feedback/'.$reopenId.'/replies',['requestId'=>fb_id(),'version'=>$reopen['thread']['version'],'body'=>'已完成，请确认','markProcessed'=>true,'attachments'=>[]],$admin);
    fb_verify(in_array($status,[200,201],true)&&$body['data']['thread']['status']==='CONFIRM','archive-reopen scenario awaits owner confirmation');$reopen=$body['data'];
    [$status,$body]=fb_action($reopenId,'RESOLVE',$reopen['thread']['version'],$user);fb_verify($status===200&&$body['data']['thread']['status']==='CLOSED','archive-reopen scenario resolved');$reopen=$body['data'];
    [$status]=fb_organize('ARCHIVE',[fb_item($reopen)],$admin);fb_verify($status===200,'archive resolved scenario');$archivedReopen=fb_detail($reopenId,$user);
    $ownerReopen=['requestId'=>fb_id(),'version'=>$archivedReopen['thread']['version'],'action'=>'REOPEN'];
    [$status,$body]=fb_request('POST','/api/feedback/'.$reopenId.'/actions',$ownerReopen,$user);
    fb_verify($status===200&&$body['data']['thread']['status']==='PROCESSING'&&$body['data']['thread']['archivedAt']===null,'owner reopens archived CLOSED ticket into active processing');$reopen=$body['data'];
    fb_verify($reopen['thread']['organizationVersion']===$archivedReopen['thread']['organizationVersion']+1,'owner reopen increments organization version exactly once');
    [$status,$body]=fb_request('POST','/api/feedback/'.$reopenId.'/actions',$ownerReopen,$user);fb_verify($status===200&&$body['data']['thread']['organizationVersion']===$reopen['thread']['organizationVersion'],'owner reopen retry does not restore twice');
    [$status,$body]=fb_request('GET','/api/admin/feedback?query='.rawurlencode($reopenPayload['title']),null,$admin);fb_verify($status===200&&$body['data']['total']===1&&$body['data']['items'][0]['id']===$reopenId,'reopened user ticket returns to administrator active list');
    [$status,$body]=fb_action($reopenId,'ADMIN_CLOSE',$reopen['thread']['version'],$admin,true,['reason'=>'准备验证管理员恢复']);fb_verify($status===200,'close independent scenario for administrator restore');$reopen=$body['data'];
    [$status]=fb_organize('ARCHIVE',[fb_item($reopen)],$admin);fb_verify($status===200,'archive administrator-closed scenario');$archivedReopen=fb_detail($reopenId,$admin,true);
    [$status,$body]=fb_action($reopenId,'ADMIN_REOPEN',$archivedReopen['thread']['version'],$admin,true);
    fb_verify($status===200&&$body['data']['thread']['status']==='PROCESSING'&&$body['data']['thread']['archivedAt']===null,'administrator reopens archived ADMIN_CLOSED ticket into active processing');
    fb_verify($body['data']['thread']['organizationVersion']===$archivedReopen['thread']['organizationVersion']+1,'administrator reopen increments organization version exactly once');

    // A real PNG header/image with trailing zero padding reaches the exact accepted byte boundary.
    $largeBytes=$png.str_repeat("\0",5*1024*1024-strlen($png));$largeHash=hash('sha256',$largeBytes);
    $largeImage=['name'=>'boundary-1.png','contentType'=>'image/png','data'=>base64_encode($largeBytes)];
    $largeInput=fb_payload('附件容量边界验证','三张图片，每张恰好五 MiB');
    $largeInput['attachments']=[$largeImage,array_merge($largeImage,['name'=>'boundary-2.png']),array_merge($largeImage,['name'=>'boundary-3.png'])];
    $requestBytes=strlen(json_encode($largeInput,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
    echo 'RUN maximum-attachment JSON request bytes='.$requestBytes."\n";
    fb_verify($requestBytes>20*1024*1024&&$requestBytes<22*1024*1024,'three maximum-size screenshots exercise a request above twenty MiB');
    [$status,$body]=fb_request('POST','/api/feedback',$largeInput,$user);fb_verify($status===201,'three valid five-MiB PNG attachments accepted in one request');
    unset($largeInput,$largeImage,$largeBytes);$largeDetail=$body['data'];$largeId=$largeDetail['thread']['id'];
    $largeFiles=$largeDetail['messages'][0]['attachments'];fb_verify(count($largeFiles)===3,'maximum-size response returns all three screenshots');
    foreach($largeFiles as $i=>$file){
        [$status,$bytes]=fb_request('GET','/api/feedback/attachments/'.$file['id'],null,$user,true);
        fb_verify($status===200&&strlen($bytes)===5*1024*1024&&hash('sha256',$bytes)===$largeHash,'maximum-size screenshot '.($i+1).' bytes preserved exactly');unset($bytes);
    }
    [$status,$body]=fb_action($largeId,'ADMIN_CLOSE',$largeDetail['thread']['version'],$admin,true,['reason'=>'容量验证结束']);fb_verify($status===200,'close attachment-boundary fixture');
    [$status]=fb_organize('ARCHIVE',[fb_item($body['data'])],$admin);fb_verify($status===200,'archive attachment-boundary fixture');
    $largeDetail=fb_detail($largeId,$admin,true);
    [$status]=fb_organize('DELETE',[fb_item($largeDetail)],$admin);fb_verify($status===200,'hide attachment-boundary fixture after verification');
    $snapshot=$store->read();
    fb_verify(count($snapshot['orders'])===0&&count($snapshot['salespersons'])===9&&$snapshot['members'][0]['balance']==='0.00'&&count($snapshot['payments'])===0,'feedback changes leave business orders and finance untouched');
    fb_verify(fb_state_ticket($legacyId)!==null,'legacy feedback survives full regression');
    echo "PASSED $passed assertions. Only the isolated feedback state and private attachment directory were used.\n";
} finally {
    foreach($jars as $jar)if(is_file($jar))unlink($jar);
}
