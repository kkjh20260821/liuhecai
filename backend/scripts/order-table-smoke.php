<?php
require __DIR__.'/bootstrap.php';

use app\support\{AccountDirectory,AccountStore,BusinessAccess,JsonStore,OrderDisplayProjection,OrderLedger,OrderQuery,SalesReportService};

function table_isolated_path(): string {
    $path=getenv('DFH_STATE_PATH');
    if(getenv('DB_DRIVER')!=='json'||!$path||!preg_match('/^verification-order-table-[A-Za-z0-9_-]+\.json$/D',basename($path))||realpath(dirname($path))!==realpath(__DIR__.'/../runtime'))throw new RuntimeException('Require isolated backend/runtime/verification-order-table-*.json and DB_DRIVER=json');
    return $path;
}
if(($argv[1]??'')==='--serve'){
    table_isolated_path();
    if(getenv('APP_HOST')!=='127.0.0.1'||!preg_match('/^\d{4,5}$/D',(string)getenv('APP_PORT'))||getenv('APP_PORT')==='8789')throw new RuntimeException('Use a dedicated loopback port, not 8789');
    $argv=$_SERVER['argv']=[__FILE__,'start'];support\App::run();return;
}

$passed=0;
function table_check(bool $value,string $label): void {global $passed;if(!$value)throw new RuntimeException('FAIL '.$label);$passed++;echo 'PASS '.$label.PHP_EOL;}
function table_reject(callable $call,string $label): void {try{$call();}catch(InvalidArgumentException){table_check(true,$label);return;}throw new RuntimeException('Expected rejection: '.$label);}
function table_order(string $id,array $overrides=[]): array {
    return array_replace(['id'=>$id,'ownerId'=>'demo-account','salespersonId'=>'p1','salespersonName'=>'历史姓名',
        'lotteryCode'=>'MACAU','issueNumber'=>'2026329','status'=>'SETTLED','createdAt'=>'2026-11-25 00:00:00',
        'playName'=>'特码','playCode'=>'TE_MA','totalAmount'=>'10.00','winAmount'=>'470.00','settlementAmount'=>'460.40',
        'configSnapshot'=>['oddsA'=>47,'rebateRate'=>4,'rebateEnabled'=>true],
        'items'=>[['id'=>$id.'-item','number'=>1,'selection'=>[1],'amount'=>'10.00','cents'=>1000,'winAmount'=>'470.00']]],$overrides);
}
function table_fixture(): array {
    $state=JsonStore::seed();
    $state['salespersons']=[['id'=>'manager','name'=>'管理员'],['id'=>'p1','name'=>'当前姓名','playConfigs'=>[['rebateRate'=>99]]],['id'=>'p2','name'=>'跨市场'],['id'=>'p0','name'=>'零业绩'],['id'=>'pd','name'=>'删除后目录名','status'=>'DELETED']];
    $state['orders']=[
        table_order('local-start'),table_order('offset-start',['createdAt'=>'2026-11-24T16:00:00Z']),
        table_order('offset-end',['createdAt'=>'2026-11-25T15:59:59.999999Z']),
        table_order('before',['createdAt'=>'2026-11-24T15:59:59Z']),table_order('after',['createdAt'=>'2026-11-25T16:00:00Z']),
        table_order('hongkong',['salespersonId'=>'p2','lotteryCode'=>'HONGKONG','issueNumber'=>'2025001','createdAt'=>'2026-11-25T01:00:00+08:00']),
        table_order('deleted-person',['salespersonId'=>'pd','salespersonName'=>'删除前姓名']),
        table_order('manager',['salespersonId'=>'manager']),table_order('deleted-order',['status'=>'DELETED']),
        table_order('foreign',['ownerId'=>'other']),table_order('bad-date',['createdAt'=>'2026-02-30 12:00:00']),
        table_order('bad-time',['createdAt'=>'2026-11-25T24:00:00+08:00']),
        table_order('pending',['status'=>'RECORDED','createdAt'=>'2026-11-26 12:00:00']),
    ];
    $primary=AccountDirectory::primary($state);
    foreach(['review'=>['BUSINESS_ORDER_REVIEW'],'sales'=>['BUSINESS_SALESPERSONS'],'data'=>['BUSINESS_DATA_CENTER'],'none'=>[]] as $kind=>$permissions){
        $account=array_merge($primary,['id'=>'table-'.$kind,'login'=>'table-'.$kind.'@example.test','roles'=>['ADMIN'],'permissions'=>$permissions]);
        AccountDirectory::save($state,$account);
        $state['accountBusiness'][$account['id']]=['salespersons'=>[['id'=>'only','name'=>'隔离业务员']],'orders'=>[table_order('partition-'.$kind,['ownerId'=>$account['id'],'salespersonId'=>'only'])]];
    }
    foreach(['primary'=>'demo-account','review'=>'table-review','sales'=>'table-sales','data'=>'table-data','none'=>'table-none'] as $kind=>$id){
        $account=AccountDirectory::find($state,$id);$token='table-test-'.$kind;
        $state['sessions']['sha256:'.hash('sha256',$token)]=['sessionId'=>$token,'accountId'=>$id,'login'=>$account['login'],'identityVersion'=>1,'createdAt'=>date(DATE_ATOM),'lastActiveAt'=>date(DATE_ATOM),'expiresAt'=>time()+3600];
    }
    return $state;
}

final class TableReadStore extends JsonStore {
    public int $reads=0;public int $writes=0;
    public function __construct(public array $state){}
    public function read(): array {$this->reads++;return $this->state;}
    public function update(callable $mutator): array {$this->writes++;throw new RuntimeException('Read projection must not mutate');}
}

$raw=table_order('projection');$before=$raw;$row=OrderDisplayProjection::order($raw);
table_check($row['amount']==='10.00'&&$row['rebate']==='0.40'&&$row['win']==='470.00'&&$row['settlement']==='460.40','persisted settled values and historical rebate');
table_check($row['rebateDerivedFromSnapshot']&&$row['status']==='SETTLED'&&$row['totalAmount']==='10.00'&&$row['salesperson']==='历史姓名'&&$raw===$before,'aliases preserve original raw input');
$items=OrderDisplayProjection::items($raw);
table_check($items[0]['orderStatus']==='SETTLED'&&$items[0]['resultStatus']==='WON'&&$items[0]['odds']===47&&$items[0]['rebateAmount']==='0.40','winning item projection and historical odds');
$legacy=$raw;unset($legacy['playCode'],$legacy['items'][0]['id']);$legacy['items'][0]['label']=null;
$legacyExpected=OrderLedger::items($legacy)[0];$legacyActual=OrderDisplayProjection::items($legacy)[0];
$metadata=array_flip(['id','label','selectionText','playCode','betNumber','odds','oddsB','rebateRate','orderRevision']);
table_check(array_intersect_key($legacyActual,$metadata)==array_intersect_key($legacyExpected,$metadata),'direct legacy projection preserves normalize id label selectionText and odds metadata');
$legacy['items'][0]['id']='persisted-child';$legacy['items'][0]['selectionText']='持久内容';
table_check(OrderDisplayProjection::items($legacy)[0]['id']==='persisted-child'&&OrderDisplayProjection::items($legacy)[0]['selectionText']==='持久内容','saved item identity and display text retain precedence');
$pending=table_order('pending',['status'=>'RECORDED']);$p=OrderDisplayProjection::order($pending);
table_check($p['status']==='RECORDED'&&$p['displayStatus']==='PENDING'&&$p['win']===null&&$p['settlement']===null,'pending status never fabricates stored fixture winnings');
table_check(OrderDisplayProjection::items($pending)[0]['winAmount']===null&&OrderDisplayProjection::items($pending)[0]['resultStatus']==='PENDING','pending item cannot be winning');
$loser=$raw;$loser['winAmount']='0.00';$loser['items'][0]['winAmount']='0.00';unset($loser['settlementAmount']);
table_check(OrderDisplayProjection::order($loser)['win']==='0.00'&&OrderDisplayProjection::items($loser)[0]['resultStatus']==='LOST'&&OrderDisplayProjection::order($loser)['settlement']===null,'persisted loss zero known, missing settlement stays unknown');
foreach([null,true,[],new stdClass(),'1.001','1e2','-1',' NaN',' 1','1 ','1000000000000',INF,NAN] as $bad)table_check(OrderDisplayProjection::cents($bad)===null,'reject invalid currency '.get_debug_type($bad).' '.(is_scalar($bad)?(string)$bad:''));
table_check(OrderDisplayProjection::cents('999999999999.99')===99999999999999&&OrderDisplayProjection::money(-123)==='-1.23','exact maximum precision and signed output');
$huge=table_order('huge',['totalAmount'=>'999999999999.99','items'=>[['amount'=>'999999999999.99','selection'=>[1]]],'configSnapshot'=>['rebateRate'=>100]]);
table_check(OrderDisplayProjection::order($huge)['rebate']==='999999999999.99','rebate calculation cannot overflow at supported maximum');
$round=table_order('round',['totalAmount'=>'0.05','items'=>[['amount'=>'0.05','selection'=>[1]]],'configSnapshot'=>['rebateRate'=>10]]);
table_check(OrderDisplayProjection::order($round)['rebate']==='0.01','historical rebate rounds half cent to one cent');
$disabled=$raw;$disabled['configSnapshot']['rebateEnabled']=false;
table_check(OrderDisplayProjection::order($disabled)['rebate']==='0.00','disabled historical rebate is known zero');
$bad=$raw;unset($bad['configSnapshot']);
table_check(OrderDisplayProjection::order($bad)['rebate']===null,'missing historical rebate is unknown');
$saved=$bad;$saved['items'][0]['rebateAmount']='0.25';
table_check(OrderDisplayProjection::order($saved)['rebate']==='0.25'&&!OrderDisplayProjection::order($saved)['rebateDerivedFromSnapshot'],'saved item rebate takes precedence without historical config');
$bad=$raw;$bad['totalAmount']='10.001';table_check(OrderDisplayProjection::order($bad)['amount']===null,'invalid parent precision is not rounded');
$bad=$raw;$bad['items'][0]['amount']='9.00';table_check(OrderDisplayProjection::order($bad)['amount']===null,'parent child amount contradiction becomes unknown');
$bad=$raw;$bad['items'][0]['winAmount']='1.00';table_check(OrderDisplayProjection::order($bad)['win']===null&&OrderDisplayProjection::order($bad)['settlement']===null,'contradictory persisted win invalidates settlement display');
$bad=$raw;$bad['items'][0]['resultStatus']='LOST';table_check(OrderDisplayProjection::items($bad)[0]['winAmount']===null&&OrderDisplayProjection::order($bad)['win']===null,'contradictory result flag cannot highlight a win');
$bad=$raw;$bad['rebateAmount']='1.00';table_check(OrderDisplayProjection::order($bad)['rebate']===null,'contradictory parent rebate becomes unknown');
$bad=$raw;$bad['configSnapshot']['rebateEnabled']='false';table_check(OrderDisplayProjection::order($bad)['rebate']===null,'malformed historical switch is not truthy configuration');
$bad=$raw;$bad['configSnapshot']['rebateEnabled']=null;table_check(OrderDisplayProjection::order($bad)['rebate']===null,'explicit unknown historical switch is not defaulted');
$bad=$raw;$bad['items'][0]['variantCode']='C';table_check(OrderDisplayProjection::order($bad)['rebate']===null,'unknown historical variant is not silently variant A');
$bad=$raw;$bad['resultStatus']='LOST';table_check(OrderDisplayProjection::order($bad)['win']===null,'contradictory parent result is unknown');
$bad=$raw;$bad['settlement']='123.00';table_check(OrderDisplayProjection::order($bad)['settlement']===null,'contradictory settlement aliases become unknown');
$bad=$raw;$bad['settlementAmount']='-9.60';table_check(OrderDisplayProjection::order($bad)['settlement']==='-9.60','signed persisted settlement is not recomputed from an invented formula');
$empty=array_fill_keys(OrderDisplayProjection::FIELDS,'0.00');
table_check(OrderDisplayProjection::summary([])===$empty,'empty set is known zero');
$mix=OrderDisplayProjection::summary([$raw,$pending]);
table_check($mix===['amount'=>'20.00','rebate'=>'0.80','win'=>null,'settlement'=>null],'unknown propagation per aggregate field');

$state=table_fixture();$spy=new TableReadStore($state);$service=new SalesReportService(new AccountStore($spy,'demo-account'));
$report=$service->report('demo-account',['date'=>'2026-11-25']);
table_check($spy->reads===1&&$spy->writes===0&&$spy->state===$state,'report uses one account snapshot and zero writes');
table_check($report['summary']===['amount'=>'50.00','rebate'=>'2.00','win'=>'2350.00','settlement'=>'2302.00'],'calendar day boundaries and cross-market historical issues');
$byId=array_column($report['rows'],null,'salespersonId');
table_check(count($report['rows'])===4&&!isset($byId['manager'])&&$byId['pd']['salesperson']==='删除前姓名','manager excluded and deleted salesperson retained with historical name');
table_check($byId['p1']['salesperson']==='当前姓名'&&$byId['p1']['amount']==='30.00'&&$byId['p1']['rebate']==='1.20','active name from directory, rebate from historical snapshot');
table_check(array_intersect_key($byId['p0'],$empty)===$empty,'current salesperson without orders has four known zero values');
table_check($report['scope']['excludedInvalidDateCount']===2&&!$report['scope']['sourceScopeKnown']&&$report['scope']['timeZone']==='Asia/Shanghai','invalid persisted dates excluded with explicit local scope');
$next=$service->report('demo-account',['date'=>'2026-11-26']);
table_check($next['summary']===['amount'=>'20.00','rebate'=>'0.80','win'=>null,'settlement'=>null],'upper boundary moves to following day, pending values stay unknown');
table_check($service->report('demo-account',['date'=>'2026-11-23'])['summary']===$empty,'empty reporting date has zero summary');
$zoneBefore=date_default_timezone_get();date_default_timezone_set('UTC');
try{table_check($service->report('demo-account',['date'=>'2026-11-25'])===$report,'legacy timestamps use Shanghai independently of process timezone');}finally{date_default_timezone_set($zoneBefore);}
$dateState=$state;$dateState['orders']=[table_order('negative-offset',['createdAt'=>'2026-11-24T11:00:00-05:00']),table_order('bad-offset',['createdAt'=>'2026-11-25T00:00:00+14:01'])];
$dateReport=(new SalesReportService(new TableReadStore($dateState)))->report('demo-account',['date'=>'2026-11-25']);
table_check($dateReport['summary']['amount']==='10.00'&&$dateReport['scope']['excludedInvalidDateCount']===1,'negative offset converts date, impossible offset is excluded');
foreach([[],['date'=>'2026-02-30'],['date'=>'2026-13-01'],['date'=>'0000-01-01'],['date'=>'2026-1-01'],['date'=>'2026-11-25 '],['date'=>null],['date'=>[]],['date'=>true],['date'=>'2026-11-25','lotteryCode'=>'MACAU']] as $query)table_reject(fn()=>$service->report('demo-account',$query),'strict date/query '.json_encode($query));
table_check($service->report('demo-account',['date'=>'2024-02-29'])['date']==='2024-02-29','valid leap day accepted');
$other=(new SalesReportService(new AccountStore($spy,'table-review')))->report('table-review',['date'=>'2026-11-25']);
table_check(count($other['rows'])===1&&$other['rows'][0]['salespersonId']==='only'&&$other['summary']['amount']==='10.00','account partition excludes primary and foreign rows');
$many=[];for($i=0;$i<205;$i++)$many[]=table_order('page-'.$i);
$page=OrderQuery::page($many,['pageSize'=>50],'MACAU','2026329');
table_check(count($page['items'])===50&&$page['summary']['amount']==='2050.00'&&$page['summary']['rebate']==='82.00','query summary includes every page');
table_check(!array_key_exists('displayStatus',$page['items'][0])&&!array_key_exists('rebateAmount',$page['items'][0]['items'][0]),'OrderQuery preserves raw rows for strict export');
$expected=hash('sha256',json_encode(['MACAU','2026329','',[],'',array_reverse($many)],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
table_check($page['viewRevision']===$expected&&OrderQuery::page($many,['page'=>2],'MACAU','2026329')['viewRevision']===$expected,'revision still hashes original filtered orders');

if(isset($argv[1])){
    $base=rtrim($argv[1],'/');$path=table_isolated_path();
    if(!in_array(parse_url($base,PHP_URL_HOST),['127.0.0.1','localhost'],true)||parse_url($base,PHP_URL_PORT)===8789)throw new RuntimeException('HTTP smoke requires dedicated localhost server, not 8789');
    $store=new JsonStore($path);$store->update(fn()=>JsonStore::upgrade($state));$httpBefore=$store->read();
    function table_http(string $method,string $path,string $kind='primary'): array {
        global $base;
        $curl=curl_init($base.$path);$headers=['Content-Type: application/json'];if($kind!=='anonymous')$headers[]='Authorization: Bearer table-test-'.$kind;
        curl_setopt_array($curl,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_HTTPHEADER=>$headers,CURLOPT_TIMEOUT=>10]);
        $raw=curl_exec($curl);$status=curl_getinfo($curl,CURLINFO_RESPONSE_CODE);if($raw===false)throw new RuntimeException(curl_error($curl));curl_close($curl);
        return [$status,$raw===''?[]:json_decode($raw,true,512,JSON_THROW_ON_ERROR)];
    }
    $endpoint='/api/bets/tema/salesperson-report?date=2026-11-25';
    [$status,$body]=table_http('GET',$endpoint);table_check($status===200&&$body['data']['summary']===$report['summary'],'HTTP report reads exact dedicated fixture');
    table_check($store->read()===$httpBefore,'HTTP report preserves complete initialized state contents');
    $businessBefore=AccountStore::snapshot($store->read(),'demo-account');
    foreach(['review','sales'] as $kind){[$status,$body]=table_http('GET',$endpoint,$kind);table_check($status===200&&count($body['data']['rows'])===1&&$body['data']['rows'][0]['salespersonId']==='only','HTTP module and owner '.$kind);}
    foreach(['data','none'] as $kind){[$status]=table_http('GET',$endpoint,$kind);table_check($status===403,'HTTP denied module '.$kind);}
    [$status]=table_http('GET',$endpoint,'anonymous');table_check($status===401,'HTTP requires login');
    foreach(['POST','PUT','PATCH','DELETE','HEAD'] as $method){[$status]=table_http($method,$endpoint);table_check($status===405,'HTTP rejects method '.$method);}
    foreach(['','?date=2026-02-30','?date[]=2026-11-25','?date=2026-11-25&salespersonId=p1','?date=2026-11-25&lotteryCode=MACAU'] as $query){[$status]=table_http('GET','/api/bets/tema/salesperson-report'.$query);table_check($status===422,'HTTP strict query '.$query);}
    $current=app\support\IssueCatalog::current($state,'MACAU')['issueNumber'];
    $store->update(function($s)use($current){$s['orders'][]=table_order('current-display',['issueNumber'=>$current]);return $s;});
    [$status,$body]=table_http('GET','/api/bets/tema?lotteryCode=MACAU&keyword=current-unmatched');table_check($status===200&&$body['data']['summary']===array_fill_keys(OrderDisplayProjection::FIELDS,'0.00'),'HTTP empty order summary known zero');
    [$status,$body]=table_http('GET','/api/bets/tema?lotteryCode=MACAU');$rows=array_column($body['data']['items'],null,'id');
    table_check($status===200&&$rows['current-display']['status']==='SETTLED'&&$rows['current-display']['amount']==='10.00'&&$rows['current-display']['rebate']==='0.40','HTTP display aliases preserve raw state');
    [$status,$body]=table_http('GET','/api/bets/tema/current-display/items');table_check($status===200&&$body['data'][0]['resultStatus']==='WON'&&$body['data'][0]['rebateAmount']==='0.40','HTTP item endpoint exposes verified highlight values');
    [$status]=table_http('GET','/api/bets/tema/current-display/items','review');table_check($status===404,'HTTP foreign order details hidden');
    $after=AccountStore::snapshot($store->read(),'demo-account');array_pop($after['orders']);
    table_check($after===$businessBefore,'HTTP reads and failures preserve business state');
}
echo 'PASSED '.$passed.' assertions; service reads are non-mutating; HTTP fixtures are synthetic, not a settlement engine.'.PHP_EOL;
