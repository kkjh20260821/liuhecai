<?php

// Playwright owns this server. Never attach it to the preview state or a running API.
$suite = $argv[1] ?? '';
$continuousIntake=$suite==='continuous-intake';
if($continuousIntake)$suite='orders';
$historyStatistics=$suite==='history-statistics';
if($historyStatistics)$suite='exports';
if (!in_array($suite, ['dashboard-access', 'order-receipt', 'data-center-settlement', 'current-documents', 'issue-deletion', 'sidebar-settlement', 'settlement-review', 'issue-settlement', 'admin-opening-times', 'admin-lottery-sync', 'admin-lottery-manual', 'admin-lottery-sources', 'image-ocr', 'order-view-limit', 'admin', 'admin-members', 'admin-plans', 'feedback', 'quick', 'orders', 'exports', 'announcements', 'accounts', 'billing', 'help', 'shell', 'dashboard', 'dashboard-window', 'issues', 'invitation-orders', 'membership-renewal', 'membership-access', 'business-access'], true)) {
    throw new RuntimeException('Expected browser-server.php admin|feedback|quick|orders|exports|announcements|accounts|billing|help|shell|dashboard|dashboard-window|issues');
}
$run = $suite . '-' . getmypid() . '-' . bin2hex(random_bytes(4));
$runtime = dirname(__DIR__) . '/runtime';
foreach ([
    'APP_HOST' => '127.0.0.1',
    'APP_PORT' => '8789',
    'DB_DRIVER' => 'json',
    'DFH_STATE_PATH' => "$runtime/verification-browser-$run.json",
    'DFH_FEEDBACK_STORAGE' => "$runtime/verification-browser-files-$run",
    'DFH_IMAGE_CASE_STORAGE' => "$runtime/verification-browser-images-$run",
    'IMAGE_OCR_ENGINE' => $suite === 'image-ocr' ? 'windows' : '',
    'IMAGE_OCR_LANGUAGE' => 'zh-Hans-CN',
    'COOKIE_SECURE' => 'false',
    'WEBMAN_WORKERS' => '1',
] as $key => $value) {
    putenv("$key=$value");
}
// Match the tests even when the main application's .env has different credentials.
foreach ([
    'DEMO_ACCESS_CODE' => 'local-demo-gate',
    'DEMO_LOGIN' => 'demo@example.test',
    'DEMO_PASSWORD' => 'ChangeMe_12345',
    'DEMO_ADMIN_LOGIN' => 'admin@example.test',
    'DEMO_ADMIN_PASSWORD' => 'ChangeAdmin_12345',
    'ACCOUNTING_DEMO_CODE' => 'LOCAL-LEDGER-DEMO',
] as $key => $value) {
    putenv($key . '=' . (getenv($key) ?: $value));
}
require __DIR__ . '/bootstrap.php';
if(in_array($suite,['admin-lottery-sources','admin-lottery-sync'],true))putenv('LOTTERY_SOURCE_ALLOW_HTTP_LOOPBACK=true');
putenv('LOTTERY_SYNC_ENABLED='.($suite==='admin-lottery-sync'?'true':'false'));
if ($suite === 'order-view-limit') {
    require __DIR__.'/order-view-limit-fixture.php';
    $fixtureStore=new app\support\JsonStore();
    $fixtureStore->update(fn($state)=>view_limit_fixture($state));
}
if ($suite === 'help') {
    $releaseDirectory = "$runtime/verification-browser-releases-$run";
    mkdir($releaseDirectory, 0700, true);
    // An empty ZIP archive is a download fixture, never an executable client.
    file_put_contents($releaseDirectory.'/verification-portable.zip', base64_decode('UEsFBgAAAAAAAAAAAAAAAAAAAAAAAA=='));
    file_put_contents($releaseDirectory.'/manifest.json', json_encode([
        'windows/portable'=>['file'=>'verification-portable.zip','version'=>'0.0.0-test','sha512'=>hash_file('sha512',$releaseDirectory.'/verification-portable.zip')],
        'windows/setup'=>['file'=>'missing-setup.exe','version'=>'0.0.0-test'],
    ], JSON_THROW_ON_ERROR));
    putenv('CLIENT_RELEASE_DIR='.$releaseDirectory);
}
$store = new app\support\JsonStore();
if($suite==='order-receipt'){require __DIR__.'/order-settlement-receipt-fixture.php';$store->update('order_settlement_receipt_fixture');}
if($suite==='data-center-settlement'){require __DIR__.'/data-center-settlement-fixture.php';$store->update('data_center_settlement_fixture');}
if($suite==='issue-settlement'){require __DIR__.'/issue-settlement-fixture.php';$store->update('issue_settlement_fixture');}
if($suite==='settlement-review'){require __DIR__.'/settlement-review-fixture.php';$store->update('settlement_review_fixture');}
if($suite==='sidebar-settlement'){require __DIR__.'/sidebar-settlement-fixture.php';$store->update('sidebar_settlement_fixture');}
if($suite==='issue-deletion'){require __DIR__.'/issue-deletion-fixture.php';$store->update('issue_deletion_fixture');}
if($suite==='current-documents'){require __DIR__.'/current-document-fixture.php';$store->update('current_document_fixture');}
if($suite==='admin-opening-times'){
    require __DIR__.'/opening-times-fixture.php';
    $store->update(function($state){
        $state=opening_times_fixture($state);
        $hash=password_hash('ChangeOrg_12345',PASSWORD_BCRYPT);
        $state['adminCredentials'][hash('sha256','opening_org')]=['id'=>'org','login'=>'opening_org','displayName'=>'组织管理员','roles'=>['ADMIN'],'permissions'=>['ADMIN_ISSUES'],'status'=>'ENABLED','version'=>1,'revision'=>1,'passwordHash'=>$hash,'businessAccountId'=>'org'];
        $state['adminCredentials'][hash('sha256','admin@example.test')]=['id'=>'fixture-super','login'=>'admin@example.test','displayName'=>'总管理员','roles'=>['SUPER_ADMIN'],'permissions'=>[],'status'=>'ENABLED','version'=>1,'revision'=>1,'passwordHash'=>password_hash('ChangeAdmin_12345',PASSWORD_BCRYPT)];
        $state['accounts']['org']['login']='opening_org';$state['accounts']['org']['adminCredentialId']='org';$state['accounts']['org']['passwordHash']=$hash;
        $state['accounts']['child']['passwordHash']=password_hash('ChangeChild_12345',PASSWORD_BCRYPT);
        $today=date('Y-m-d');$yesterday=date('Y-m-d',strtotime('-1 day'));$tomorrow=date('Y-m-d',strtotime('+1 day'));$year=date('Y');
        foreach(['MACAU','HONGKONG'] as $market){
            $state['issueCatalog']['markets'][$market]['current']=$year.'802';
            $state['issueCatalog']['markets'][$market]['items']=[
                ['issueNumber'=>$year.'801','businessDate'=>$yesterday,'drawAt'=>$yesterday.' 23:30:00','openAt'=>$yesterday.' 17:30:00','status'=>'CLOSED','numbers'=>[1,2,3,4,5,6],'special'=>7],
                ['issueNumber'=>$year.'802','businessDate'=>$tomorrow,'drawAt'=>$tomorrow.' 23:30:00','openAt'=>$tomorrow.' 17:30:00','status'=>'CLOSED','numbers'=>[],'special'=>null]
            ];
            $state['lotteryManagement'][$market]['managedIssues']=[$year.'802'=>['accountOpening'=>true,'previousCurrent'=>$year.'801','revision'=>1]];
        }return $state;
    });
}
if($suite==='admin-lottery-sources'){
    $store->update(function($state){foreach(app\support\IssueCatalog::MARKETS as $market)$state['lotteryManagement'][$market]=['autoMode'=>true,'revision'=>0,'openTime'=>'17:30:00','drawTime'=>$state['issueCatalog']['markets'][$market]['drawTime'],'managedIssues'=>[]];return $state;});
}
if($suite==='admin-lottery-sync'){
    $syncProcess=proc_open([PHP_BINARY,__DIR__.'/lottery-sync-worker.php'],[0=>['file','NUL','r'],1=>['file',"$runtime/verification-browser-$run-worker.out.log",'a'],2=>['file',"$runtime/verification-browser-$run-worker.err.log",'a']],$syncPipes,dirname(__DIR__),null,['bypass_shell'=>true]);
    if(!is_resource($syncProcess))throw new RuntimeException('Could not launch isolated sync worker');
    register_shutdown_function(static function()use($syncProcess){proc_terminate($syncProcess);proc_close($syncProcess);});
}
if($suite==='admin-lottery-manual'){
    $store->update(function($state){
        for($i=200;$i<223;$i++)$state['issueCatalog']['markets']['MACAU']['items'][]=['issueNumber'=>'2026'.$i,'businessDate'=>'2026-10-01','drawAt'=>'2026-10-01 21:34:00','status'=>'CLOSED','numbers'=>[],'special'=>null];
        return $state;
    });
}
if ($suite === 'image-ocr') {
    $store->update(function($state){$state['identity']=app\support\AccountDirectory::primary($state);$state['identity']['permissions']=app\support\MembershipCatalog::FEATURES;return $state;});
}
if ($suite === 'admin-plans') {
    putenv('BILLING_DEMO_MODE=false');
    require __DIR__.'/admin-plans-browser-fixture.php';
    $store->update(fn($state)=>admin_plans_browser_fixture($state));
}
if ($suite === 'admin-members') {
    putenv('BILLING_DEMO_MODE=false');
    require __DIR__.'/admin-members-browser-fixture.php';
    $store->update(fn($state)=>admin_members_browser_fixture($state));
}
if ($suite === 'business-access') {
    putenv('BILLING_DEMO_MODE=true');
    require __DIR__.'/business-access-fixture.php';
    $store->update(fn($state)=>business_access_fixture($state));
}
if ($suite === 'membership-access') {
    putenv('BILLING_DEMO_MODE=true');
    putenv('DEMO_BILLING_PLANS=[{"code":"DEMO_30D","name":"隔离测试续费","priceCents":1000,"serviceDays":30,"enabled":true}]');
    require __DIR__.'/membership-access-fixture.php';
    $store->update(fn($state)=>membership_access_fixture($state));
}
if ($suite === 'membership-renewal') {
    putenv('BILLING_DEMO_MODE=false');
    require __DIR__.'/membership-renewal-fixture.php';
    $store->update(fn($state)=>membership_renewal_fixture($state));
}
if ($suite === 'invitation-orders') {
    putenv('DEMO_INVITE_LIMIT=25');
    require __DIR__.'/invitation-orders-fixture.php';
    $store->update(fn($state)=>invitation_orders_fixture($state));
}
if ($suite === 'issues') {
    require __DIR__.'/issues-fixture.php';
    $store->update(function($state){
        $state=issues_fixture($state);
        $state['salespersons'][]=['id'=>'issues-person','name'=>'开奖验收业务员','shortName'=>'验收'];
        foreach(['staff'=>['STAFF'],'admin'=>['BOSS','ADMIN'],'super'=>['SUPER_ADMIN']] as $key=>$roles){
            $account=array_merge(app\support\AccountDirectory::primary($state),['id'=>'issues-'.$key,'login'=>'issues-'.$key.'@example.test','roles'=>$roles,'permissions'=>[]]);
            app\support\AccountDirectory::save($state,$account);
            $state['sessions']['sha256:'.hash('sha256','issues-'.$key.'-session')]=['sessionId'=>'issues-'.$key,'accountId'=>$account['id'],'login'=>$account['login'],'identityVersion'=>1,'roles'=>$roles,'permissions'=>[],'createdAt'=>date(DATE_ATOM),'lastActiveAt'=>date(DATE_ATOM),'expiresAt'=>time()+3600];
        }
        return $state;
    });
}
if (in_array($suite, ['dashboard','dashboard-window','dashboard-access'], true)) {
    require __DIR__.'/data-center-fixture.php';
    $store->update(function($state)use($suite){
        $state=data_center_fixture($state);
        if($suite==='dashboard-access'){require_once __DIR__.'/dashboard-access-fixture.php';$state=dashboard_access_fixture($state);}
        if($suite==='dashboard-window'){
            $catalog=$state['issueCatalog']??app\support\IssueCatalog::seed();
            foreach(app\support\IssueCatalog::MARKETS as $marketCode){
                $current=$catalog['markets'][$marketCode]['current']??null;
                foreach($catalog['markets'][$marketCode]['items'] as &$item)if(($item['issueNumber']??null)===$current){
                    $item['displayAt']='2026-11-24T09:00:00+00:00';
                    $item['endsAt']='2026-11-24T10:02:00+00:00';
                }
                unset($item);
            }
            $state['issueCatalog']=$catalog;
        }
        return $state;
    });
}
if ($suite === 'accounts') { putenv('DEMO_INVITE_LIMIT=25'); putenv('DEMO_TRIAL_DAYS=7'); putenv('DEMO_TRIAL_MAX_PARENT_DEPTH=1'); }
if (in_array($suite, ['billing','shell'], true)) {
    putenv('BILLING_DEMO_MODE=true');
    putenv('DEMO_BILLING_PLANS=[{"code":"DEMO_30D","name":"演示月度套餐","priceCents":1000,"serviceDays":30,"enabled":true}]');
    $store->update(function(array $state):array {
        $parent=app\support\AccountDirectory::find($state,'demo-account');
        $parent['rewardRate']=20;
        app\support\AccountDirectory::save($state,$parent);
        return $state;
    });
}
if ($suite === 'shell') {
    $store->update(function(array $state):array {
        $template=app\support\AccountDirectory::find($state,'demo-account');
        for($i=1;$i<=15;$i++) {
            $row=array_merge($template,[
                'id'=>'shell-child-'.$i,'login'=>'shell-child-'.$i.'@example.test','displayName'=>'界面测试下级 '.$i,
                'parentId'=>$i===15?'shell-child-1':'demo-account','depth'=>$i===15?2:1,
                'status'=>$i===14?'DISABLED':'ACTIVE','membershipStatus'=>'TRIAL','rewardRate'=>0,
                'expiresAt'=>date(DATE_ATOM,time()+($i===13?-86400:604800)),
            ]);
            app\support\AccountDirectory::save($state,$row);
        }
        $state['walletBalances']['demo-account']=50000;
        return $state;
    });
}
if ($suite === 'exports') {
    require __DIR__.'/export-fixture.php';
    $store->update(fn($state)=>export_fixture());
    if($historyStatistics){require __DIR__.'/history-statistics-fixture.php';$store->update(fn($state)=>history_statistics_fixture());}
}
if($continuousIntake){require __DIR__.'/continuous-intake-browser-fixture.php';$store->update('continuous_intake_browser_fixture');}
if ($suite === 'orders') {
    $store->update(function(array $state):array {
        $account=array_merge(app\support\AccountDirectory::primary($state),['id'=>'order-limited','login'=>'order-limited@example.test','roles'=>['BOSS'],'permissions'=>[]]);
        app\support\AccountDirectory::save($state,$account);
        $state['sessions']['sha256:'.hash('sha256','order-test-limited-session')]=['sessionId'=>'limited-fixture','accountId'=>$account['id'],'login'=>$account['login'],'identityVersion'=>1,'roles'=>['BOSS'],'permissions'=>[],'createdAt'=>date(DATE_ATOM),'lastActiveAt'=>date(DATE_ATOM),'expiresAt'=>time()+3600];
        return $state;
    });
}
if ($suite === 'admin') {
    $store->update(function (array $state): array {
        $template = $state['members'][0];
        $state['members'] = [];
        for ($i = 0; $i < 23; $i++) {
            $state['members'][] = array_merge($template, [
                'id' => 'browser_member_' . $i,
                'login' => "member$i@example.test",
                'displayName' => '测试会员 ' . $i,
                'balance' => '0.00',
                'parentName' => '测试上级',
                'createdAt' => '2026-11-24 08:00:00',
            ]);
        }
        $state['adminAudit'] = [[
            'id' => 'browser_audit_platform', 'actor' => 'admin@example.test', 'action' => 'ACCOUNTING_GRANT_CREATED',
            'entityId' => 'browser-grant', 'createdAt' => '2026-11-24T08:00:00+08:00',
        ]];
        $state['adminMemberAudit'] = [[
            'id' => 'browser_audit_member', 'actor' => 'admin@example.test', 'action' => 'DISPLAY_NAME',
            'accountId' => 'browser_member_0', 'requestId' => 'browser_audit_request', 'createdAt' => '2026-11-24T09:00:00+08:00',
            'reason' => 'fixture-only-secret', 'before' => ['displayName' => '旧名'], 'after' => ['displayName' => '新名'],
        ]];
        $state['membershipCatalogAudit'] = [];
        for ($i = 1; $i <= 65; $i++) $state['membershipCatalogAudit'][] = [
            'id' => 'audit-page-'.str_pad((string)$i, 3, '0', STR_PAD_LEFT), 'actor' => 'audit-pages@example.test',
            'action' => 'PLAN_CREATED', 'planCode' => 'LOCAL_PAGE_'.str_pad((string)$i, 3, '0', STR_PAD_LEFT),
            'createdAt' => '2026-11-25T00:00:00+08:00', 'ipAddress' => '192.0.2.5',
        ];
        $state['salespersons'][] = ['id' => 'trace-person', 'account' => 'trace-person@example.test', 'name' => '追踪测试业务员', 'status' => 'ACTIVE'];
        $state['orders'] = [[
            'id' => 'trace-order-fixture', 'ownerId' => 'demo-account', 'salespersonId' => 'trace-person',
            'salespersonName' => '追踪测试业务员', 'lotteryCode' => 'MACAU', 'issueNumber' => '2026327',
            'playName' => '特码', 'totalAmount' => '12.50', 'status' => 'RECORDED',
            'sourceBatchId' => 'trace-source-fixture', 'quickTaskId' => 'trace-task-fixture',
            'rawText' => '澳门 特码 12 每注 12.5元', 'createdAt' => '2026-11-26 10:30:00',
            'items' => [['cents' => 1250, 'selection' => [12], 'amount' => '12.50']],
        ]];
        $state['quickTasks'] = [hash('sha256', 'demo-account:trace-task-fixture') => [
            'ownerId' => 'demo-account', 'taskId' => 'trace-task-fixture', 'status' => 'SUCCESS',
            'createdAt' => '2026-11-26T10:29:58+08:00', 'updatedAt' => '2026-11-26T10:30:00+08:00',
            'parseDurationSamplesMs' => [76],
            'history' => [['status' => 'PENDING', 'at' => '2026-11-26T10:29:58+08:00'], ['status' => 'SUCCESS', 'at' => '2026-11-26T10:30:00+08:00']],
        ]];
        return $state;
    });
}
echo 'Browser fixture: ' . basename(getenv('DFH_STATE_PATH')) . PHP_EOL;
$argv = $_SERVER['argv'] = [__FILE__, 'start'];
support\App::run();
