<?php
require __DIR__.'/bootstrap.php';
use app\support\{AccountStore,IssueCatalog,JsonStore,OrderLedger,OrderQuery,ParserRuleRuntime,PlayConfig,QuickParseException,QuickParser,QuickTaskService,QuickTraceService,WechatInboxService};
putenv('DB_DRIVER=json');
$checks=0;
function preprocess_check(bool $ok,string $label):void {
    global $checks;
    if(!$ok)throw new RuntimeException('FAIL '.$label);
    echo 'PASS '.$label.PHP_EOL;$checks++;
}
function person_rule(string $from,string $to,string $local='',string $skip=''):array {
    return ['enabled'=>true,'sourceText'=>$from,'replacementText'=>$to,'localExclusions'=>$local,'wholeSkipTerms'=>$skip];
}
$state=JsonStore::seed();$person=$state['salespersons'][0];
$run=fn(string $raw,array $rules)=>ParserRuleRuntime::prepare($state,array_replace($person,['rules'=>$rules]),$raw);
$local=person_rule('各','各数',' 数 , 肖，号,组， 尾, ,数 ');
$skip=person_rule('特码','平码','','香港， 各数');
foreach([
    ['01各10 02各数20 各号 各组 各肖 各尾 各',[$local],'01各数10 02各数20 各号 各组 各肖 各尾 各数'],
    ['没有匹配项',[$local],'没有匹配项'],
    ['各10', [array_replace($local,['enabled'=>false])],'各10'],
    ['各数10 各20',[person_rule('各','各数','各数')],'各数10 各数20'],
    ['各0 各1 各. 各* 各+[', [person_rule('各','改','0,.,*,+[')],'各0 改1 各. 各* 各+['],
    ['甲乙大甲乙小甲乙',[person_rule('甲乙','丙','大')],'甲乙大丙小丙'],
    ['01各10',[person_rule('各','各数'),person_rule('数','码')],'01各码10'],
    ["特码01各10\r\n香港02各20",[$skip,$local],"特码01各数10\n香港02各数20"],
    ['特码01各10',[$local,$skip],'平码01各数10'],
    ['香港特码01各10',[person_rule('香港','澳门'),$skip,$local],'澳门特码01各数10'],
    ['甲0乙',[person_rule('甲','丙','','0')],'甲0乙'],
    ['甲1乙',[person_rule('甲','丙','','0')],'丙1乙'],
    ['xA xa',[person_rule('x','y','A')],'xA ya'],
    ['01各10',[person_rule('各','各数','数,肖,号,组')],'01各数10'],
] as [$raw,$rules,$expected]){
    preprocess_check($run($raw,$rules)['document']->text()===$expected,'literal rule '.str_replace(["\r","\n"],' ',$raw));
}
foreach([person_rule('各','各数','数','香港'),person_rule('各','各数','，, '),array_replace($local,['localExclusions'=>['数']])] as $bad){
    try{$run('各10',[$bad]);throw new RuntimeException('Malformed active rule accepted');}
    catch(QuickParseException $e){preprocess_check($e->errorCode==='PERSON_RULE_INVALID','invalid stored rule rejected');}
}
$mapped=$run("😀\r\n各数10 各20",[$local]);
$hits=array_values(array_filter($mapped['hits'],fn($h)=>$h['category']==='PERSON_PREPROCESS'));
preprocess_check(count($hits)===1 && $hits[0]['sourceSpan']===['start'=>9,'end'=>10,'text'=>'各'],'UTF-16 offset and protected occurrence');
$person['rules']=PlayConfig::rules([$local]);
$raw='特码 01各10 02各数20';
$trace=QuickTraceService::analyze($state,$person,['rawText'=>$raw])['trace'];
preprocess_check($trace['saveable'] && $trace['rawText']===$raw && $trace['effectiveNormalizedText']==='特码 01各数10 02各数20' && $trace['executableTotal']==30,'trace preserves raw text and effective text');
foreach([['二肖连 鼠牛各组5','XIAO_LIAN_2',5],['平特尾 0尾1尾各尾10','PING_TE_WEI',20],['特码 鼠牛各肖10','TE_MA',20],['特码 02各号10','TE_MA',10]] as [$input,$code,$total]){
    $preview=QuickParser::parse($state,$person,['rawText'=>$input])['preview'];
    preprocess_check($preview['playCode']===$code && $preview['totalAmount']===$total && $preview['effectiveNormalizedText']===$input,'preserve '.$input);
}
try{QuickParser::parse($state,$person,['rawText'=>'特码 01 02各组10']);throw new RuntimeException('各组 accepted for single numbers');}
catch(QuickParseException $e){preprocess_check($e->errorCode==='PLAY_SUBTYPE_REQUIRED','各组 requires combination');}

$path=dirname(__DIR__).'/runtime/verification-person-preprocess-'.bin2hex(random_bytes(6)).'.json';
try{
    $owner='demo-account';$root=new JsonStore($path);$account=new AccountStore($root,$owner);
    $root->update(function($s){
        $market=&$s['issueCatalog']['markets']['MACAU'];
        foreach($market['items'] as &$issue)if($issue['issueNumber']===$market['current']){
            $issue['openAt']=date(DATE_ATOM,time()-600);$issue['drawAt']=date(DATE_ATOM,time()+600);
        }
        return $s;
    });
    $account->update(function($s)use($local,$skip){
        $s['salespersons'][]=['id'=>'preprocess','name'=>'排除规则群','status'=>'ACTIVE','rules'=>PlayConfig::rules([$local,$skip]),'playConfigs'=>PlayConfig::defaults()];
        return $s;
    });
    $service=new WechatInboxService($account,$owner);$worker=new QuickTaskService($account);
    $room=['group_id'=>'rules@chatroom','group_name'=>'排除规则群'];
    $find=fn($data)=>array_values(array_filter($data['items'],fn($g)=>$g['salespersonId']==='preprocess'))[0];
    $watch=$find($service->discover(['wx_account'=>'wx_demo','rooms'=>[$room],'startedAt'=>time()-100],'sqlite'));
    $watch=$find($service->saveGroup(['wx_account'=>'wx_demo','group_id'=>$room['group_id'],'salespersonId'=>'preprocess','generation'=>$watch['generation'],'lotteryCode'=>'MACAU','autoSubmit'=>true]));
    $account->update(function($s){foreach($s['wechatWatches'] as &$w)if($w['salespersonId']==='preprocess')$w['autoSince']=time()-5;return $s;});
    $base=$room+['wx_account'=>'wx_demo','sender_id'=>'member','msg_type'=>1,'msg_time'=>time(),'watchGeneration'=>$watch['generation']];
    $message=$base+['msg_id'=>'101','content'=>$raw];
    $auto=$service->ingest($message,'sqlite')['message'];
    preprocess_check($auto['status']==='QUEUED','enabled exclusions allow automatic intake');
    for($i=0;$i<3;$i++)$worker->tick();
    $done=$service->detail($auto['id']);
    preprocess_check($done['status']==='RECORDED'&&count($done['orderIds'])===1,'automatic receipt links to one order');
    $order=OrderLedger::find($account->read(),$owner,$done['orderIds'][0]);
    preprocess_check($order['rawText']===$raw && $order['playCode']==='TE_MA' && $order['totalAmount']==='30.00' && array_column($order['items'],'odds')===[47,47],'whole skip preserves original play, price and amounts');
    preprocess_check($service->ingest($message,'sqlite')['duplicate'] && count($account->read()['orders'])===1,'duplicate message does not create another order');
    $manual=$service->ingest($base+['msg_id'=>'102','content'=>'特码 03各5'])['message'];
    // A historical parse failure remains an explicit operator decision, not a background retry.
    $account->update(function($s)use($manual){$r=&$s['wechatInbox'][$manual['id']];$r['status']='FAILED';$r['errorCode']='QUICK_BET_NEW_UNSUPPORTED';$r['errorMessage']='历史预处理失败';return $s;});
    $params=['lotteryCode'=>'MACAU'];$review=$service->preview($manual['id'],$params);
    preprocess_check($review['preview']['playCode']==='PING_MA' && $review['preview']['selectionOdds']===[7] && count($account->read()['orders'])===1,'failed receipt preview uses new rules and stays read-only');
    $service->approve($manual['id'],$params+['reviewCheck'=>$review['reviewCheck']]);
    for($i=0;$i<3;$i++)$worker->tick();
    $fixed=$service->detail($manual['id']);
    preprocess_check($fixed['status']==='RECORDED' && $fixed['errorCode']===null && $fixed['errorMessage']===null,'explicit approval clears previous failure');
    $v=$account->read();$page=OrderQuery::page(OrderLedger::visible($v,$owner),['salespersonId'=>'preprocess'],'MACAU',IssueCatalog::current($v,'MACAU')['issueNumber']);
    preprocess_check($page['visibleTotal']===2 && $page['summary']['amount']==='35.00' && array_column($page['items'],'playCode')===['PING_MA','TE_MA'],'workbench query shows both orders and correct total');
}finally{if(is_file($path))unlink($path);}
echo "PASSED $checks salesperson preprocessing assertions.\n";
