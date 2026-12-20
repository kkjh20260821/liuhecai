<?php
require __DIR__.'/bootstrap.php';

$base=$argv[1]??'http://127.0.0.1:8788';
$statePath=getenv('DFH_STATE_PATH');
if(!in_array(parse_url($base,PHP_URL_HOST),['127.0.0.1','localhost'],true)||getenv('DB_DRIVER')!=='json'||!$statePath||!str_starts_with(basename($statePath),'verification-'))throw new RuntimeException('Requires localhost and isolated verification-* JSON state');
$jar=tempnam(sys_get_temp_dir(),'dfh-read-');$passed=0;
function check(bool $ok,string $label): void {global $passed;if(!$ok)throw new RuntimeException('FAIL '.$label);$passed++;echo "PASS $label\n";}
function call_api(string $method,string $path,?array $data=null): array {
    global $base,$jar;
    $ch=curl_init($base.$path);
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_COOKIEJAR=>$jar,CURLOPT_COOKIEFILE=>$jar,CURLOPT_TIMEOUT=>15,CURLOPT_HTTPHEADER=>['Content-Type: application/json']]);
    if($data!==null)curl_setopt($ch,CURLOPT_POSTFIELDS,json_encode($data,JSON_UNESCAPED_UNICODE));
    $raw=curl_exec($ch);$code=curl_getinfo($ch,CURLINFO_RESPONSE_CODE);
    if($raw===false)throw new RuntimeException(curl_error($ch));
    curl_close($ch);return [$code,json_decode($raw,true,512,JSON_THROW_ON_ERROR)];
}
try {
    [$code]=call_api('POST','/api/auth/access',['accessCode'=>getenv('DEMO_ACCESS_CODE')?:'local-demo-gate']);check($code===200,'entry gate');
    [$code]=call_api('POST','/api/auth/login',['username'=>getenv('DEMO_LOGIN')?:'demo@example.test','password'=>getenv('DEMO_PASSWORD')?:'ChangeMe_12345']);check($code===200,'login');
    [$code,$body]=call_api('POST','/api/salespersons',['name'=>'read_'.bin2hex(random_bytes(5)),'shareRate'=>0]);check($code===201,'isolated query salesperson');$person=$body['data'];$personId=$person['id'];
    $store=new app\support\JsonStore($statePath);$state=$store->read();
    check(in_array($personId,array_column($state['salespersons'],'id'),true),'HTTP instance uses exact isolated state before fixture writes');
    $macau=app\support\IssueCatalog::current($state,'MACAU')['issueNumber'];$hongkong=app\support\IssueCatalog::current($state,'HONGKONG')['issueNumber'];
    $prefix='read_'.bin2hex(random_bytes(6));$fixture=[];
    for($i=0;$i<205;$i++)$fixture[]=['id'=>$prefix.'_'.$i,'requestId'=>$prefix.'_'.$i,'salespersonId'=>$personId,'salespersonName'=>$person['name'],'lotteryCode'=>'MACAU','issueNumber'=>$macau,'status'=>'RECORDED','createdAt'=>'2026-11-24 10:00:00','playName'=>'特码','playCode'=>'TE_MA','rawText'=>"Alpha 号码 $i ".($i%2===0?'红波':'蓝波'),'selectionText'=>'1','totalAmount'=>'0.10','items'=>[]];
    foreach(['hongkong','old','manager'] as $kind){$row=$fixture[0];$row['id']=$prefix.'_'.$kind;$row['requestId']=$row['id'];if($kind==='hongkong'){$row['lotteryCode']='HONGKONG';$row['issueNumber']=$hongkong;}if($kind==='old')$row['issueNumber']='1900001';if($kind==='manager')$row['salespersonId']='manager';$fixture[]=$row;}
    $store->update(function(array $s)use($fixture){$s['orders']=array_merge($s['orders'],$fixture);return $s;});
    $query='/api/bets/tema?lotteryCode=MACAU&issueNumber='.$macau.'&salespersonId='.$personId;
    [$code,$body]=call_api('GET',$query);$first=$body['data'];
    check($code===200&&count($first['items'])===50&&$first['page']===1&&$first['hasMore'],'default page size 50');
    check($first['total']===205&&$first['visibleTotal']===205&&$first['summary']['amount']==='20.50','summary includes all 205 matching rows');
    check($first['summary']['rebate']===null&&$first['summary']['win']===null&&$first['summary']['settlement']===null,'unimplemented settlement stays unknown');
    check($first['items'][0]['id']===$prefix.'_204','newest records first');
    [$code,$body]=call_api('GET',$query.'&page=2');
    check($code===200&&count($body['data']['items'])===50&&!array_intersect(array_column($first['items'],'id'),array_column($body['data']['items'],'id')),'next page contains no duplicate records');
    check($body['data']['viewRevision']===$first['viewRevision'],'unchanged content shares revision across pages');
    [$code,$body]=call_api('GET',$query.'&page=5');check($code===200&&count($body['data']['items'])===5&&!$body['data']['hasMore'],'last page has five records');
    [$code,$body]=call_api('GET',$query.'&page=6');check($code===200&&count($body['data']['items'])===0&&$body['data']['summary']['amount']==='20.50','out-of-range page preserves aggregate');
    $exportIds=[];for($p=1;$p<=2;$p++){[$code,$body]=call_api('GET',$query.'&page='.$p.'&pageSize=200');$exportIds=array_merge($exportIds,array_column($body['data']['items'],'id'));}
    check(count($exportIds)===205&&count(array_unique($exportIds))===205,'export pages cover every matching order once');
    [$code,$body]=call_api('GET',$query.'&keyword='.rawurlencode('alpha   红波'));
    check($code===200&&$body['data']['total']===103&&$body['data']['summary']['amount']==='10.30','case-insensitive AND keywords across whitespace');
    [$code,$body]=call_api('GET',$query.'&keyword='.rawurlencode('红波 蓝波'));check($code===200&&$body['data']['total']===0,'non-intersecting keywords return no orders');
    [$code,$body]=call_api('GET',$query.'&keyword='.rawurlencode($person['name']));check($code===200&&$body['data']['total']===0,'source search does not match salesperson name');
    [$code,$body]=call_api('GET','/api/bets/tema?lotteryCode=MACAU&allSalespeople=false');check($code===200&&$body['data']['total']>=1&&!array_filter($body['data']['items'],fn($o)=>$o['salespersonId']!=='manager'),'manager-only scope');
    [$code,$body]=call_api('GET','/api/bets/tema?lotteryCode=HONGKONG&salespersonId='.$personId);check($code===200&&$body['data']['total']===1,'Hong Kong isolated from Macau');
    [$code,$body]=call_api('GET',$query.'&status=ERROR');check($code===200&&$body['data']['total']===0,'error-only status filter');
    foreach(['page=0','pageSize=201','page[]=1','keyword[]=x','allSalespeople=bad','status=UNKNOWN'] as $invalid){[$code]=call_api('GET',$query.'&'.$invalid);check($code===422,'reject malformed '.$invalid);}
    [$code]=call_api('GET','/api/bets/tema?lotteryCode=MACAU&issueNumber=1900001');check($code===409,'stale issue cannot silently read another issue');
    $store->update(function(array $s)use($prefix){foreach($s['orders'] as &$row)if($row['id']===$prefix.'_204')$row['totalAmount']='0.20';return $s;});
    [$code,$body]=call_api('GET',$query);check($code===200&&$body['data']['total']===205&&$body['data']['viewRevision']!==$first['viewRevision']&&$body['data']['summary']['amount']==='20.60','same-count content edits change revision and amount');
    [$code,$alias]=call_api('GET',str_replace('/bets/tema?','/bets?',$query));check($code===200&&$alias['data']===$body['data'],'legacy endpoint has identical pagination contract');
    echo "PASSED $passed assertions. Fixture orders are local query-test data, not parsed or settled bets.\n";
}finally{if(is_file($jar))unlink($jar);}
