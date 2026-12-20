<?php
require __DIR__.'/bootstrap.php';

$base=$argv[1]??'http://127.0.0.1:8787';
if(!in_array(parse_url($base,PHP_URL_HOST),['127.0.0.1','localhost'],true))throw new RuntimeException('Smoke tests only target localhost');
$jar=tempnam(sys_get_temp_dir(),'dfh-test-');
$passed=0;
$issueStore=null;$originalCatalog=null;$restoreCatalog=false;
function check(bool $condition,string $label): void {
    global $passed;
    if(!$condition)throw new RuntimeException('FAIL '.$label);
    $passed++;echo "PASS $label\n";
}
function call_api(string $method,string $path,?array $data=null): array {
    global $base,$jar;
    $ch=curl_init($base.$path);
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_COOKIEJAR=>$jar,CURLOPT_COOKIEFILE=>$jar,CURLOPT_TIMEOUT=>15,CURLOPT_HTTPHEADER=>['Accept: application/json','Content-Type: application/json']]);
    if($data!==null)curl_setopt($ch,CURLOPT_POSTFIELDS,json_encode($data,JSON_UNESCAPED_UNICODE));
    $raw=curl_exec($ch);$status=curl_getinfo($ch,CURLINFO_RESPONSE_CODE);
    if($raw===false)throw new RuntimeException(curl_error($ch));
    curl_close($ch);
    return [$status,json_decode($raw,true,512,JSON_THROW_ON_ERROR)];
}
try {
    [$status,$body]=call_api('GET','/health');check($status===200&&$body['data']['status']==='ok','webman HTTP health');
    [$status]=call_api('GET','/api/bets');check($status===401,'anonymous denied');
    [$status]=call_api('POST','/api/auth/login',['login'=>'demo@example.test','password'=>'no']);check($status===403,'entry gate required');
    [$status]=call_api('POST','/api/auth/access',['code'=>getenv('DEMO_ACCESS_CODE')?:'local-demo-gate']);check($status===200,'gate accepted');
    [$status]=call_api('POST','/api/auth/login',['login'=>getenv('DEMO_LOGIN')?:'demo@example.test','password'=>getenv('DEMO_PASSWORD')?:'ChangeMe_12345']);check($status===200,'cookie login');
    [$status]=call_api('GET','/api/auth/me');check($status===200,'cookie session readback');
    [$status,$body]=call_api('GET','/api/salespersons');
    check($status===200&&is_array($body['data'])&&array_is_list($body['data'])&&!in_array('manager',array_column($body['data'],'id'),true),'salesperson directory is bare array without synthetic manager');
    $issues=[];
    foreach(['MACAU','HONGKONG'] as $lottery){
        [$status,$body]=call_api('GET','/api/current-issue?lotteryCode='.$lottery);
        check($status===200&&$body['data']['lotteryCode']===$lottery&&$body['data']['status']==='OPEN'
            &&$body['data']['issueNumber']===$body['data']['current']&&isset($body['data']['lotteryType']),"$lottery current issue loaded from API");
        $issues[$lottery]=$body['data']['current'];
    }
    [$status,$legacyIssue]=call_api('GET','/api/current-issue?lottery=hongkong');
    check($status===200&&$legacyIssue['data']['lotteryCode']==='HONGKONG'&&$legacyIssue['data']['issueNumber']===$issues['HONGKONG'],'published lottery query alias accepted');
    [$status,$body]=call_api('GET','/api/bets/quick/conditions');
    check($status===200&&count($body['data']['items'])===100&&isset($body['data']['ruleSetVersion']),'versioned quick-condition dictionary');
    [$status,$body]=call_api('POST','/api/salespersons',['name'=>'smoke_'.bin2hex(random_bytes(5)),'shareRate'=>0,'configs'=>[]]);check($status===201,'create salesperson');
    $person=$body['data'];$personId=$person['id'];$person['version']=1;$person['remark']='verified';
    [$status,$body]=call_api('PUT','/api/salespersons/'.$personId,$person);check($status===200&&$body['data']['version']===2,'edit salesperson in place');
    [$status]=call_api('PUT','/api/salespersons/'.$personId,$person);check($status===409,'stale configuration rejected');
    [$status,$body]=call_api('GET','/api/salespersons/'.$personId);check($status===200&&$body['data']['remark']==='verified','edited configuration readback');
    $person=$body['data'];
    check(count($person['playConfigs'])===41,'all 29 plays and 41 variants round trip');
    $person['expectedUpdatedAt']=$person['updatedAt'];
    foreach($person['playConfigs'] as &$config){
        if($config['playCode']==='TE_MA')$config['allowed']=false;
        if($config['playCode']==='WEI_LIAN_2'){$config['odds']=$config['variantCode']==='A'?'3.1250':'4.2500';$config['rebateRate']=$config['variantCode']==='A'?'1.125':'2.250';}
    }
    unset($config);
    [$status,$body]=call_api('PUT','/api/salespersons/'.$personId,$person);check($status===200,'save variant-specific odds and rebates');
    $person=$body['data'];
    [$status,$body]=call_api('GET','/api/bets/play-context?playCode=WEI_LIAN_2&salespersonId='.$personId);
    check($status===200&&$body['data']['oddsA']===3.125&&$body['data']['oddsB']===4.25&&$body['data']['rebateRateB']===2.25,'A/B context comes from selected salesperson');
    $disabledPayload=['requestId'=>'smoke_'.bin2hex(random_bytes(12)),'salespersonId'=>$personId,'lotteryCode'=>'MACAU','issueNumber'=>$issues['MACAU'],'items'=>[['number'=>1,'amount'=>'10.00']]];
    [$status,$body]=call_api('POST','/api/bets/tema',$disabledPayload);
    check($status===409&&$body['code']==='PLAY_DISABLED','disabled play rejected by server');
    [$status,$body]=call_api('GET','/api/bets/manual/submissions/'.$disabledPayload['requestId']);
    check($status===200&&$body['data']['status']==='MISSING','rejected play creates no order');
    $person['expectedUpdatedAt']=$person['updatedAt'];
    foreach($person['playConfigs'] as &$config)if($config['playCode']==='TE_MA')$config['allowed']=true;
    unset($config);
    [$status,$body]=call_api('PUT','/api/salespersons/'.$personId,$person);check($status===200,'re-enable play');$person=$body['data'];
    $fixtures=[
        ['三中三','NORMAL',[1,2,3,4],[],[],4,'40.00'],
        ['二全中','NORMAL',[1,2,3,4],[],[],6,'60.00'],
        ['三中三','DRAG',[],[1],[2,3,4],3,'30.00'],
        ['四不中','NORMAL',[1,2,3,4],[],[],1,'10.00'],
        ['四不中','DRAG',[],[1],[2,3,4],1,'10.00'],
        ['二肖连','NORMAL',['鼠','牛','虎'],[],[],3,'30.00'],
        ['二尾连','NORMAL',[0,1,2],[],[],3,'30.00'],
    ];
    foreach($fixtures as [$play,$mode,$selected,$heads,$tails,$count,$total]){
        $payload=['requestId'=>'smoke_'.bin2hex(random_bytes(12)),'salespersonId'=>$personId,'lotteryCode'=>'MACAU','issueNumber'=>$issues['MACAU'],'playCode'=>$play,'mode'=>$mode,'selected'=>$selected,'heads'=>$heads,'tails'=>$tails,'unitAmount'=>'10.00'];
        [$status,$body]=call_api('POST','/api/bets/manual/combination',$payload);
        check($status===201&&($body['data']['order']['combinationCount']??0)===$count&&($body['data']['order']['totalAmount']??'')===$total,"$play $mode amount and count");
    }
    $id=$body['data']['id'];
    check($body['data']['order']['configSnapshot']['oddsA']===3.125&&$body['data']['order']['configSnapshot']['oddsB']===4.25,'order saves A/B configuration snapshot');
    $snapshotRequest=$payload['requestId'];
    [$status,$body]=call_api('POST','/api/bets/manual/combination',$payload);check($status===200&&$body['data']['id']===$id,'same request returns same receipt');
    [$status,$body]=call_api('GET','/api/bets/manual/submissions/'.$payload['requestId']);check($status===200&&$body['data']['order']['id']===$id,'authoritative receipt readback');
    $payload['unitAmount']='11.00';[$status]=call_api('POST','/api/bets/manual/combination',$payload);check($status===409,'changed payload conflicts');
    $payload['requestId']='smoke_'.bin2hex(random_bytes(12));$payload['unitAmount']='-1';[$status]=call_api('POST','/api/bets/manual/combination',$payload);check($status===422,'negative amount rejected');
    $payload=['requestId'=>'smoke_'.bin2hex(random_bytes(12)),'salespersonId'=>$personId,'lotteryCode'=>'MACAU','issueNumber'=>$issues['MACAU'],'playCode'=>'特码','items'=>[['number'=>1,'amount'=>'0.10'],['number'=>2,'amount'=>'0.20']]];
    [$status,$body]=call_api('POST','/api/bets/manual',$payload);check($status===201&&$body['data']['order']['totalAmount']==='0.30','independent number amounts sum exactly');
    $stalePayload=$payload;$stalePayload['requestId']='smoke_'.bin2hex(random_bytes(12));$stalePayload['issueNumber']='1900001';
    [$status,$body]=call_api('POST','/api/bets/manual',$stalePayload);check($status===409&&$body['code']==='ISSUE_CHANGED','stale issue rejected');
    $hkPayload=$payload;$hkPayload['requestId']='smoke_'.bin2hex(random_bytes(12));$hkPayload['lotteryCode']='HONGKONG';$hkPayload['issueNumber']=$issues['HONGKONG'];
    [$status,$body]=call_api('POST','/api/bets/manual',$hkPayload);check($status===201&&$body['data']['order']['issueNumber']===$issues['HONGKONG'],'Hong Kong order uses its own current issue');
    $hkId=$body['data']['id'];
    [$status,$body]=call_api('GET','/api/bets?lotteryCode=MACAU&salespersonId='.$personId);
    check($status===200&&!in_array($hkId,array_column($body['data']['items'],'id'),true),'Macau list excludes Hong Kong order');
    [$status,$body]=call_api('GET','/api/bets?lotteryCode=HONGKONG&salespersonId='.$personId);
    check($status===200&&count($body['data']['items'])===1&&$body['data']['items'][0]['id']===$hkId,'Hong Kong list reads back recorded order');
    $person['expectedUpdatedAt']=$person['updatedAt'];
    foreach($person['playConfigs'] as &$config)if($config['playCode']==='WEI_LIAN_2')$config['odds']='9';
    unset($config);
    [$status]=call_api('PUT','/api/salespersons/'.$personId,$person);check($status===200,'edit configuration after recording');
    [$status,$body]=call_api('GET','/api/bets/manual/submissions/'.$snapshotRequest);
    check($status===200&&$body['data']['order']['configSnapshot']['oddsA']===3.125,'later edits preserve original order snapshot');
    if(getenv('DFH_TEST_ISSUES')==='true'){
        $statePath=getenv('DFH_STATE_PATH');
        if(getenv('DB_DRIVER')!=='json'||!$statePath||!str_starts_with(basename($statePath),'verification-'))throw new RuntimeException('Issue transition tests require an isolated verification-* JSON state');
        $issueStore=new app\support\JsonStore($statePath);
        $state=$issueStore->read();
        check(in_array($personId,array_column($state['salespersons'],'id'),true),'isolated HTTP server shares verification state');
        $originalCatalog=$state['issueCatalog'];$restoreCatalog=true;
        $issueStore->update(function(array $s)use($issues){foreach($s['issueCatalog']['markets']['MACAU']['items'] as &$row)if($row['issueNumber']===$issues['MACAU'])$row['status']='CLOSED';return $s;});
        $closedPayload=$payload;$closedPayload['requestId']='smoke_'.bin2hex(random_bytes(12));
        [$status,$body]=call_api('POST','/api/bets/manual',$closedPayload);check($status===409&&$body['code']==='ISSUE_CLOSED','closed issue rejected');
        [$status,$body]=call_api('GET','/api/bets/manual/submissions/'.$closedPayload['requestId']);check($status===200&&$body['data']['status']==='MISSING','closed issue creates no order');
        $issueStore->update(function(array $s)use($originalCatalog){$s['issueCatalog']=$originalCatalog;return $s;});$restoreCatalog=false;
        [$status,$body]=call_api('GET','/api/current-issue?lotteryCode=MACAU');check($status===200&&$body['data']['status']==='OPEN','issue restored after transition test');
    }
    [$status,$body]=call_api('GET','/api/bets?lotteryCode=HONGKONG');check($status===200&&!array_filter($body['data']['items'],fn($o)=>$o['lotteryCode']!=='HONGKONG'),'lottery filtering');
    [$status,$body]=call_api('GET','/api/bets?keyword=missing_'.bin2hex(random_bytes(8)));check($status===200&&count($body['data']['items'])===0,'query arguments isolated in webman');
    [$status,$body]=call_api('GET','/api/data-center/summary?lotteryCode=MACAU&playCode='.urlencode('连码').'&salespersonId='.$personId);
    check($status===200&&$body['data']['totalAmount']==='130.00'&&count($body['data']['selections'])===10,'summary matches recorded combinations');
    [$status,$body]=call_api('GET','/api/data-center/summary?lotteryCode=MACAU&issueNumber='.$issues['MACAU'].'&allSalespeople=true');
    check($status===200&&is_array($body['data'])&&count($body['data'])===8&&$body['data'][0]['code']==='TEMA','published eight-row summary projection');
    check($body['data'][0]['grossAmount']===null&&$body['data'][0]['netAmount']===null&&isset($body['data'][0]['recordedAmount']),'recorded stake does not impersonate after-share gross');
    [$status]=call_api('GET','/api/data-center/summary?lotteryCode=MACAU&issueNumber=1900001&allSalespeople=true');
    check($status===409,'published summary rejects stale issue');
    [$status,$hkAlias]=call_api('GET','/api/data-center/summary?lotteryCode=HONG_KONG&allSalespeople=true');
    [$canonicalStatus,$hkCanonical]=call_api('GET','/api/data-center/snapshot?lotteryCode=HONGKONG&allSalespeople=true');
    $hkGroups=array_map(static function($group){$group['localReplenishmentAmount']=$group['replenishmentAmount'];$group['replenishmentAmount']=null;return $group;},$hkCanonical['data']['groups']??[]);
    check($status===200&&$canonicalStatus===200&&$hkAlias['data']===$hkGroups,'Hong Kong summary alias uses canonical exact read model');
    [$status,$managerSummary]=call_api('GET','/api/data-center/summary?lotteryCode=MACAU&issueNumber='.$issues['MACAU'].'&allSalespeople=false');
    [$status,$explicitManagerSummary]=call_api('GET','/api/data-center/summary?lotteryCode=MACAU&issueNumber='.$issues['MACAU'].'&salespersonId=manager&allSalespeople=false');
    check($status===200&&$managerSummary['data']===$explicitManagerSummary['data'],'published manager-only summary scope');
    [$status]=call_api('GET','/api/data-center/summary?lotteryCode=MACAU&allSalespeople=unknown');
    check($status===422,'invalid summary salesperson scope rejected');
    [$status,$beforeTime]=call_api('GET','/api/issues?lotteryCode=MACAU');
    [$status]=call_api('PUT','/api/issue-settings/macau',['dailyOpenTime'=>'20:15']);check($status===200,'save issue setting');
    [$status,$body]=call_api('GET','/api/issues?lotteryCode=MACAU');check($status===200&&$body['data']['dailyOpenTime']==='20:15','issue setting readback');
    call_api('PUT','/api/issue-settings/macau',['dailyOpenTime'=>$beforeTime['data']['dailyOpenTime']]);
    [$status]=call_api('PUT','/api/issue-settings/macau',['dailyOpenTime'=>'29:99']);check($status===422,'invalid issue time rejected');
    [$status,$body]=call_api('POST','/api/feedback',['requestId'=>'smoke_'.bin2hex(random_bytes(12)),'title'=>'smoke test','body'=>'Local feedback persistence test','category'=>'OTHER']);check($status===201,'feedback creation');
    $ticketId=$body['data']['thread']['id'];$ticketVersion=$body['data']['thread']['version'];
    [$status]=call_api('POST','/api/feedback/'.$ticketId.'/replies',['requestId'=>'smoke_'.bin2hex(random_bytes(12)),'version'=>$ticketVersion,'body'=>'Readback reply']);check($status===201,'feedback reply');
    [$status,$body]=call_api('GET','/api/feedback/'.$ticketId);
    check($status===200&&($body['data']['messages'][1]['body']??'')==='Readback reply','feedback persisted readback');
    [$status,$body]=call_api('POST','/api/salespersons',['name'=>'smoke_delete_'.bin2hex(random_bytes(4)),'shareRate'=>'0']);
    check($status===201,'create salesperson for soft-delete test');$deletePersonId=$body['data']['id'];
    $deletePayload=['requestId'=>'smoke_'.bin2hex(random_bytes(12)),'salespersonId'=>$deletePersonId,'lotteryCode'=>'MACAU','issueNumber'=>$issues['MACAU'],'playCode'=>'特码','items'=>[['number'=>1,'amount'=>'12.34']]];
    [$status,$body]=call_api('POST','/api/bets/manual',$deletePayload);
    check($status===201,'record an order before deleting its salesperson');$retainedOrderId=$body['data']['id'];
    [$status,$body]=call_api('DELETE','/api/salespersons/'.$deletePersonId);
    check($status===200&&($body['data']['deleted']??false)===true,'soft-delete salesperson');
    [$status,$body]=call_api('GET','/api/salespersons');
    $salespersonRows=is_array($body['data'])&&array_is_list($body['data'])?$body['data']:($body['data']['items']??[]);
    check($status===200&&!in_array($deletePersonId,array_column($salespersonRows,'id'),true),'deleted salesperson hidden from active list');
    [$status,$body]=call_api('GET','/api/salespersons/'.$deletePersonId);
    check($status===404,'deleted salesperson detail no longer accessible');
    [$status,$body]=call_api('GET','/api/bets?lotteryCode=MACAU&salespersonId='.$deletePersonId);
    check($status===200&&count($body['data']['items'])===1&&$body['data']['items'][0]['id']===$retainedOrderId&&$body['data']['summary']['amount']==='12.34','deleted salesperson retains historical order and aggregate');
    [$status,$body]=call_api('GET','/api/bets/manual/submissions/'.$deletePayload['requestId']);
    check($status===200&&$body['data']['order']['id']===$retainedOrderId,'deleted salesperson retains authoritative receipt');
    [$status]=call_api('POST','/api/bets/manual',$deletePayload);
    check($status===200,'existing receipt remains idempotent after deletion');
    [$status]=call_api('GET','/api/bets/play-context?salespersonId='.$deletePersonId);
    check($status===404,'deleted salesperson context unavailable');
    $deletePayload['requestId']='smoke_'.bin2hex(random_bytes(12));
    [$status]=call_api('POST','/api/bets/manual',$deletePayload);
    check($status===422,'new orders for deleted salesperson rejected');
    [$status,$body]=call_api('GET','/api/bets/manual/submissions/'.$deletePayload['requestId']);
    check($status===200&&$body['data']['status']==='MISSING','rejected deleted-person order creates no receipt');
    [$status]=call_api('DELETE','/api/salespersons/manager');check($status===422,'manager replenishment profile cannot be deleted');
    [$status]=call_api('DELETE','/api/salespersons/'.$deletePersonId);check($status===404,'repeat deletion returns not found');
    [$status]=call_api('DELETE','/api/account/devices/current');check($status===422,'current device protected');
    [$status]=call_api('POST','/api/admin/auth/login',['login'=>getenv('DEMO_LOGIN'),'password'=>getenv('DEMO_PASSWORD')]);check($status===403,'business account cannot enter admin');
    [$status]=call_api('GET','/api/accounting-access/public/session');check($status===401,'accounting session isolated');
    [$status]=call_api('POST','/api/auth/logout',[]);check($status===200,'logout');
    [$status]=call_api('GET','/api/auth/me');check($status===401,'logout revokes session');
    echo "PASSED $passed assertions. Test orders retain the smoke_ request prefix.\n";
} finally {
    if($restoreCatalog&&$issueStore)$issueStore->update(function(array $s)use($originalCatalog){$s['issueCatalog']=$originalCatalog;return $s;});
    if(is_file($jar))unlink($jar);
}
