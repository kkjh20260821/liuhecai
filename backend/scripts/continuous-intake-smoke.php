<?php
require __DIR__.'/bootstrap.php';
use app\support\{JsonStore,ContinuousIntake,IssueSchedule,IssueCatalog,AccountStore,AccountDirectory,QuickParser};
$passed=0;
function ci_check(bool $ok,string $label):void{global $passed;if(!$ok)throw new RuntimeException('FAIL '.$label);$passed++;echo "PASS $label\n";}
function ci_state():array{
    $state=JsonStore::upgrade(JsonStore::seed());
    $state['intakePolicy']=['mode'=>'CONTINUOUS','markets'=>['MACAU'=>['rollover'=>'DAILY'],'HONGKONG'=>['rollover'=>'CATALOG']]];
    foreach(['MACAU','HONGKONG'] as $market){
        $state['issueCatalog']['markets'][$market]['current']='2026334';
        $state['issueCatalog']['markets'][$market]['items']=[
            ['issueNumber'=>'2026333','businessDate'=>'2026-11-29','drawAt'=>'2026-11-29T21:30:00+08:00','openAt'=>'2026-11-29T17:30:00+08:00','status'=>'SETTLED','numbers'=>[8,15,19,33,37,6],'special'=>43],
            ['issueNumber'=>'2026334','businessDate'=>'2026-11-30','drawAt'=>'2026-11-30T21:30:00+08:00','openAt'=>'2026-11-30T17:30:00+08:00','status'=>'CLOSED','numbers'=>[],'special'=>null],
        ];
        $state['lotteryManagement'][$market]=['revision'=>1,'autoMode'=>true,'openTime'=>'17:30:00','drawTime'=>'21:30:00','managedIssues'=>['2026334'=>['revision'=>1,'accountOpening'=>true,'previousCurrent'=>'2026333']]];
    }
    $state['orders']=[['id'=>'prior-order','ownerId'=>'demo-account','issueNumber'=>'2026333','lotteryCode'=>'MACAU','status'=>'SETTLED']];
    return $state;
}
$state=ci_state();$before=$state;$cut=strtotime('2026-11-30T21:30:00+08:00');
foreach(['00:00:00','16:00:00','17:29:59','21:29:59'] as $clock){
    $p=IssueSchedule::project($state,'MACAU',strtotime('2026-11-30T'.$clock.'+08:00'));
    ci_check($p['current']==='2026334'&&$p['items'][1]['status']==='OPEN','current issue accepts at '.$clock.' regardless of personal opening');
}
$at=ContinuousIntake::advance($state,$cut);$p=IssueSchedule::project($at,'MACAU',$cut);
ci_check($p['current']==='2026335'&&end($p['items'])['status']==='OPEN','exact draw cutoff opens next period');
ci_check($p['items'][1]['status']==='CLOSED'&&end($p['items'])['numbers']===[],'old issue closes without inventing draw result');
ci_check(end($p['items'])['drawAt']==='2026-12-01T21:30:00+08:00'&&end($p['items'])['openAt']==='2026-11-30T21:30:00+08:00','rollover spans entire gap through next daily draw');
ci_check(ContinuousIntake::advance($at,$cut)===$at,'repeated cutoff processing is idempotent');
ci_check($at['orders']===$before['orders']&&$at['issueCatalog']['markets']['MACAU']['items'][0]===$before['issueCatalog']['markets']['MACAU']['items'][0],'old orders and settled result immutable');
ci_check($state===$before,'projection leaves input untouched');
$missed=ContinuousIntake::advance($state,$cut+3*86400+1);ci_check($missed['issueCatalog']['markets']['MACAU']['current']==='2026338','multiple days of downtime catch up to correct daily period');
$year=ci_state();$year['issueCatalog']['markets']['MACAU']['items']=[['issueNumber'=>'2026365','businessDate'=>'2026-12-31','drawAt'=>'2026-12-31T21:30:00+08:00','openAt'=>'2026-12-30T21:30:00+08:00','status'=>'OPEN','numbers'=>[],'special'=>null]];$year['issueCatalog']['markets']['MACAU']['current']='2026365';
$newYear=ContinuousIntake::advance($year,strtotime('2026-12-31T21:30:00+08:00'));ci_check($newYear['issueCatalog']['markets']['MACAU']['current']==='2027001','year boundary resets daily period to 001');
$fenced=ci_state();$fenced['issueDeletionFences']['MACAU:2026335']=['jobId'=>'test'];$closed=ContinuousIntake::advance($fenced,$cut);ci_check(count($closed['issueCatalog']['markets']['MACAU']['items'])===2&&$closed['issueCatalog']['markets']['MACAU']['items'][1]['status']==='CLOSED','deleted next period is never recreated');
$deleted=ci_state();$deleted['issueCatalog']['markets']['MACAU']['current']=null;ci_check(ContinuousIntake::advance($deleted,$cut)['issueCatalog']['markets']['MACAU']===$deleted['issueCatalog']['markets']['MACAU'],'unconfigured/deleted current does not get silently restored');
$hk=IssueSchedule::project($state,'HONGKONG',$cut+1);ci_check(count($hk['items'])===2&&$hk['items'][1]['status']==='CLOSED','Hong Kong never fabricates a daily date under catalog policy');
$known=$state;$known['issueCatalog']['markets']['HONGKONG']['items'][]=['issueNumber'=>'2026335','businessDate'=>'2026-12-03','drawAt'=>'2026-12-03T21:30:00+08:00','openAt'=>'2026-12-03T17:30:00+08:00','status'=>'CLOSED','numbers'=>[],'special'=>null];
$hk=IssueSchedule::project($known,'HONGKONG',$cut);ci_check($hk['current']==='2026335'&&end($hk['items'])['status']==='OPEN','known Hong Kong next issue opens immediately without waiting days');
$inactive=$state;unset($inactive['intakePolicy']);ci_check(ContinuousIntake::advance($inactive,$cut)===$inactive,'policy absent preserves existing scheduling contracts');
foreach(['17:30','21:30','00:00'] as $clock){$personal=$state;$personal['issueSettings']['macau']=$clock;$p=IssueSchedule::project($personal,'MACAU',$cut-3600);ci_check($p['current']==='2026334'&&$p['items'][1]['status']==='OPEN','personal setting '.$clock.' cannot block continuous mode');}
$storePath=dirname(__DIR__).'/runtime/verification-continuous-'.bin2hex(random_bytes(6)).'.json';$store=new JsonStore($storePath);
$live=ci_state();$now=time();$draw=(new DateTimeImmutable('@'.($now-1)))->setTimezone(new DateTimeZone('Asia/Shanghai'))->format(DATE_ATOM);
$live['issueCatalog']['markets']['MACAU']['items'][1]['drawAt']=$draw;$live['issueCatalog']['markets']['MACAU']['items'][1]['businessDate']=substr($draw,0,10);
$store->update(fn($s)=>$live);$read=$store->read();ci_check($read['issueCatalog']['markets']['MACAU']['current']==='2026335','fresh store read resolves cutoff before any worker poll');
$store->update(fn($s)=>$s);$persisted=json_decode(file_get_contents($storePath),true,512,JSON_THROW_ON_ERROR);ci_check($persisted['issueCatalog']['markets']['MACAU']['current']==='2026335','root transaction persists newly generated directory');
$snap=AccountStore::snapshot($persisted,AccountDirectory::primary($persisted)['id']);ci_check(ContinuousIntake::enabled($snap)&&IssueCatalog::current($snap,'MACAU')['issueNumber']==='2026335','account snapshot shares platform cutoff rule');
echo "PASSED $passed continuous intake assertions.\n";
