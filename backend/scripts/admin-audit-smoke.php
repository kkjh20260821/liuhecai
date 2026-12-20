<?php
require __DIR__.'/bootstrap.php';
use app\support\AdminAuditLog;
use app\support\JsonStore;

$path=__DIR__.'/../runtime/verification-audit-'.bin2hex(random_bytes(6)).'.json';
$store=new JsonStore($path); $count=0;
function ac(bool $ok,string $label): void {global $count;if(!$ok)throw new RuntimeException('FAIL '.$label);$count++;echo "PASS $label\n";}
function rejects(callable $fn,string $label): void {try{$fn();}catch(InvalidArgumentException){ac(true,$label);return;}ac(false,$label);}
try {
    $row=['id'=>'same-id','actor'=>'operator@example.test','action'=>'DISPLAY_NAME','accountId'=>'account-one','requestId'=>'request-one',
        'createdAt'=>'2026-11-24T16:00:00Z','before'=>['displayName'=>'PRIVATE_OLD','status'=>'ACTIVE','passwordHash'=>'PRIVATE_HASH','arbitrarySecretKey'=>'secret'],
        'after'=>['displayName'=>'PRIVATE_NEW','status'=>'ACTIVE','passwordHash'=>'PRIVATE_HASH'], 'reason'=>'PRIVATE_REASON','ipAddress'=>'192.0.2.8'];
    $store->update(function($s)use($row){
        $s['adminAudit']=[array_replace($row,['action'=>'WALLET_RECHARGE','accountId'=>null,'memberId'=>'legacy-one','createdAt'=>'2026-11-25T00:00:00+08:00','amount'=>'0.10']),
            array_replace($row,['id'=>'before','action'=>'PASSWORD','createdAt'=>'2026-11-24T15:59:59Z']),
            array_replace($row,['id'=>'end','action'=>'STATUS','createdAt'=>'2026-11-25T15:59:59Z']),
            array_replace($row,['id'=>'after','action'=>'PASSWORD','createdAt'=>'2026-11-25T16:00:00Z']),
            array_replace($row,['id'=>'no-zone','action'=>'STATUS','createdAt'=>'2026-11-25 02:00:00','ipAddress'=>'<bad>'])];
        $s['adminMemberAudit']=[$row,array_replace($row,['id'=>'different','action'=>'DISPLAY_NAME_EXTRA'])];
        $s['membershipCatalogAudit']=[['id'=>'plan-one','actor'=>'operator@example.test','action'=>'PLAN_UPDATED','planCode'=>'PRO','createdAt'=>'2026-11-25T03:00:00+08:00','before'=>['price'=>'10.00'],'after'=>['price'=>'20.00']]];
        foreach(['tomorrow','2026-02-30T01:00:00Z','2026-11-25T24:01:00Z','2026-11-25T01:00:00+14:30'] as $i=>$bad)$s['adminMemberAudit'][]=array_replace($row,['id'=>'invalid-'.$i,'createdAt'=>$bad]);
        return $s;
    });
    $original=hash_file('sha256',$path);$service=new AdminAuditLog($store);
    $day=$service->read(['startDate'=>'2026-11-25','endDate'=>'2026-11-25']);
    ac($day['total']===6,'inclusive Shanghai day includes UTC midnight crossing and excludes adjacent seconds');
    ac($day['omittedCount']===4,'invalid absolute dates are reported as omitted, not interpreted relatively');
    ac($day['timezone']==='Asia/Shanghai'&&$day['readOnly']===true,'response declares Shanghai timezone and read-only scope');
    ac($day['items'][0]['id']==='end','time ordering is chronological across offsets');
    $filtered=$service->read(['actionCode'=>'MEMBER_DISPLAY_NAME_CHANGED']);
    ac($filtered['total']===1&&$filtered['items'][0]['id']==='same-id','actionCode matches exact mapped action and excludes a similarly prefixed event');
    ac($service->read(['actionCode'=>'DISPLAY_NAME'])['total']===1,'raw action code query remains supported exactly');
    ac($service->read(['action'=>'DISPLAY_NAME'])['total']===2,'legacy action substring query remains compatible');
    $event=$filtered['items'][0];
    ac($event['changedFields']===['displayName'],'only changed allowlisted fields are projected');
    ac($event['details']===['姓名已变更','请求编号：request-one'],'detail list is built from safe fields only');
    ac($event['ipAddress']==='192.0.2.8','persisted valid IP is retained');
    $json=json_encode($service->read([]),JSON_UNESCAPED_UNICODE);
    ac(!str_contains($json,'PRIVATE_')&&!str_contains($json,'arbitrarySecretKey'),'private values and arbitrary field names never leave projection');
    ac($service->read(['keyword'=>'PRIVATE_REASON'])['total']===0,'redacted reason cannot be inferred through search');
    ac($service->read(['keyword'=>'192.0.2.8','actionCode'=>'MEMBER_DISPLAY_NAME_CHANGED'])['total']===1,'keyword and exact type filters intersect');
    ac($service->read(['keyword'=>'OPERATOR@EXAMPLE.TEST'])['total']===8,'keyword matching is case insensitive');
    ac($service->read(['source'=>'PLAN'])['items'][0]['targetType']==='PLAN','catalog changes join the local audit feed');
    ac($service->read(['source'=>'PLAN'])['items'][0]['targetId']==='PRO','catalog target uses stored plan code');
    ac($service->read(['keyword'=>'legacy-one'])['items'][0]['targetType']==='FINANCE_MEMBER','legacy finance target remains distinct from real account wallet');
    ac($service->read(['keyword'=>'no-zone'])['total']===0,'IDs are not implicitly searched as content');
    $status=$service->read(['actionCode'=>'MEMBER_STATUS_CHANGED']);
    ac($status['items'][1]['ipAddress']===null,'invalid source IP stays unknown');
    ac($status['items'][1]['createdAt']==='2026-11-25T02:00:00+08:00','unqualified stored timestamp explicitly uses Shanghai');
    ac($service->read([],50)['pageSize']===50&&$service->read([])['pageSize']===20,'source named and legacy endpoints can use their separate defaults');
    $pages=[];for($p=1;$p<=4;$p++)foreach($service->read(['page'=>(string)$p,'pageSize'=>'2'])['items'] as $item)$pages[]=$item['source'].':'.$item['id'];
    ac(count(array_unique($pages))===8,'stable paging keeps same ID across different buckets distinct');
    ac($service->read(['page'=>'999','pageSize'=>'100'])['items']===[],'out-of-range page returns no invented rows');
    foreach([['keyword'=>[]],['source'=>'INVALID'],['startDate'=>'2026-02-30'],['startDate'=>'2026-11-26','endDate'=>'2026-11-25'],['page'=>'0'],['pageSize'=>'101'],['action'=>'A','actionCode'=>'B'],['ownerId'=>'foreign']] as $query)rejects(fn()=>$service->read($query),'rejects '.json_encode($query));
    ac($original===hash_file('sha256',$path),'queries never change the persisted state');
    echo "PASSED $count assertions\n";
} finally {if(is_file($path))unlink($path);}
