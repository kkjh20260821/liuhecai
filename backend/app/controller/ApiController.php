<?php
namespace app\controller;

use app\support\JsonStore;
use app\support\StoreFactory;
use app\support\IssueCatalog;
use app\support\PlayConfig;
use app\support\PlayRules;
use app\support\AuthService;
use app\support\AdminAuthService;
use app\support\AccountingAccess;
use app\support\FeedbackService;
use app\support\FeedbackException;
use app\support\OrderLedger;
use app\support\ZodiacConfig;

final class ApiController
{
    private JsonStore $store;
    private AuthService $auth;
    public function __construct() { $this->store = StoreFactory::create(); $this->auth=new AuthService($this->store); }

    public function health() { return $this->json(['status'=>'ok','service'=>'dafuhao-rebuild-api','storage'=>getenv('DB_DRIVER') ?: 'json']); }

    public function handle(\support\Request $request)
    {
        $path = parse_url($request->uri(), PHP_URL_PATH) ?: '/';
        $path = preg_replace('#^/api/?#', '/', $path);
        $method = strtoupper($request->method());
        try {
            if($path==='/domain-routing/probe'&&$method==='GET')return $this->json(\app\support\DomainRouting::probe($this->store->read(),(string)$request->host()));
            if($path==='/domain-routing/login-failure-redirect'&&$method==='GET'){
                $binding=\app\support\DomainRouting::binding($this->store->read(),(string)$request->host(),false);
                return $this->json(['redirectUrl'=>($binding['status']??null)==='ACTIVE'&&($binding['ownerEnabled']??false)?$binding['failureRedirectUrl']:null]);
            }
            $this->domainGuard($request,$path);
            if(preg_match('#^/admin/order-statistics/current-documents/(.*)$#D',$path,$documentsRoute)){
                return $this->json((new \app\support\CurrentDocumentStatistics($this->store))->handle((string)$request->cookie('dfh_admin'),$method,$documentsRoute[1],$request->get(),$method==='GET'?[]:$this->input($request),$request->header('idempotency-key')?:null),200,null,null,['Cache-Control'=>'no-store']);
            }
            if(preg_match('#^/admin/lottery/deletions(?:/(.*))?$#D',$path,$deletionRoute)){
                return $this->json((new \app\support\IssueDeletionService($this->store))->handle((string)$request->cookie('dfh_admin'),$method,$deletionRoute[1]??'',$request->get(),$method==='GET'?[]:$this->input($request),$request->header('idempotency-key')?:null),200,null,null,['Cache-Control'=>'no-store']);
            }
            if ($path === '/system/recording-status' && $method === 'GET') return $this->recordingStatus($request);
            if(in_array($path,['/diagnostics/client','/diagnostics/image-export'],true)){
                if($method!=='POST')return $this->json(null,405,'METHOD_NOT_ALLOWED','请求方法不支持');
                if($request->get())return $this->json(null,422,'VALIDATION','诊断上报不接受查询参数');
                $raw=(string)$request->rawBody();
                if(strlen($raw)>262144)return $this->json(null,413,'PAYLOAD_TOO_LARGE','诊断上报内容过大');
                $session=$this->requireSession($request);if(!$session)return $this->lastError;
                $input=json_decode($raw,true);
                if(!is_array($input)||array_diff(array_keys($input),['events']))throw new InvalidArgumentException('诊断上报请求无效');
                $owner=AuthService::account($session)['id'];
                $kind=$path==='/diagnostics/client'?'client':'image-export';
                return $this->json((new \app\support\ClientDiagnostics($this->store))->ingest($owner,$input,$kind));
            }
            if ($path === '/admin/data-center/current-issue/events' && $method === 'GET') return $this->adminIssueEvents($request);
            if(preg_match('#^/admin/lottery/issues/(20\d{5})/reviews(?:/(.*))?$#D',$path,$reviewRoute)){
                return $this->json((new \app\support\SettlementReviewService($this->store))->handle((string)$request->cookie('dfh_admin'),$method,$reviewRoute[1],$reviewRoute[2]??'',$this->input($request),$request->get()),200,null,null,['Cache-Control'=>'no-store']);
            }
            if(preg_match('#^/admin/lottery/(?:settlement-policy|operations(?:/[A-Za-z0-9_-]+)?|issues/20\d{5}/(?:settle-task|undo-task))$#D',$path)){
                $data=(new \app\support\IssueSettlementService($this->store))->handle((string)$request->cookie('dfh_admin'),$method,substr($path,strlen('/admin/lottery/')),
                    $method==='GET'?[]:$this->input($request),$request->get(),$request->header('idempotency-key')?:null);return $this->json($data,200,null,null,['Cache-Control'=>'no-store']);
            }
            if(str_starts_with($path,'/admin/lottery/opening-times/')){
                $data=(new \app\support\AdminOpeningTimeService($this->store))->handle((string)$request->cookie('dfh_admin'),$method,substr($path,strlen('/admin/lottery/opening-times/')),
                    $method==='GET'?[]:$this->input($request),$request->get(),(($request->securityClientIp??null)?:$request->getRemoteIp()));
                return $this->json($data,200,null,null,['Cache-Control'=>'no-store']);
            }
            if(preg_match('#^/admin/lottery/(?:current(?:/managed)?|issues(?:/status|/20\d{5}(?:/current)?)?|settings/(?:MACAU|HONG_KONG|HONGKONG)|next-opening)$#D',$path)){
                $data=(new \app\support\AdminLotteryService($this->store))->handle((string)$request->cookie('dfh_admin'),$method,substr($path,strlen('/admin/lottery/')),
                    $method==='GET'?[]:$this->input($request),$request->get(),(($request->securityClientIp??null)?:$request->getRemoteIp()));
                return $this->json($data,200,null,null,['Cache-Control'=>'no-store']);
            }
            if($path==='/admin/lottery/sources'||str_starts_with($path,'/admin/lottery/sources/')){
                $data=(new \app\support\AdminLotterySources($this->store))->handle((string)$request->cookie('dfh_admin'),$method,trim(substr($path,strlen('/admin/lottery/')),'/'),
                    $method==='GET'?[]:$this->input($request),$request->get(),(($request->securityClientIp??null)?:$request->getRemoteIp()));
                return $this->json($data,200,null,null,['Cache-Control'=>'no-store']);
            }
            if($path==='/admin/security-config'||str_starts_with($path,'/admin/security-config/')){
                $relative=trim(substr($path,strlen('/admin/security-config')),'/');
                $data=(new \app\support\SecurityService(new \app\support\SecurityStore()))->handle((string)$request->cookie('dfh_admin'),$method,$relative,
                    $method==='GET'?[]:$this->input($request),$request->get());
                return $this->json($data,200,null,null,['Cache-Control'=>'no-store']);
            }
            if($path==='/admin/regression-cases'||str_starts_with($path,'/admin/regression-cases/')){
                $relative=trim(substr($path,strlen('/admin/regression-cases')),'/');
                $data=(new \app\support\AdminRegressionService($this->store))->handle((string)$request->cookie('dfh_admin'),$method,$relative,
                    $method==='GET'?[]:$this->input($request),$request->get(),(($request->securityClientIp??null)?:$request->getRemoteIp()));
                return $this->json($data,200,null,null,['Cache-Control'=>'no-store']);
            }
            if($path==='/admin/wxauto-licenses'||str_starts_with($path,'/admin/wxauto-licenses/')){
                $data=(new \app\support\WxautoLicenseService($this->store))->admin((string)$request->cookie('dfh_admin'),$method,
                    trim(substr($path,strlen('/admin/wxauto-licenses')),'/'),$method==='GET'?[]:$this->input($request),$request->get());
                return $this->json($data,200,null,null,['Cache-Control'=>'no-store']);
            }
            if($path==='/admin/parser-rules'||str_starts_with($path,'/admin/parser-rules/')){
                $relative=trim(substr($path,strlen('/admin/parser-rules')),'/');
                $data=(new \app\support\AdminParserService($this->store))->handle((string)$request->cookie('dfh_admin'),$method,$relative,
                    $method==='GET'?[]:$this->input($request),$request->get(),(($request->securityClientIp??null)?:$request->getRemoteIp()));
                return $this->json($data,200,null,null,['Cache-Control'=>'no-store']);
            }
            if($path==='/admin/roles'||$path==='/admin/roles/domain-configuration'||preg_match('#^/admin/roles/admins(?:/[A-Za-z0-9_-]+(?:/(?:password|domain(?:/verify)?))?)?$#',$path))return $this->adminRoleRoute($request,$path,$method);
            if (\app\support\BusinessAccess::modules($path,$method)) {
                $session=$this->requireSession($request);if(!$session)return $this->lastError;
                \app\support\BusinessAccess::assertAllowed(AuthService::account($session),$path,$method);
            }
            if ($path === '/auth/access' && $method === 'POST') return $this->access($request);
            if ($path === '/auth/access/reset' && $method === 'POST') return $this->authResponse($this->auth->resetGate((string)$request->cookie('dfh_gate')));
            if ($path === '/auth/login' && $method === 'POST') return $this->login($request);
            if ($path === '/auth/remembered/login' && $method === 'POST') return $this->login($request,true);
            if ($path === '/auth/entry-code' && in_array($method,['GET','PUT'],true)) {
                if($request->get())return $this->json(null,422,'VALIDATION','入口设置不接受查询参数');
                $result=$this->auth->entryCode($this->token($request)??'', $method==='GET'?null:$this->input($request),($request->securityClientIp??null)?:$request->getRemoteIp());
                $result['headers']['Cache-Control']='no-store';
                return $this->authResponse($result);
            }
            if ($path === '/auth/password' && $method === 'PUT') return $this->authResponse($this->auth->changePassword($this->token($request)??'', $this->input($request), (($request->securityClientIp??null)?:$request->getRemoteIp())));
            if ($path === '/auth/me' && $method === 'GET') return $this->me($request);
            if ($path === '/client-downloads' || str_starts_with($path,'/client-downloads/')) {
                if (!$this->requireSession($request)) return $this->lastError;
                if ($method !== 'GET') return $this->json(null,405,'METHOD_NOT_ALLOWED','请求方法不支持');
                $releases=new \app\support\ClientReleaseService();
                if ($path === '/client-downloads/windows') {
                    $windows=$releases->windowsManifest();
                    return $windows ? $this->json($windows) : $this->json(null,503,'CLIENT_RELEASE_UNAVAILABLE','Windows 客户端发行文件尚未配置');
                }
                if ($path === '/client-downloads') return $this->json($releases->manifest());
                return $releases->download(substr($path,strlen('/client-downloads/')))
                    ?? $this->json(null,404,'CLIENT_RELEASE_UNAVAILABLE','该版本暂未提供下载');
            }
            if ($path === '/auth/logout' && $method === 'POST') return $this->logout($request);
            if ($path === '/salespersons/template/current') return $this->template($request,$method);
            if ($path === '/salespersons/manager-replenishment/current') return $this->managerConfig($request,$method);
            if ($path === '/salespersons') return $this->salespersons($request, $method);
            if (preg_match('#^/salespersons/([^/]+)$#',$path,$m)) return $this->salesperson($request,$method,$m[1]);
            if ($path === '/current-issue' && $method === 'GET') return $this->currentIssue($request);
            if ($path === '/current-issue/events' && $method === 'GET') return $this->currentIssueEvents($request);
            if (preg_match('#^/(admin/)?zodiac-configs/([^/]+)$#',$path,$m)) {
                $admin=($m[1]??'')!=='';
                $service=new \app\support\AdminZodiacService($this->store);$token=(string)$request->cookie('dfh_admin');
                if($admin)$current=$service->read($token,$m[2]);
                else {if(!$this->requireSession($request))return $this->lastError;$current=ZodiacConfig::read($this->businessStore($request)->read(),$m[2]);}
                if($request->get())throw new \InvalidArgumentException('生肖配置不接受查询参数');
                if($method==='GET')return $this->json($current);
                if($admin&&$method==='PUT')return $this->json($service->save($token,$m[2],$this->input($request),(($request->securityClientIp??null)?:$request->getRemoteIp())));
                return $this->json(null,405,'METHOD_NOT_ALLOWED','请通过管理员生肖配置修改');
            }
            if ($path === '/data-center/summary' && $method === 'GET') return $this->summary($request);
            if ($path === '/data-center/display-window' && $method === 'GET') return $this->displayWindow($request);
            if (in_array($path,['/data-center/snapshot','/data-center/play-bet-records','/data-center/play-details','/data-center/tema-numbers','/data-center/tema-bet-records'],true) && $method==='GET') {
                $session=$this->requireSession($request);if(!$session)return $this->lastError;
                $service=new \app\support\DataCenterService($this->businessStore($request));$owner=AuthService::account($session)['id'];
                $query=$request->get();
                if($path==='/data-center/tema-bet-records'){
                    $query['playCode']='TE_MA';
                    $query['selection']=(string)($query['number']??'');
                    $query['pageSize']=$query['pageSize']??'10';
                    unset($query['number']);
                }
                if($path==='/data-center/snapshot')return $this->json($service->snapshot($owner,$query));
                if($path==='/data-center/play-details')return $this->json($service->details($owner,$query));
                if($path==='/data-center/tema-numbers')return $this->json($service->temaNumbers($owner,$query));
                return $this->json($service->sources($owner,$query));
            }
            if ($path==='/data-center/tema-replenishment-records' || $path==='/data-center/tema-replenishment') {
                $session=$this->requireSession($request);if(!$session)return $this->lastError;
                $service=new \app\support\TemaReplenishmentService($this->businessStore($request));$owner=AuthService::account($session)['id'];
                if($path==='/data-center/tema-replenishment-records'&&$method==='GET'){
                    // The published client consumes this endpoint as a bare
                    // record array. Keep local storage metadata inside the
                    // service layer instead of exposing a local-only wrapper.
                    $records=$service->records($owner,$request->get());
                    return $this->json(array_values($records['items']??[]));
                }
                if($path==='/data-center/tema-replenishment'&&$method==='POST'){
                    $record=$service->submit($owner,$this->input($request));
                    $status=($record['replayed']??false)?200:201;
                    return $this->json($record,$status);
                }
                return $this->json(null,405,'METHOD_NOT_ALLOWED','请求方法不支持');
            }
            if ($path === '/bets/play-context' && $method === 'GET') return $this->playContext($request);
            if ($path === '/bets/tema/context' && $method === 'GET') return $this->temaContext($request);
            if ($path === '/bets/tema/periods' && $method === 'GET') {
                $session=$this->requireSession($request);if(!$session)return $this->lastError;
                return $this->json(\app\support\OrderHistory::periods($this->businessStore($request)->read(),AuthService::account($session)['id'],\app\support\OrderQuery::text($request->get(),'lotteryCode','MACAU')),200,null,null,['Cache-Control'=>'no-store']);
            }
            if ($path === '/bets/updates' && $method === 'GET') return $this->betUpdates($request);
            if ($path === '/bets/settlements') {
                if($method!=='GET')return $this->json(null,405,'METHOD_NOT_ALLOWED','侧栏结算仅支持读取');
                $session=$this->requireSession($request);if(!$session)return $this->lastError;
                return $this->json((new \app\support\SalesSettlementReadService($this->businessStore($request)))->listing(AuthService::account($session)['id'],$request->get()),200,null,null,['Cache-Control'=>'no-store']);
            }
            if ($path === '/bets/quick/conditions' && $method === 'GET') return $this->quickConditions($request);
            if ($path === '/bets/workbench-read/orders') {
                if ($method !== 'GET') return $this->json(null,405,'METHOD_NOT_ALLOWED','请求方法不支持');
                $session=$this->requireSession($request);if(!$session)return $this->lastError;
                $ownerId=AuthService::account($session)['id'];
                return $this->json((new \app\support\WorkbenchReadSnapshot($this->businessStore($request)))->orders($request->get(),$ownerId));
            }
            if ($path === '/bets/workbench-read/images') {
                if ($method !== 'GET') return $this->json(null,405,'METHOD_NOT_ALLOWED','请求方法不支持');
                if ($request->get()) return $this->json(null,422,'VALIDATION','图片工作台刷新不接受查询参数');
                $session=$this->requireSession($request);if(!$session)return $this->lastError;
                return $this->json((new \app\support\QuickImageCaseService($this->businessStore($request)))->stamp(AuthService::account($session)['id']));
            }
            if ($path === '/bets/quick/preview' && $method === 'POST') return $this->quickPreview($request);
            if ($path === '/bets/quick/trace' && $method === 'POST') return $this->orderReview($request,$method);
            if ($path === '/bets/tema/salesperson-report') {
                if ($method !== 'GET') return $this->json(null,405,'METHOD_NOT_ALLOWED','不支持的操作');
                $session=$this->requireSession($request);if(!$session)return $this->lastError;
                return $this->json((new \app\support\SalesReportService($this->businessStore($request)))->report(AuthService::account($session)['id'],$request->get()));
            }
            if ($path === '/bets/tema/image-export' && $method === 'GET') return $this->orderExport($request,false);
            if ($path === '/account/order-exports' && $method === 'POST') return $this->orderExport($request,true);
            if ($path === '/bets/tema/batch-delete' && $method === 'POST') return $this->orderAction($request,'delete-selected');
            if ($path === '/bets/tema/current' && $method === 'DELETE') return $this->orderAction($request,'delete-current');
            if(preg_match('#^/bets/tema/([A-Za-z0-9_-]{1,128})/(settlement-context|settlement-preview)$#D',$path,$m)){
                $session=$this->requireSession($request);if(!$session)return $this->lastError;
                if($request->get())throw new \InvalidArgumentException('订单结算试算不接受查询参数');
                $owner=AuthService::account($session)['id'];$service=new \app\support\ReferenceSettlementService($this->businessStore($request));
                if($m[2]==='settlement-context'&&$method==='GET')return $this->json($service->context($owner,$m[1]),200,null,null,['Cache-Control'=>'no-store']);
                if($m[2]==='settlement-preview'&&$method==='POST')return $this->json($service->preview($owner,$m[1],$this->input($request)),200,null,null,['Cache-Control'=>'no-store']);
                return $this->json(null,405,'METHOD_NOT_ALLOWED','请求方法不支持');
            }
            if (preg_match('#^/bets/tema/([A-Za-z0-9_-]+)/items/([A-Za-z0-9_-]+)$#',$path,$m) && $method==='DELETE') return $this->orderAction($request,'delete-item',$m[1],$m[2]);
            if (preg_match('#^/bets/tema/([A-Za-z0-9_-]+)$#',$path,$m) && $method==='DELETE') return $this->orderAction($request,'delete-one',$m[1]);
            if (preg_match('#^/bets/quick/([A-Za-z0-9_-]+)/insert-after$#',$path,$m) && $method==='POST') return $this->orderAction($request,'insert-after',$m[1]);
            if (preg_match('#^/bets/quick/text-review/([A-Za-z0-9_-]+)$#',$path,$m) && in_array($method,['GET','PUT'],true)) return $this->orderReview($request,$method,$m[1],'text-review');
            if (preg_match('#^/bets/tema/([A-Za-z0-9_-]+)/(items|reparse-source|reparse|save-modification)$#',$path,$m) && (($m[2]==='items' && $method==='GET') || ($m[2]!=='items' && $method==='PUT'))) return $this->orderReview($request,$method,$m[1],$m[2]);
            if ($path === '/bets/quick/tasks' && in_array($method,['GET','POST'],true)) return $this->quickTasks($request,$method);
            if (preg_match('#^/bets/quick/tasks/([A-Za-z0-9_-]+)$#',$path,$m) && $method==='GET') return $this->quickTasks($request,$method,$m[1]);
            if ($path === '/bets/quick/image-cases' || str_starts_with($path, '/bets/quick/image-cases/')) {
                $session=$this->requireSession($request);if(!$session)return $this->lastError;
                $ownerId=AuthService::account($session)['id'];
                $service=new \app\support\QuickImageCaseService($this->businessStore($request));
                if($path==='/bets/quick/image-cases'){
                    if($method==='GET')return $this->json($service->list($ownerId,$request->get()));
                    if($method==='POST'){
                        if($request->get())return $this->json(null,422,'VALIDATION','图片登记不接受查询参数');
                        return $this->json($service->create($ownerId,$this->input($request)),201);
                    }
                    return $this->json(null,405,'METHOD_NOT_ALLOWED','请求方法不支持');
                }
                if(preg_match('#^/bets/quick/image-cases/order/([A-Za-z0-9_-]{1,128})$#',$path,$m)){
                    if($method!=='GET')return $this->json(null,405,'METHOD_NOT_ALLOWED','请求方法不支持');
                    if($request->get())throw new \InvalidArgumentException('关联图片读取不接受查询参数');
                    return $this->json($service->forOrder($ownerId,$m[1]));
                }
                if(preg_match('#^/bets/quick/image-cases/([A-Za-z0-9_-]{1,128})/order$#',$path,$m)){
                    if($method!=='GET')return $this->json(null,405,'METHOD_NOT_ALLOWED','请求方法不支持');
                    if($request->get())throw new \InvalidArgumentException('关联单据读取不接受查询参数');
                    return $this->json($service->linkedOrder($ownerId,$m[1]));
                }
                if(preg_match('#^/bets/quick/image-cases/([A-Za-z0-9_-]{1,128})/image$#',$path,$m)){
                    if($method!=='GET')return $this->json(null,405,'METHOD_NOT_ALLOWED','请求方法不支持');
                    if($request->get())return $this->json(null,422,'VALIDATION','图片读取不接受查询参数');
                    $image=$service->image($ownerId,$m[1]);
                    return response($image['bytes'],200,['Content-Type'=>$image['contentType'],'Cache-Control'=>'private, no-store','X-Content-Type-Options'=>'nosniff',
                        'Content-Security-Policy'=>"default-src 'none'; sandbox",'Content-Disposition'=>'inline; filename="image"']);
                }
                if(preg_match('#^/bets/quick/image-cases/([A-Za-z0-9_-]{1,128})/recognize$#',$path,$m)){
                    if($method!=='POST')return $this->json(null,405,'METHOD_NOT_ALLOWED','请求方法不支持');
                    if($request->get())throw new \InvalidArgumentException('识别重试不接受查询参数');
                    if($paused=$this->rejectIfRecordingPaused())return $paused;
                    return $this->json($service->recognize($ownerId,$m[1]));
                }
                if(preg_match('#^/bets/quick/image-cases/([A-Za-z0-9_-]{1,128})/repair$#',$path,$m)){
                    if($method!=='POST')return $this->json(null,405,'METHOD_NOT_ALLOWED','请求方法不支持');
                    if($request->get())throw new \InvalidArgumentException('图片修复不接受查询参数');
                    if($paused=$this->rejectIfRecordingPaused())return $paused;
                    return $this->json($service->repair($ownerId,$m[1],$this->input($request)));
                }
                if(preg_match('#^/bets/quick/image-cases/([A-Za-z0-9_-]{1,128})$#',$path,$m)){
                    if($method==='GET'){
                        if($request->get())return $this->json(null,422,'VALIDATION','图片详情不接受查询参数');
                        return $this->json($service->detail($ownerId,$m[1]));
                    }
                    return $this->json(null,405,'METHOD_NOT_ALLOWED','请求方法不支持');
                }
                return $this->json(null,503,'IMAGE_EVIDENCE_UNAVAILABLE','微信递交或该图片操作尚未接入');
            }
            if (preg_match('#^/bets/manual/submissions/([^/]+)$#', $path, $m) && $method === 'GET') return $this->submission($request, $m[1]);
            if (in_array($path, ['/bets/manual/combination','/bets/manual','/bets/tema'], true) && $method === 'POST') return $this->bet($request, $path);
            if (in_array($path, ['/bets','/bets/tema'], true) && $method === 'GET') return $this->orders($request);
            if (in_array($path,['/issues','/issues/status'],true) && $method === 'GET') return $this->issues($request,$path==='/issues/status');
            if (preg_match('#^/issue-settings/([^/]+)$#', $path, $m) && in_array($method,['GET','PUT','PATCH'],true)) return $this->issueSettings($request, $m[1]);
            if (preg_match('#^/(admin/)?feedback(?:/(.*))?$#', $path, $m)) return $this->feedbackRoute($request,$method,($m[1]??'')!=='',$m[2]??'');
            if (preg_match('#^/(announcements|admin/announcement-inbox|admin/announcements)(?:/(.*))?$#',$path,$m)) return $this->announcementRoute($request,$method,$m[1],$m[2]??'');
            if ($path === '/account/membership' && $method === 'GET') return $this->membership($request);
            if ($path === '/account/payments' && $method === 'GET') {
                $session=$this->requireSession($request);if(!$session)return $this->lastError;
                return $this->json((new \app\support\BillingService($this->store))->subscriptionOrders(AuthService::account($session)['id']));
            }
            if ($path === '/account/subscriptions' && $method === 'POST') return $this->subscriptionPurchase($request);
            if ($path === '/account/wallet/demo-credit' && $method === 'POST') return $this->walletDemoCredit($request);
            if ($path === '/account/devices' && $method === 'GET') return $this->devices($request);
            if (preg_match('#^/account/devices/([^/]+)$#', $path, $m) && $method === 'DELETE') return $this->removeDevice($request, $m[1]);
            if ($path === '/wechat/groups' && in_array($method,['GET','PUT'],true)) return $this->wechatInbox($request, $method==='GET'?'groups':'save-group');
            if ($path === '/wechat/groups/discover' && $method === 'POST') return $this->wechatInbox($request, 'discover');
            if ($path === '/wechat/ingest' && $method === 'POST') return $this->wechatInbox($request, 'ingest');
            if ($path === '/wechat/inbox' && $method === 'GET') return $this->wechatInbox($request, 'listing');
            if ($path === '/wechat/bindings' && in_array($method, ['GET','PUT'], true)) return $this->wechatInbox($request, $method === 'GET' ? 'bindings' : 'save-binding');
            if ($path === '/wechat/binds' && in_array($method, ['GET','POST'], true)) return $this->wechatInbox($request, $method === 'GET' ? 'bindings' : 'save-binding');
            if (preg_match('#^/wechat/binds/([a-f0-9]{64})$#D', $path, $m) && $method === 'DELETE') return $this->wechatInbox($request, 'delete-binding', $m[1]);
            if (preg_match('#^/wechat/inbox/([a-f0-9]{64})$#D', $path, $m) && $method === 'GET') return $this->wechatInbox($request, 'detail', $m[1]);
            if (preg_match('#^/wechat/inbox/([a-f0-9]{64})/(preview|approve|confirm|ignore|recall)$#D', $path, $m) && $method === 'POST') return $this->wechatInbox($request, $m[2] === 'confirm' ? 'approve' : $m[2], $m[1]);
            if ($path === '/wechat-pairing/sessions' && $method === 'POST') return $this->pairingCreate($request);
            if (preg_match('#^/wechat-pairing/sessions/([^/]+)/(details|approve|consume)$#', $path, $m) && $method === 'POST') return $this->pairingAction($request, $m[1], $m[2]);
            if ($path === '/wechat/wxauto-license' && $method === 'POST') return $this->wxautoLicense($request);
            if (preg_match('#^/invites(?:/(.*))?$#',$path,$m)) return $this->inviteRoute($request,$method,$m[1]??'');
            if($path==='/admin/invites'||str_starts_with($path,'/admin/invites/'))return $this->adminInviteRoute($request,$path,$method);
            if ($path==='/admin/accounts') return $this->adminAccounts($request,$method);
            if (preg_match('#^/admin/accounts/([A-Za-z0-9_-]+)/status$#',$path,$m)) return $this->adminAccounts($request,$method,$m[1]);
            if ($path === '/rewards' && $method === 'GET') return $this->rewards($request);
            if ($path === '/rewards/invitations' && $method === 'POST') return $this->invite($request);
            if ($path === '/admin/auth/login' && $method === 'POST') return $this->adminLogin($request);
            if ($path === '/admin/auth/password') {
                if ($method !== 'PUT') return $this->json(null,405,'METHOD_NOT_ALLOWED','请求方法不支持');
                if ($request->get()) return $this->json(null,422,'VALIDATION','修改密码不接受查询参数');
                $data = (new AdminAuthService($this->store))->changePassword((string)$request->cookie('dfh_admin'),$this->input($request),(($request->securityClientIp??null)?:$request->getRemoteIp()));
                return $this->json($data,200,null,null,['Set-Cookie'=>AuthService::cookie('dfh_admin','',0),'Cache-Control'=>'no-store']);
            }
            if ($path === '/admin/plans' || preg_match('#^/admin/plans/([^/]+)$#',$path)) return $this->adminPlanRoute($request,$path,$method);
            if ($path === '/admin/auth/me' || $path === '/admin/members' || $path === '/admin/relations' || $path === '/admin/members/extend-all-expiry'
                || $path==='/admin/members/create'
            || preg_match('#^/admin/members/([A-Za-z0-9_-]+)/(display-name|status|force-logout|unlock|password|entry-code|extend-expiry|membership|membership-options|account-wallet/(?:recharge|debit))$#',$path)) return $this->adminMemberRoute($request,$path,$method);
            if ($path === '/admin/session' && $method === 'GET') return $this->adminSession($request);
            if ($path === '/accounting-access/public/login' && $method === 'POST') return $this->accountingLogin($request);
            if ($path === '/accounting-access/public/session' && $method === 'GET') return $this->accountingSession($request);
            if ($path === '/admin/dashboard' && $method === 'GET') return $this->adminDashboard($request);
            if (in_array($path, ['/admin/audit', '/admin/audit-logs'], true) && $method === 'GET') return $this->adminAudit($request);
            if ($path === '/admin/data-management/status' && $method === 'GET') return $this->adminRuntimeStatus($request);
            if ($path === '/admin/data-center/owners') return $this->adminOrderTraceOwners($request, $method);
            if ($path === '/admin/order-statistics/trace/salespeople') return $this->adminOrderTraceSalespeople($request, $method);
            if ($path === '/admin/order-statistics/trace/search') return $this->adminOrderTraceSearch($request, $method);
            if (preg_match('#^/admin/order-statistics/trace/([A-Za-z0-9_-]{1,128})$#', $path, $m)) return $this->adminOrderTraceDetail($request, $method, $m[1]);
            if ($path === '/admin/order-statistics/local-task-activity') return $this->adminDailyTaskActivity($request, $method);
            if ($path === '/admin/order-statistics' && $method === 'GET') return $this->adminOrderStatistics($request);
            if ($path === '/admin/issues' && $method === 'GET') return $this->adminIssueOverview($request);
            if ($path === '/admin/module-snapshot' && $method === 'GET') return $this->adminModuleSnapshot($request);
            if ($path === '/admin/finance-members' && $method === 'GET') return $this->adminMembers($request);
            if ($path === '/admin/payments' && $method === 'GET') return $this->adminPayments($request);
            if (preg_match('#^/admin/members/([^/]+)/wallet/(recharge|debit)$#',$path,$m) && $method === 'POST') return $this->walletMutation($request,$m[1],$m[2]);
            if ($path === '/accounting-access/public/dashboard' && $method === 'GET') return $this->adminDashboard($request);
            if ($path === '/accounting-access/public/members' && $method === 'GET') return $this->adminMembers($request);
            if ($path === '/accounting-access/public/payments' && $method === 'GET') return $this->adminPayments($request);
            if ($path === '/admin/accounting-access' && in_array($method,['GET','POST'],true)) return $this->accountingGrants($request,$method);
            if (preg_match('#^/admin/accounting-access/([^/]+)$#',$path,$m) && $method === 'DELETE') return $this->revokeAccountingGrant($request,$m[1]);
            if ($path === '/admin/auth/logout' && $method === 'POST') return $this->adminLogout($request);
            if ($path === '/accounting-access/public/logout' && $method === 'POST') return $this->accountingLogout($request);
            return $this->json(null, 404, 'NOT_FOUND', '接口不存在');
        } catch (\app\support\AccountException $e) {
            return $this->json(null,$e->getCode(),$e->errorCode,$e->getMessage());
        } catch (\app\support\AnnouncementException $e) {
            return $this->json(null,$e->getCode(),$e->errorCode,$e->getMessage());
        } catch (\app\support\QuickParseException $e) {
            return $this->json(null,$e->getCode(),$e->errorCode,$e->getMessage());
        } catch (FeedbackException $e) {
            return $this->json(null,$e->getCode(),$e->errorCode,$e->getMessage());
        } catch (\app\support\PairingException $e) {
            return $this->json(null,$e->getCode(),$e->errorCode,$e->getMessage());
        } catch (\app\support\BillingException $e) {
            return $this->json(null,$e->httpStatus,$e->errorCode,$e->getMessage());
        } catch (\DomainException $e) {
            return $this->json(null,$e->getCode()?:409,str_starts_with($path,'/admin/accounting-access')?'ACCOUNTING_GRANT_REJECTED':'LEDGER_REJECTED',$e->getMessage());
        } catch (\InvalidArgumentException $e) {
            return $this->json(null,422,'VALIDATION',$e->getMessage());
        } catch (\Throwable $e) {
            return $this->json(null, 500, 'INTERNAL_ERROR', getenv('APP_DEBUG') === 'true' ? $e->getMessage() : '服务暂时不可用');
        }
    }

    private function businessStore($request): JsonStore
    {
        $session=$this->session($request);
        if(!$session)throw new \app\support\AccountException('AUTH_REQUIRED','请先登录',401);
        return new \app\support\AccountStore($this->store,AuthService::account($session)['id']);
    }
    private function authResponse(array $result)
    {
        return $this->json($result['data']??null,$result['status'],$result['code']??null,$result['message']??null,$result['headers']??[]);
    }
    private function access($request)
    {
        $data=$this->input($request);
        $code=$data['accessCode']??$data['code']??'';
        $result=$this->auth->access(is_string($code)||is_int($code)?(string)$code:'',($request->securityClientIp??null)?:$request->getRemoteIp(),(string)$request->host());
        $result['headers']['Cache-Control']='no-store';
        return $this->authResponse($result);
    }
    private function login($request,bool $remembered=false)
    {
        return $this->authResponse($this->auth->login($this->input($request),(string)$request->cookie('dfh_gate'),
            (string)$request->cookie('dfh_remember'),(($request->securityClientIp??null)?:$request->getRemoteIp()),(string)$request->header('user-agent'),$remembered));
    }
    private function me($request)
    {
        $session=$this->session($request);
        // Match the source endpoint: the authenticated account is the data payload itself.
        return $session?$this->json(AuthService::account($session)):$this->json(null,401,'AUTH_REQUIRED','请先登录');
    }
    private function logout($request)
    {
        return $this->authResponse($this->auth->logout($this->token($request)??'',(string)$request->cookie('dfh_remember'),$request->get('forget')==='true'));
    }
    private function requireSession($request): ?array { $session=$this->session($request); if (!$session) { $this->lastError=$this->json(null,401,'AUTH_REQUIRED','请先登录'); return null; } return $session; }
    private mixed $lastError = null;

    private function validatePerson(array $data): array
    {
        $name=trim((string)($data['name']??''));
        if($name===''||mb_strlen($name)>64)throw new \InvalidArgumentException('姓名须为 1 至 64 字');
        $type=$data['accountType']??'NORMAL';
        if(!in_array($type,['NORMAL','ADMIN_REPLENISHMENT'],true))throw new \InvalidArgumentException('业务员类型无效');
        $row=['name'=>$name,'shortName'=>mb_substr($name,0,2),'accountType'=>$type,'shareRate'=>$type==='NORMAL'?PlayConfig::decimal($data['shareRate']??null,3,100,true,'占成'):null];
        foreach(['wechatName'=>128,'wechatId'=>128,'remark'=>500] as $key=>$max){$row[$key]=trim((string)($data[$key]??''));if(mb_strlen($row[$key])>$max)throw new \InvalidArgumentException('资料字段过长');}
        $gid=trim((string)($data['wechatGroupId']??''));
        if($gid!==''&&!preg_match('/^[A-Za-z0-9_.@-]{3,64}@chatroom$/D',$gid))throw new \InvalidArgumentException('微信群 ID 格式无效（须以 @chatroom 结尾）');
        $row['wechatGroupId']=$gid;
        foreach(['rebateEnabled','recordSelfMessage'] as $key){if(isset($data[$key])&&!is_bool($data[$key]))throw new \InvalidArgumentException('开关字段无效');$row[$key]=$data[$key]??true;}
        $row['rules']=PlayConfig::rules($data['rules']??[]);
        $row['playConfigs']=isset($data['playConfigs'])?PlayConfig::normalize($data['playConfigs']):PlayConfig::rows($data);
        return $row;
    }

    private function personResponse(array $person): array
    {
        $profile=PlayConfig::profile($person);unset($profile['configs'],$profile['playConfigs'],$profile['rules']);
        return array_merge($profile,['profile'=>$profile,'rules'=>$person['rules']??[],'playConfigs'=>PlayConfig::rows($person)]);
    }

    private function template($request,string $method)
    {
        if(!$this->requireSession($request))return $this->lastError;
        if($method==='GET')return $this->json($this->businessStore($request)->read()['playTemplate']??[]);
        if($method==='DELETE'){$this->businessStore($request)->update(function(array $s){$s['playTemplate']=[];return $s;});return $this->json(['cleared'=>true]);}
        return $this->json(null,405,'METHOD_NOT_ALLOWED','不支持的操作');
    }

    private function managerConfig($request,string $method)
    {
        if(!$this->requireSession($request))return $this->lastError;
        if($method==='GET'){foreach($this->businessStore($request)->read()['salespersons'] as $p)if($p['id']==='manager')return $this->json($this->personResponse($p));}
        if($method==='PUT'){
            $data=$this->input($request);$config=PlayConfig::normalize($data['playConfigs']??[]);
            foreach(['wechatName','wechatId'] as $key)if(mb_strlen((string)($data[$key]??''))>128)throw new \InvalidArgumentException('微信字段过长');
            $row=null;
            $this->businessStore($request)->update(function(array $s)use($data,$config,&$row){foreach($s['salespersons'] as &$p)if($p['id']==='manager'){
                $p['wechatName']=trim($data['wechatName']??'');$p['wechatId']=trim($data['wechatId']??'');$p['playConfigs']=$config;
                $p['version']=($p['version']??1)+1;$p['updatedAt']=sprintf('%.6F',microtime(true));$row=$p;break;
            }return $s;});
            if($row)return $this->json($this->personResponse($row));
        }
        return $this->json(null,404,'NOT_FOUND','管理员配置不存在');
    }

    private function playContext($request)
    {
        if(!$this->requireSession($request))return $this->lastError;
        $id=(string)$request->get('salespersonId','manager');
        foreach($this->businessStore($request)->read()['salespersons'] as $p)if((string)$p['id']===$id&&($p['status']??'ACTIVE')!=='DELETED')return $this->json(PlayConfig::context($p,(string)$request->get('playCode','TE_MA')));
        return $this->json(null,404,'NOT_FOUND','业务员不存在');
    }

    private function temaContext($request)
    {
        if(array_diff(array_keys($request->get()),['salespersonId']))return $this->json(null,422,'VALIDATION','特码配置只接受 salespersonId 参数');
        $session=$this->requireSession($request);if(!$session)return $this->lastError;
        $id=(string)$request->get('salespersonId','manager');
        foreach($this->businessStore($request)->read()['salespersons'] as $person){
            if((string)$person['id']!==$id||($person['status']??'ACTIVE')==='DELETED')continue;
            $context=PlayConfig::context($person,'TE_MA');
            return $this->json(['allowed'=>$context['allowed'],'odds'=>$context['oddsA'],'rebateRate'=>$context['rebateRate'],'shareRate'=>$context['shareRate']]);
        }
        return $this->json(null,404,'NOT_FOUND','业务员不存在');
    }

    private function quickConditions($request)
    {
        if(!$this->requireSession($request))return $this->lastError;
        $state=$this->businessStore($request)->read();
        $issue=IssueCatalog::current($state,\app\support\QuickParser::market($request->get('lotteryCode','MACAU')));
        return $this->json(\app\support\ParserRuleRuntime::conditions($state,(int)substr($issue['issueNumber'],0,4)));
    }
    private function salespersons($request, string $method)
    {
        if (!$this->requireSession($request)) return $this->lastError;
        if ($method === 'GET') { $items=array_values(array_filter($this->businessStore($request)->read()['salespersons'],fn($p)=>(string)$p['id']!=='manager'&&($p['status']??'ACTIVE')!=='DELETED'));$keyword=trim((string)$request->get('keyword',''));if($keyword!=='')$items=array_values(array_filter($items,fn($p)=>str_contains($p['name'],$keyword)));return $this->json(array_values(array_map(fn($p)=>$this->personResponse($p),$items))); }
        if ($method === 'POST') {
            $row=$this->validatePerson($this->input($request));$row['id']='sp_'.bin2hex(random_bytes(5));$row['kind']='SALESPERSON';$row['status']='ACTIVE';$row['version']=1;$row['updatedAt']=sprintf('%.6F',microtime(true));
            $this->businessStore($request)->update(function(array $s)use($row){$s['salespersons'][]=$row;$s['playTemplate']=$row['playConfigs'];return $s;});return $this->json($this->personResponse($row),201);
        }
        return $this->json(null,405,'METHOD_NOT_ALLOWED','不支持的操作');
    }
    private function salesperson($request,string $method,string $id)
    {
        if(!$this->requireSession($request))return $this->lastError;
        if($method==='GET') {
            foreach($this->businessStore($request)->read()['salespersons'] as $person)if((string)$person['id']===$id&&($person['status']??'ACTIVE')!=='DELETED')return $this->json($this->personResponse($person));
            return $this->json(null,404,'NOT_FOUND','业务员不存在');
        }
        if($method==='DELETE') {
            if($id==='manager')return $this->json(null,422,'VALIDATION','管理员补货资料不能删除');
            $deleted=false;
            $this->businessStore($request)->update(function(array $state)use($id,&$deleted){foreach($state['salespersons'] as &$person)if((string)$person['id']===$id&&($person['status']??'ACTIVE')!=='DELETED'){$person['status']='DELETED';$person['deletedAt']=date(DATE_ATOM);$person['version']=($person['version']??1)+1;$person['updatedAt']=sprintf('%.6F',microtime(true));$deleted=true;break;}return $state;});
            return $deleted?$this->json(['deleted'=>true,'id'=>$id]):$this->json(null,404,'NOT_FOUND','业务员不存在');
        }
        if($method!=='PUT')return $this->json(null,405,'METHOD_NOT_ALLOWED','不支持的操作');
        $data=$this->input($request);$validated=$this->validatePerson($data);
        $row=null;$conflict=false;
        $this->businessStore($request)->update(function(array $state)use($id,$data,$validated,&$row,&$conflict){
            foreach($state['salespersons'] as &$person)if((string)$person['id']===$id&&($person['status']??'ACTIVE')!=='DELETED'){
                $same=isset($data['expectedUpdatedAt'])?(string)$data['expectedUpdatedAt']===PlayConfig::profile($person)['updatedAt']:(int)($data['version']??0)===(int)($person['version']??1);
                if(!$same){$conflict=true;break;}
                $person=array_merge($person,$validated);$person['version']=($person['version']??1)+1;$person['updatedAt']=sprintf('%.6F',microtime(true));$row=$person;$state['playTemplate']=$person['playConfigs'];break;
            }
            return $state;
        });
        if($conflict)return $this->json(null,409,'VERSION_CONFLICT','资料已修改，请重新加载');
        return $row?$this->json($this->personResponse($row)):$this->json(null,404,'NOT_FOUND','业务员不存在');
    }
    private function currentIssue($request)
    {
        if(!$this->requireSession($request))return $this->lastError;
        // The published client uses `lottery=macau|hongkong`; the local Vue
        // client historically used `lotteryCode`. Accept both spellings.
        $lottery=(string)$request->get('lotteryCode','');
        if($lottery===''){
            $legacy=strtolower((string)$request->get('lottery','macau'));
            $lottery=$legacy==='hongkong'?'HONGKONG':'MACAU';
        }
        return $this->json(IssueCatalog::context($this->businessStore($request)->read(),$lottery));
    }
    private function currentIssueEvents($request)
    {
        if($request->get())return $this->json(null,422,'VALIDATION','开奖事件流不接受查询参数');
        $session=$this->requireSession($request);if(!$session)return $this->lastError;
        $owner=AuthService::account($session)['id'];$store=$this->businessStore($request);$token=$this->token($request)??'';
        $revision=function()use($store):string{
            $state=$store->read();
            return hash('sha256',json_encode(array_map(fn($market)=>IssueCatalog::context($state,$market),IssueCatalog::MARKETS),JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
        };
        $authorized=function()use($token,$owner):bool{$row=$this->auth->session($token);return $row&&AuthService::account($row)['id']===$owner;};
        if(str_contains(strtolower((string)$request->header('accept')),'text/event-stream'))return \app\support\OpaqueRevisionStream::open($request->connection,$revision,$authorized,'draw-changed');
        return $this->json(['revision'=>$revision()]);
    }
    private function adminIssueEvents($request)
    {
        if($request->get())return $this->json(null,422,'VALIDATION','后台开奖事件流不接受查询参数');
        $store=$this->adminReadStore($request,'ADMIN_DATA_CENTER');
        $token=(string)$request->cookie('dfh_admin');
        $revision=function()use($store):string{
            $state=$store->read();
            return hash('sha256',json_encode(array_map(fn($market)=>IssueCatalog::context($state,$market),IssueCatalog::MARKETS),JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
        };
        $authorized=function()use($token):bool{
            $row=AdminAuthService::session($this->store->read(),$token);
            return $row&&($row['expiresAt']??0)>time()&&(
                in_array('SUPER_ADMIN',$row['roles']??[],true)||
                in_array('ADMIN_DATA_CENTER',$row['permissions']??[],true)
            );
        };
        if(str_contains(strtolower((string)$request->header('accept')),'text/event-stream'))return \app\support\OpaqueRevisionStream::open($request->connection,$revision,$authorized,'draw-changed');
        return $this->json(['revision'=>$revision()]);
    }
    private function betUpdates($request)
    {
        if($request->get())return $this->json(null,422,'VALIDATION','订单事件流不接受查询参数');
        $session=$this->requireSession($request);if(!$session)return $this->lastError;
        $owner=AuthService::account($session)['id'];$store=$this->businessStore($request);$token=$this->token($request)??'';
        $revision=function()use($store):string{
            $state=$store->read();
            return hash('sha256',json_encode([$state['orders']??[],$state['quickTasks']??[],$state['quickImageCases']??[],$state['salespersons']??[]],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
        };
        $authorized=function()use($token,$owner):bool{$row=$this->auth->session($token);return $row&&AuthService::account($row)['id']===$owner;};
        if(str_contains(strtolower((string)$request->header('accept')),'text/event-stream'))return \app\support\OpaqueRevisionStream::open($request->connection,$revision,$authorized,'settlement-changed');
        return $this->json(['revision'=>$revision()]);
    }
    private function summary($request)
    {
        $session=$this->requireSession($request);if(!$session)return $this->lastError;
        $query=$request->get();
        if(array_key_exists('allSalespeople',$query)){
            // Reuse current-issue, account and entitlement validation and exact
            // cents from the canonical read model. Source gross is after-share;
            // recorded stake cannot stand in for that unverified value.
            $query['playCode']='TEMA';
            $snapshot=(new \app\support\DataCenterService($this->businessStore($request)))->snapshot(AuthService::account($session)['id'],$query);
            $groups=array_map(static function(array $group): array {
                $group['localReplenishmentAmount']=$group['replenishmentAmount'];
                $group['replenishmentAmount']=null;
                return $group;
            },$snapshot['groups']);
            return $this->json($groups);
        }
        $person=(string)($query['salespersonId']??'');
        $s=$this->businessStore($request)->read();$amounts=[];$counts=[];$total=0;$groupTotals=[];$selections=[];
        $current=IssueCatalog::current($s,$request->get('lotteryCode','MACAU'))['issueNumber'];
        foreach(OrderLedger::visible($s,AuthService::account($session)['id']) as $o){
            if(($o['lotteryCode']??'MACAU')!==$request->get('lotteryCode','MACAU')||$o['issueNumber']!==$current)continue;
            if($person!==''&&$o['salespersonId']!==$person)continue;
            $rule=\app\support\PlayRules::definitions()[$o['playName']]??null;
            if(!$rule)continue;
            $group=$rule['single']?'不中':($rule['size']===1?$o['playName']:($rule['kind']==='号码'?'连码':($rule['kind']==='生肖'?'生肖连':'尾数连')));
            $groupTotals[$group]=($groupTotals[$group]??0)+(float)$o['totalAmount'];
            if($request->get('playCode')&&!in_array($request->get('playCode'),[$o['playName'],$group],true))continue;
            $total+=(float)$o['totalAmount'];
            foreach(($o['items']??[]) as $item){
                $label=implode(',',$item['selection']??[]);$key=$o['playName'].':'.$label;
                if(!isset($selections[$key]))$selections[$key]=['key'=>$key,'playName'=>$o['playName'],'label'=>$label,'amount'=>0,'count'=>0];
                $selections[$key]['amount']+=(float)$item['amount'];$selections[$key]['count']++;
                if(!isset($item['number']))continue;
                $number=$item['number'];$amounts[$number]=($amounts[$number]??0)+(float)$item['amount'];$counts[$number]=($counts[$number]??0)+1;
            }
        }
        return $this->json(['amounts'=>$amounts,'counts'=>$counts,'totalAmount'=>number_format($total,2,'.',''),'groupTotals'=>$groupTotals,'selections'=>array_values($selections)]);
    }
    /**
     * The source client has a display-window read. Our issue catalog currently
     * does not carry a verified window, so return an explicit unknown instead
     * of deriving one from drawAt or the wall clock.
     */
    private function displayWindow($request)
    {
        $session=$this->requireSession($request);if(!$session)return $this->lastError;
        $lottery=\app\support\QuickParser::market($request->get('lotteryCode','MACAU'));
        $state=$this->businessStore($request)->read();
        $current=IssueCatalog::current($state,$lottery);
        $displayAt=$current['displayAt']??null;$endsAt=$current['endsAt']??null;
        $parseWindow=static function($value): ?\DateTimeImmutable {
            if(!is_string($value)||!preg_match('/^(\d{4})-(\d{2})-(\d{2})[ T]([01]\d|2[0-3]):([0-5]\d):([0-5]\d)(?:\.\d{1,7})?(Z|[+-](?:0\d|1[0-4]):[0-5]\d)?$/D',$value,$parts))return null;
            if(!checkdate((int)$parts[2],(int)$parts[3],(int)$parts[1]))return null;
            $zone=$parts[7]??'';if($zone!==''&&$zone!=='Z'&&(int)substr($zone,1,2)===14&&(int)substr($zone,4,2)!==0)return null;
            try{$time=new \DateTimeImmutable($value,new \DateTimeZone('Asia/Shanghai'));$errors=\DateTimeImmutable::getLastErrors();if($errors&&($errors['warning_count']||$errors['error_count']))return null;return $time;}
            catch(\Throwable){return null;}
        };
        $start=$parseWindow($displayAt);$end=$parseWindow($endsAt);
        if(!$start||!$end||$end<=$start){$displayAt=null;$endsAt=null;}
        return $this->json([
            'lotteryCode'=>$lottery,
            'issueNumber'=>$current['issueNumber'],
            'issueStatus'=>$current['status'],
            'available'=>$displayAt!==null,
            'displayAt'=>$displayAt,
            'endsAt'=>$endsAt,
            'source'=>'LOCAL_ISSUE_CATALOG',
            'message'=>$displayAt===null?'本地期次目录未提供已核实的展示窗口，保持未知。':null,
        ]);
    }
    private function bet($request, string $path)
    {
        $session=$this->requireSession($request);if (!$session) return $this->lastError;
        if($paused=$this->rejectIfRecordingPaused())return $paused;
        $owner=AuthService::account($session)['id'];
        $data=$this->input($request);
        if($path==='/bets/tema')$data['playCode']='TE_MA';
        $requestId=(string)($data['requestId']??'');
        if (!preg_match('/^[A-Za-z0-9_-]{8,100}$/D',$requestId)) return $this->json(null,422,'VALIDATION','请求 ID 格式错误');
        try { $built=\app\support\PlayRules::build($data,$path==='/bets/manual/combination'); }
        catch (\InvalidArgumentException $e) { return $this->json(null,422,'VALIDATION',$e->getMessage()); }
        $hash=hash('sha256',$path.json_encode($data,JSON_UNESCAPED_UNICODE));
        $receiptKey=hash('sha256',$owner.':'.$requestId);
        $status=201;$response=null;$conflict=false;$invalid=false;$issueError=null;$disallowed=false;
        $this->businessStore($request)->update(function(array $s)use($owner,$receiptKey,$data,$built,$requestId,$hash,&$status,&$response,&$conflict,&$invalid,&$issueError,&$disallowed){
            \app\support\IssueDeletionGuard::available($s,$data['lotteryCode']??'MACAU',$data['issueNumber']??'');
            $receipt=$s['lastRequestIds'][$receiptKey]??($owner==='demo-account'?($s['lastRequestIds'][$requestId]??null):null);
            if($receipt) {
                if($receipt['hash']!==$hash) {$conflict=true;return $s;}
                $current=OrderLedger::submission($s,$owner,$requestId);
                if($current['status']==='REMOVED')throw new \app\support\QuickParseException('本次提交的单据已删除，不会重新录入','BET_SUBMISSION_REMOVED',409);
                $response=$receipt['response'];$status=200;return $s;
            }
            $salespersonId=(string)($data['salespersonId']??'manager');
            $matches=array_values(array_filter($s['salespersons'],fn($v)=>(string)$v['id']===$salespersonId&&($v['status']??'ACTIVE')!=='DELETED'));
            if(!$matches){$invalid=true;return $s;}
            $lottery=$data['lotteryCode']??'MACAU';
            if(!in_array($lottery,['MACAU','HONGKONG'],true)){$invalid=true;return $s;}
            $current=IssueCatalog::current($s,$lottery);
            if(($data['issueNumber']??'')!==$current['issueNumber']){$issueError=['ISSUE_CHANGED','当前期已变化，请刷新后重新核对'];return $s;}
            if($current['status']!=='OPEN'){$issueError=['ISSUE_CLOSED','当前期不接受录单'];return $s;}
            if(array_key_exists('zodiacRevision',$data)&&$data['zodiacRevision']!==ZodiacConfig::forIssue($s,$current['issueNumber'])['revision'])throw new \app\support\QuickParseException('年度生肖配置已变化，请刷新后核对选择和金额','ZODIAC_CHANGED',409);
            $context=PlayConfig::context($matches[0],$built['playCode']);
            $context['zodiacConfig']=ZodiacConfig::forIssue($s,$current['issueNumber']);
            if(!$context['allowed']){$disallowed=true;return $s;}
            $order=['id'=>'order_'.bin2hex(random_bytes(12)),'requestId'=>$requestId,'ownerId'=>$owner,
                'salespersonId'=>$salespersonId,'salespersonName'=>$matches[0]['name'],
                'lotteryCode'=>$lottery,'issueNumber'=>$current['issueNumber'],
                'playName'=>$built['playName'],'playCode'=>$built['playCode'],'totalAmount'=>$built['totalAmount'],'combinationCount'=>$built['count'],
                'status'=>'RECORDED','createdAt'=>date('Y-m-d H:i:s'),'items'=>$built['items'],
                'configSnapshot'=>$context,'profileUpdatedAt'=>PlayConfig::profile($matches[0])['updatedAt'],
                'selectionText'=>implode(' / ',array_map(fn($item)=>implode(',',$item['selection']),$built['items']))];
            $order=OrderLedger::normalize($order);
            $response=['receipt'=>'RECORDED','order'=>$order,'id'=>$order['id']];
            $s['orders'][]=$order;$s['lastRequestIds'][$receiptKey]=['hash'=>$hash,'response'=>$response];return $s;
        });
        if($conflict)return $this->json(null,409,'IDEMPOTENCY_CONFLICT','相同请求 ID 的内容不同');
        if($invalid)return $this->json(null,422,'VALIDATION','业务员或彩种无效');
        if($disallowed)return $this->json(null,409,'PLAY_DISABLED','当前业务员不允许录入该玩法');
        if($issueError)return $this->json(null,409,$issueError[0],$issueError[1]);
        return $this->json($response,$status);
    }
    private function submission($request,string $id){$session=$this->requireSession($request);if(!$session)return $this->lastError;return $this->json(OrderLedger::submission($this->businessStore($request)->read(),AuthService::account($session)['id'],$id));}
    private function orders($request)
    {
        $session=$this->requireSession($request);if(!$session)return $this->lastError;
        $q=$request->get();$s=$this->businessStore($request)->read();
        $lottery=\app\support\OrderQuery::text($q,'lotteryCode','MACAU');
        $issue=\app\support\OrderHistory::issue($s,$q,$lottery);
        $owner=AuthService::account($session)['id'];
        $page=\app\support\OrderQuery::page(OrderLedger::visible($s,$owner),$q,$lottery,$issue,\app\support\OrderViewPolicy::limit($s,$owner));
        $page['items']=array_map([\app\support\OrderDisplayProjection::class,'order'],$page['items']);
        $imageOrders=[];
        foreach($s['quickImageCases']??[] as $case)if(($case['ownerId']??null)===$owner)foreach(array_unique(array_merge([$case['orderId']??null],$case['orderIds']??[])) as $orderId)if($orderId!==null)$imageOrders[$orderId]=$case['id'];
        foreach($page['items'] as &$row)if(isset($imageOrders[$row['id']]))$row['imageCaseId']=$imageOrders[$row['id']];unset($row);
        $page['rows']=$page['items'];
        return $this->json($page);
    }
    private function issueSession($request)
    {
        $session=$this->requireSession($request);if(!$session)return $this->lastError;
        $account=AuthService::account($session);$roles=$account['roles']??[];
        if(!array_intersect($roles,['BOSS','SUPER_ADMIN'])||(in_array('ADMIN',$roles,true)&&!in_array('SUPER_ADMIN',$roles,true)&&!in_array('BUSINESS_ISSUES',$account['permissions']??[],true)))
            return $this->json(null,403,'PERMISSION_REQUIRED','当前账户没有查看或修改开奖设置的权限');
        return $session;
    }
    private function issues($request,bool $statusOnly=false)
    {
        $session=$this->issueSession($request);if(!is_array($session))return $session;
        return $this->json((new \app\support\IssueReadService($this->businessStore($request)))->listing(AuthService::account($session)['id'],$request->get(),$statusOnly));
    }
    private function issueSettings($request,string $lottery)
    {
        $session=$this->issueSession($request);if(!is_array($session))return $session;
        $service=new \app\support\IssueReadService($this->businessStore($request));
        return $this->json(strtoupper($request->method())==='GET'?$service->settings($lottery):$service->saveSettings($lottery,$this->input($request)));
    }
    private function announcementRoute($request,string $method,string $prefix,string $suffix)
    {
        $manage=$prefix==='admin/announcements';$admin=str_starts_with($prefix,'admin/');
        if($admin){
            if($manage){$session=$this->adminActor($request,'');if(!$session)return $this->lastError;}
            else{
                $session=AdminAuthService::session($this->store->read(),(string)$request->cookie('dfh_admin'));
                if(!$session||($session['expiresAt']??0)<=time())return $this->json(null,401,'AUTH_REQUIRED','管理员会话无效');
            }
            $actor=['kind'=>'admin','id'=>$session['login'],'roles'=>$manage?['SUPER_ADMIN']:($session['roles']??[]),
                'session'=>hash('sha256',(string)$request->cookie('dfh_admin'))];
        }else{
            $session=$this->requireSession($request);if(!$session)return $this->lastError;
            $account=AuthService::account($session);$actor=['kind'=>'user','id'=>$account['id'],'session'=>$session['sessionId']];
        }
        $service=new \app\support\AnnouncementService($this->store);
        if(in_array($method,['POST','PUT'],true)&&strlen($request->rawBody())>22*1024*1024)return $this->json(null,413,'PAYLOAD_TOO_LARGE','公告请求超过大小限制');
        $requestId=(string)$request->header('idempotency-key');
        if($suffix===''){
            if($method==='GET')return $this->json($service->listing($actor,$request->get(),$manage),200,null,null,['Cache-Control'=>'no-store']);
            if($manage&&$method==='POST')return $this->json($service->save($actor,null,$this->input($request),$requestId),201);
        }
        if($manage&&$suffix==='recipients'&&$method==='GET')return $this->json($service->recipients($actor,$request->get()));
        if(preg_match('#^(ann_[a-f0-9]{24})(?:/(publish|withdraw|shown|read|receipts|images/(img_[a-f0-9]{24})))?$#',$suffix,$parts)){
            $id=$parts[1];$action=$parts[2]??'';
            if($action===''&&$method==='GET')return $this->json($service->detail($actor,$id,$manage),200,null,null,['Cache-Control'=>'no-store']);
            if($action===''&&$manage&&$method==='PUT')return $this->json($service->save($actor,$id,$this->input($request),$requestId));
            if($action===''&&$manage&&$method==='DELETE')return $this->json($service->transition($actor,$id,'delete',['revision'=>(int)$request->get('revision')],$requestId));
            if($manage&&in_array($action,['publish','withdraw'],true)&&$method==='POST')return $this->json($service->transition($actor,$id,$action,$this->input($request),$requestId));
            if(!$manage&&in_array($action,['shown','read'],true)&&$method==='POST')return $this->json($service->acknowledge($actor,$id,$action==='read'));
            if($manage&&$action==='receipts'&&$method==='GET')return $this->json($service->receipts($actor,$id,$request->get()));
            if(str_starts_with($action,'images/')&&$method==='GET'){
                $image=$service->image($actor,$id,$parts[3],$manage);
                return new \support\Response(200,['Content-Type'=>$image['contentType'],'Cache-Control'=>'private, no-store','X-Content-Type-Options'=>'nosniff'],base64_decode($image['data']));
            }
        }
        return $this->json(null,404,'NOT_FOUND','公告接口不存在');
    }

    private function feedbackRoute($request,string $method,bool $admin,string $suffix)
    {
        if($admin){
            $session=$this->adminActor($request,'');if(!$session)return $this->lastError;
            $actor=['kind'=>'admin','id'=>$session['login'],'name'=>'管理员','login'=>$session['login']];
        }else{
            $session=$this->requireSession($request);if(!$session)return $this->lastError;
            $account=AuthService::account($session);
            $actor=['kind'=>'user','id'=>$account['id'],'name'=>$account['displayName'],'login'=>$account['login']];
        }
        $service=new FeedbackService($this->store);
        if($method==='POST'&&strlen($request->rawBody())>22*1024*1024)return $this->json(null,413,'PAYLOAD_TOO_LARGE','反馈请求超过大小限制');
        if($suffix===''){
            if($method==='GET')return $this->json($service->listing($actor,$request->get()));
            if($method==='POST')return $this->json($service->create($actor,$this->input($request)),201);
        }
        if($suffix==='overview'&&$method==='GET')return $this->json($service->overview($actor));
        if($suffix==='events'&&$method==='GET'){
            if(str_contains(strtolower((string)$request->header('accept')),'text/event-stream')){
                $token=$admin?(string)$request->cookie('dfh_admin'):($this->token($request)??'');
                $authorized=function()use($admin,$token,$actor):bool{
                    if(!$admin){$row=$this->auth->session($token);return $row && AuthService::account($row)['id']===$actor['id'];}
                    $row=AdminAuthService::session($this->store->read(),$token);
                    return $row && ($row['expiresAt']??0)>time() && ($row['login']??'')===$actor['id'] && in_array('SUPER_ADMIN',$row['roles']??[],true);
                };
                return \app\support\FeedbackStream::open($request->connection,$service,$actor,$authorized);
            }
            return $this->json($service->events($actor));
        }
        if($suffix==='organize'&&$method==='POST')return $this->json($service->organize($actor,$this->input($request)));
        if(preg_match('#^attachments/([a-f0-9]{32})$#',$suffix,$matches)&&$method==='GET'){
            $file=$service->attachment($matches[1],$actor);
            return response($file['bytes'],200,['Content-Type'=>$file['contentType'],'Cache-Control'=>'private, no-store',
                'X-Content-Type-Options'=>'nosniff','Content-Security-Policy'=>"default-src 'none'; sandbox",
                'Content-Disposition'=>"inline; filename=\"screenshot\"; filename*=UTF-8''".rawurlencode($file['name'])]);
        }
        if(preg_match('#^([A-Za-z0-9_-]+)(?:/(replies|actions|read))?$#',$suffix,$matches)){
            $id=$matches[1];$operation=$matches[2]??'';
            if($operation===''&&$method==='GET')return $this->json($service->detail($id,$actor));
            if($method==='POST'){
                $input=$this->input($request);
                if($operation==='replies')return $this->json($service->reply($id,$actor,$input),201);
                if($operation==='actions')return $this->json($service->action($id,$actor,$input));
                if($operation==='read')return $this->json($service->read($id,$actor,$input));
            }
        }
        return $this->json(null,404,'NOT_FOUND','反馈接口不存在');
    }
    private function recordingStatus($request)
    {
        if ($request->get()) return $this->json(null,422,'VALIDATION','录单状态不接受查询参数');
        $session=$this->requireSession($request);if(!$session)return $this->lastError;
        return $this->json(\app\support\RecordingStatus::current());
    }
    private function rejectIfRecordingPaused()
    {
        $status=\app\support\RecordingStatus::rejection();
        return $status?$this->json($status,409,'ORDER_RECORDING_PAUSED',$status['message']):null;
    }
    private function membership($request)
    {
        $session=$this->requireSession($request);if(!$session)return $this->lastError;
        $owner=AuthService::account($session)['id'];$membership=(new \app\support\OrderExportService($this->businessStore($request)))->membership($owner);
        $state=$this->store->read();$account=\app\support\AccountDirectory::find($state,$owner);$resolved=\app\support\MembershipEntitlements::resolve($state,$owner);
        $membership['membershipRevision']=(int)($resolved['entitlementRevision']??($account['membershipRevision']??$account['revision']??1));$membership['bindingId']=$resolved['bindingId'];$membership['entitlementMode']=$resolved['mode'];$membership['effectiveRankingLimit']=$resolved['rankingLimit'];$membership['expiresAt']=$resolved['expiresAt']??($membership['expiresAt']??null);
        if($resolved['bindingId']){$binding=$state['membershipBindings'][$resolved['bindingId']]??null;$membership['planSnapshot']=$binding?($state['membershipPlanSnapshots'][$binding['planSnapshotId']]??null):null;}
        return $this->json(array_merge($membership,(new \app\support\BillingService($this->store))->summary($owner)));
    }
    private function subscriptionPurchase($request){$session=$this->requireSession($request);if(!$session)return $this->lastError;return $this->json((new \app\support\BillingService($this->store))->purchase(AuthService::account($session)['id'],$this->input($request),(string)$request->header('idempotency-key')));}
    private function walletDemoCredit($request){$session=$this->requireSession($request);if(!$session)return $this->lastError;return $this->json((new \app\support\BillingService($this->store))->demoCredit(AuthService::account($session)['id'],$this->input($request),(string)$request->header('idempotency-key')));}
    private function orderExport($request,bool $write)
    {
        $session=$this->requireSession($request);if(!$session)return $this->lastError;
        $owner=AuthService::account($session)['id'];$service=new \app\support\OrderExportService($this->businessStore($request));
        return $this->json($write?$service->record($owner,$this->input($request)):$service->imageData($owner,$request->get()));
    }
    private function quickPreview($request)
    {
        if(!$this->requireSession($request))return $this->lastError;
        return $this->json((new \app\support\QuickTaskService($this->businessStore($request)))->preview($this->input($request)));
    }
    private function orderReview($request,string $method,?string $id=null,?string $operation=null)
    {
        $session=$this->requireSession($request);if(!$session)return $this->lastError;
        $owner=AuthService::account($session)['id'];$service=new \app\support\OrderReviewService($this->businessStore($request));
        if($id===null)return $this->json($service->trace($owner,$this->input($request)));
        if($method==='GET'){
            if($operation==='items'){
                $state=$this->businessStore($request)->read();$order=OrderLedger::find($state,$owner,$id,true);
                if(OrderLedger::active($order))\app\support\OrderViewPolicy::assertOrder($state,$owner,$order,true);
                return $this->json(OrderLedger::active($order)?\app\support\OrderDisplayProjection::items($order):[]);
            }
            return $this->json($service->reviews($owner,$id));
        }
        return $this->json($service->save($owner,$id,$operation,$this->input($request)));
    }
    private function orderAction($request,string $operation,?string $id=null,?string $itemId=null)
    {
        $session=$this->requireSession($request);if(!$session)return $this->lastError;
        if($operation==='insert-after'&&($paused=$this->rejectIfRecordingPaused()))return $paused;
        $owner=AuthService::account($session)['id'];$service=new \app\support\OrderMutationService($this->businessStore($request));
        if($operation==='insert-after'&&!in_array('AUTO_PROCESS',AuthService::account($session)['permissions'],true))return $this->json(null,403,'PERMISSION_REQUIRED','当前账号没有自动处理权限');
        $input=strtoupper($request->method())==='DELETE'?$request->get():$this->input($request);
        if($operation==='delete-one')$input=array_merge($input,['orderIds'=>[$id],'expectedRevisions'=>isset($input['expectedRevision'])?[$id=>$input['expectedRevision']]:[]]);
        if(in_array($operation,['delete-one','delete-selected'],true))return $this->json($service->deleteSelected($owner,$input));
        if($operation==='delete-current')return $this->json($service->deleteCurrent($owner,$input));
        if($operation==='delete-item')return $this->json($service->deleteItem($owner,$id,$itemId,$input));
        return $this->json($service->insertAfter($owner,$id,$input),201);
    }
    private function quickTasks($request,string $method,?string $id=null)
    {
        $session=$this->requireSession($request);if(!$session)return $this->lastError;
        if($method==='POST'&&($paused=$this->rejectIfRecordingPaused()))return $paused;
        $owner=AuthService::account($session)['id'];$service=new \app\support\QuickTaskService($this->businessStore($request));
        if($id!==null)return $this->json($service->detail($owner,$id));
        if($method==='GET')return $this->json($service->listing($owner,$request->get('salespersonId')));
        return $this->json($service->enqueue($owner,$this->input($request)),202);
    }
    private function devices($request){return $this->authResponse($this->auth->devices($this->token($request)??''));}
    private function removeDevice($request,string $id){return $this->authResponse($this->auth->removeDevice($this->token($request)??'',$id));}
    private function wxautoLicense($request)
    {
        $session=$this->requireSession($request);
        if(!$session)return $this->lastError;
        $input=$this->input($request);
        $data=(new \app\support\WxautoLicenseService($this->store))->issue(
            AuthService::account($session)['id'],
            $input['machineId']??null);
        return $this->json($data,200,null,null,['Cache-Control'=>'no-store']);
    }
    private function wechatInbox($request, string $action, string $id = '')
    {
        $session = $this->requireSession($request);
        if (!$session) return $this->lastError;
        $owner = AuthService::account($session)['id'];
        $service = new \app\support\WechatInboxService(new \app\support\AccountStore($this->store, $owner), $owner);
        $headers = ['Cache-Control'=>'no-store'];
        if (in_array($action,['ingest','discover'],true)) {
            if (!preg_match('#^application/json(?:\s*;|$)#i', (string)$request->header('content-type'))) {
                return $this->json(null, 415, 'VALIDATION', '微信入站接口只接受 JSON', $headers);
            }
            try { $message = json_decode($request->rawBody(), true, 16, JSON_THROW_ON_ERROR); }
            catch (\JsonException) { throw new \InvalidArgumentException('微信消息 JSON 格式无效'); }
            if (!is_array($message) || array_is_list($message)) throw new \InvalidArgumentException('微信消息须为 JSON 对象');
            $source = (string)$request->header('x-wx-source');
            if ($source !== '') {
                $key = (string)(getenv('DFH_WECHAT_INGEST_KEY') ?: '');
                $stamp = (string)$request->header('x-wx-time');
                $signed = implode("\n", [$owner, $source, $stamp, $request->rawBody()]);
                if (strlen($key)<32 || !ctype_digit($stamp) || abs(time()-(int)$stamp)>90 || !in_array($source,['sqlite','callback','ipad','car','decrypt','hook'],true)
                    || !hash_equals(hash_hmac('sha256',$signed,$key),(string)$request->header('x-wx-signature'))) {
                    return $this->json(null,403,'SOURCE_INVALID','请核对采集签名、账号及系统时间',$headers);
                }
            }
            if ($action === 'discover') {
                if ($source === '') return $this->json(null,403,'SOURCE_INVALID','群发现需要采集签名',$headers);
                return $this->json($service->discover($message,$source),200,null,null,$headers);
            }
            $data = $service->ingest($message, $source);
            return $this->json($data, $data['duplicate'] ? 200 : 201, null, null, $headers);
        }
        if (in_array($action, ['approve'], true) && ($paused = $this->rejectIfRecordingPaused())) return $paused;
        $data = match ($action) {
            'groups' => $service->groups($request->get('wx_account')),
            'save-group' => $service->saveGroup($this->input($request)),
            'listing' => $service->listing($request->get('before'), $request->get('wx_account'), $request->get('exceptions'), $request->get('salespersonId')),
            'detail' => $service->detail($id),
            'bindings' => $service->bindings(),
            'save-binding' => $service->saveBinding($this->input($request)),
            'delete-binding' => $service->deleteBinding($id),
            'preview' => $service->preview($id, $this->input($request)),
            'approve' => $service->approve($id, $this->input($request)),
            'ignore' => $service->ignore($id, $this->input($request)),
            'recall' => $service->recall($id),
        };
        return $this->json($data, $action === 'approve' && $data['status'] === 'QUEUED' ? 202 : 200, null, null, $headers);
    }
    private function pairingCreate($request)
    {
        $session=$this->session($request);
        if(!$session)return $this->json(null,401,'AUTH_REQUIRED','请先登录');
        return $this->json((new \app\support\PairingService($this->store))->create(AuthService::account($session)['id'],$this->input($request)),201);
    }
    private function pairingAction($request,string $id,string $action)
    {
        $data=$this->input($request);$token=trim((string)($data['token']??''));
        $service=new \app\support\PairingService($this->store);
        if($action==='details')return $this->json($service->details($id,$token));
        if($action==='approve'){
            $session=$this->session($request);$actor=$session?AuthService::account($session)['id']:null;
            return $this->json($service->approve($id,$token,$actor));
        }
        return $this->json($service->consume($id,$token));
    }
    private function inviteRoute($request,string $method,string $suffix)
    {
        $session=$this->requireSession($request);if(!$session)return $this->lastError;
        $owner=AuthService::account($session)['id'];$service=new \app\support\InvitationService($this->store);
        if($suffix==='wallet-recipients'&&$method==='GET')return $this->json($service->walletRecipients($owner));
        if($suffix==='plans'&&$method==='GET')return $this->json((new \app\support\MembershipQuoteService($this->store))->sourcePlans($owner));
        if($suffix==='catalog'&&$method==='GET')return $this->json((new \app\support\MembershipQuoteService($this->store))->plans($owner));
        if(preg_match('#^([A-Za-z0-9_-]+)/renewal-intents$#',$suffix,$m)&&$method==='POST')return $this->json((new \app\support\MembershipPurchaseService($this->store))->createIntent($this->token($request)??'',$m[1],$this->input($request)),201);
        if(preg_match('#^([A-Za-z0-9_-]+)/renew$#',$suffix,$m)&&$method==='POST')return $this->json((new \app\support\MembershipPurchaseService($this->store))->commit($this->token($request)??'',$m[1],$this->input($request),(string)$request->header('idempotency-key')));
        if(preg_match('#^([A-Za-z0-9_-]+)/renewal-options$#',$suffix,$m)&&$method==='GET')return $this->json((new \app\support\MembershipQuoteService($this->store))->options($owner,$m[1]));
        if(preg_match('#^([A-Za-z0-9_-]+)/renewal-quote$#',$suffix,$m)&&$method==='GET')return $this->json((new \app\support\MembershipQuoteService($this->store))->quote($owner,$m[1],$request->get('planCode')));
        if($suffix===''&&$method==='GET')return $this->json($request->get()?$service->listing($owner,$request->get()):$service->snapshot($owner));
        if($suffix===''&&$method==='POST'){
            $input=$this->input($request);
            if(($input['planCode']??'TRIAL')!=='TRIAL')return $this->json((new \app\support\MembershipPurchaseService($this->store))->registerInvited($this->token($request)??'',$input,(string)$request->header('idempotency-key')),201);
            return $this->json($service->register($owner,$input),201);
        }
        if($suffix==='account-drafts'&&$method==='POST')return $this->json($service->draft($owner));
        if($suffix==='rebates'&&$method==='GET')return $this->json($service->organization($owner));
        if($suffix==='rewards/events'&&$method==='GET'){
            $billing=new \app\support\BillingService($this->store);
            if(str_contains(strtolower((string)$request->header('accept')),'text/event-stream')){
                $token=$this->token($request)??'';
                $authorized=function()use($token,$owner):bool{$row=$this->auth->session($token);return $row&&AuthService::account($row)['id']===$owner;};
                return \app\support\RewardStream::open($request->connection,$billing,$owner,$authorized);
            }
            return $this->json(['revision'=>$billing->eventsRevision($owner)]);
        }
        if($suffix==='rewards'&&$method==='GET')return $this->json((new \app\support\BillingService($this->store))->rewardEntries($owner));
        if($suffix==='rewards-ledger'&&$method==='GET')return $this->json((new \app\support\BillingService($this->store))->rewards($owner,$request->get()));
        if(preg_match('#^rewards/([A-Za-z0-9_-]+)$#',$suffix,$m)&&$method==='GET')return $this->json((new \app\support\BillingService($this->store))->rewardDetail($owner,$m[1]));
        if(preg_match('#^([A-Za-z0-9_-]+)/orders$#',$suffix,$m)&&$method==='GET')return $this->json((new \app\support\InvitationOrderService($this->store))->history($owner,$m[1]));
        if(preg_match('#^([A-Za-z0-9_-]+)/wallet-transfer$#',$suffix,$m)&&$method==='POST')return $this->json((new \app\support\BillingService($this->store))->transferToChild($owner,$m[1],$this->input($request),(string)$request->header('idempotency-key')));
        if(preg_match('#^([A-Za-z0-9_-]+)/remark$#',$suffix,$m)&&$method==='PUT')return $this->json($service->change($owner,$m[1],'remark',$this->input($request)));
        if(preg_match('#^rebates/([A-Za-z0-9_-]+)$#',$suffix,$m)&&$method==='PUT')return $this->json($service->change($owner,$m[1],'rate',$this->input($request)));
        if(preg_match('#^[A-Za-z0-9_-]+$#',$suffix)&&$method==='DELETE')return $this->json($service->change($owner,$suffix,'delete',$this->input($request)));
        return $this->json(null,501,'INVITE_FEATURE_UNAVAILABLE','该邀请或支付功能尚未接入');
    }
    private function rewards($request)
    {
        $tab=$request->get('tab','invite');return $this->inviteRoute($request,'GET',$tab==='invite'?'':($tab==='rebates'?'rebates':'rewards'));
    }
    private function invite($request) { return $this->inviteRoute($request,'POST',''); }
    private function domainGuard($request,string $path): void
    {
        $state=$this->store->read();$binding=\app\support\DomainRouting::binding($state,(string)$request->host());if(!$binding)return;
        if(str_starts_with($path,'/accounting-access/'))throw new \app\support\AccountException('DOMAIN_ACCOUNT_FORBIDDEN','请从平台入口访问财务授权',403);
        if(str_starts_with($path,'/admin/')){
            if($path==='/admin/auth/login'){$input=$this->input($request);if(($input['username']??$input['login']??'')!==$binding['username'])throw new \app\support\AccountException('DOMAIN_ACCOUNT_FORBIDDEN','该管理员不属于当前专属入口',403);}
            else{$actor=AdminAuthService::session($state,(string)$request->cookie('dfh_admin'));if($actor&&($actor['businessAccountId']??null)!==$binding['businessAccountId'])throw new \app\support\AccountException('DOMAIN_ACCOUNT_FORBIDDEN','该管理员不属于当前专属入口',403);}
            return;
        }
        if(in_array($path,['/auth/login','/auth/remembered/login'],true)){
            $input=$this->input($request);$username=$input['username']??$input['login']??'';
            \app\support\DomainRouting::assertAccount($state,$binding,is_string($username)?\app\support\AccountDirectory::byLogin($state,$username):null);
        }elseif(!in_array($path,['/auth/access','/auth/access/reset','/auth/logout'],true)){
            $auth=AuthService::resolveSnapshot($state,$this->token($request)??'');
            if($auth)\app\support\DomainRouting::assertAccount($state,$binding,\app\support\AccountDirectory::find($state,$auth['account']['id']));
        }
    }
    private function adminRoleRoute($request,string $path,string $method)
    {
        $token=(string)$request->cookie('dfh_admin');$service=new \app\support\AdminRoleService($this->store);$service->authorize($token);
        if($request->get())throw new \InvalidArgumentException('角色管理不接受查询参数');
        if($path==='/admin/roles'&&$method==='GET')return $this->json($service->listing($token));
        if($path==='/admin/roles/domain-configuration'&&$method==='GET')return $this->json(\app\support\AdminDomainService::configuration());
        $key=(string)$request->header('idempotency-key');$ip=(($request->securityClientIp??null)?:$request->getRemoteIp());
        if($path==='/admin/roles/admins'&&$method==='POST')return $this->json($service->mutate($token,null,'create',$this->input($request),$key,$ip),201);
        if(preg_match('#^/admin/roles/admins/([A-Za-z0-9_-]+)(?:/(password|domain(?:/verify)?))?$#',$path,$m)){
            $action=$m[2]??'';
            if($method==='PUT'&&in_array($action,['','password'],true))return $this->json($service->mutate($token,$m[1],$action===''?'update':'password',$this->input($request),$key,$ip));
            $domains=new \app\support\AdminDomainService($this->store);
            if($action==='domain'&&$method==='PUT')return $this->json($domains->save($token,$m[1],$this->input($request),$ip));
            if($action==='domain/verify'&&$method==='POST')return $this->json($domains->verify($token,$m[1],$this->input($request),$ip));
            if($action==='domain'&&$method==='DELETE')return $this->json($domains->unbind($token,$m[1],$this->input($request),$ip));
        }
        return $this->json(null,405,'METHOD_NOT_ALLOWED','不支持的角色操作');
    }
    private function adminAccounts($request,string $method,?string $id=null)
    {
        $token=(string)$request->cookie('dfh_admin');$state=$this->store->read();$actor=AdminAuthService::session($state,$token);
        if(!$actor)throw new \app\support\AccountException('AUTH_REQUIRED','管理员会话已失效',401);
        $super=in_array('SUPER_ADMIN',$actor['roles']??[],true);
        $service=new \app\support\InvitationService($super?$this->store:$this->adminReadStore($request,'ADMIN_INVITES'));
        if($method==='GET'&&$id===null)return $this->json($service->adminList($request->get()));
        if($method==='PUT'&&$id!==null)return $this->json((new \app\support\InvitationService($this->store))->adminStatus($actor['login'],$id,$this->input($request),$token));
        return $this->json(null,405,'METHOD_NOT_ALLOWED','请求方法不支持');
    }
    private function adminInviteRoute($request,string $path,string $method)
    {
        $service=new \app\support\AdminInviteService($this->store);$token=(string)$request->cookie('dfh_admin');$service->authorize($token);
        if($method==='GET'){
            if($path==='/admin/invites')return $this->json($service->listing($token,$request->get()));
            if($path==='/admin/invites/operations')return $this->json($service->operations($token,$request->get()));
            if($path==='/admin/invites/generated-account'){if($request->get())throw new \InvalidArgumentException('生成账号不接受查询参数');return $this->json($service->generated($token));}
        }
        if($request->get())throw new \InvalidArgumentException('邀请写入不接受查询参数');
        $key=(string)$request->header('idempotency-key');$ip=(($request->securityClientIp??null)?:$request->getRemoteIp());
        if($path==='/admin/invites'&&$method==='POST')return $this->json($service->mutate($token,null,'create',$this->input($request),$key,$ip),201);
        if(preg_match('#^/admin/invites/([A-Za-z0-9_-]+)(/remark)?$#',$path,$m)){
            if($method==='DELETE'&&!isset($m[2]))return $this->json($service->mutate($token,$m[1],'delete',$this->input($request),$key,$ip));
            if($method==='PUT'&&isset($m[2]))return $this->json($service->mutate($token,$m[1],'remark',$this->input($request),$key,$ip));
        }
        return $this->json(null,405,'METHOD_NOT_ALLOWED','邀请请求方法不支持');
    }
    private function adminPlanRoute($request,string $path,string $method)
    {
        $service=new \app\support\AdminPlanService($this->store);$token=(string)$request->cookie('dfh_admin');$service->authorize($token);
        if($path==='/admin/plans'){
            if($method!=='GET')return $this->json(null,405,'METHOD_NOT_ALLOWED','请求方法不支持');
            return $this->json($service->listing($token,$request->get()));
        }
        if($method!=='PUT')return $this->json(null,405,'METHOD_NOT_ALLOWED','请求方法不支持');
        if($request->get())return $this->json(null,422,'VALIDATION','套餐修改不接受查询参数');
        return $this->json($service->save($token,substr($path,strlen('/admin/plans/')),$this->input($request),(string)$request->header('idempotency-key')));
    }
    private function adminMemberRoute($request,string $path,string $method)
    {
        if($request->get('accountingGrantId')!==null&&$request->get('accountingGrantId')!=='')return $this->forbidden('会员管控不接受财务授权账本');
        $service=new \app\support\AdminMemberService($this->store);$token=(string)$request->cookie('dfh_admin');
        // Authenticate before selecting methods; writes revalidate this session inside the root transaction.
        $identity=$service->me($token);
        if(in_array($path,['/admin/auth/me','/admin/members','/admin/relations'],true)){
            if($method!=='GET')return $this->json(null,405,'METHOD_NOT_ALLOWED','请求方法不支持');
            return $this->json($path==='/admin/auth/me'?$identity:($path==='/admin/members'?$service->listing($token,$request->get()):$service->relations($token,$request->get())));
        }
        if($path==='/admin/members/create'){$id=null;$operation='create';}
        elseif($path==='/admin/members/extend-all-expiry'){$id=null;$operation='extend-all-expiry';}
        elseif(preg_match('#^/admin/members/([A-Za-z0-9_-]+)/account-wallet/(recharge|debit)$#',$path,$matches)){$id=$matches[1];$operation='account-wallet/'.$matches[2];}
        else{preg_match('#^/admin/members/([A-Za-z0-9_-]+)/([^/]+)$#',$path,$matches);$id=$matches[1]??null;$operation=$matches[2]??'';}
        if($id!==null && $operation==='membership-options') {
            if($method!=='GET')return $this->json(null,405,'METHOD_NOT_ALLOWED','请求方法不支持');
            return $this->json($service->membershipOptions($token,$id));
        }
        if($id!==null && $operation==='membership') {
            if($method!=='PUT')return $this->json(null,405,'METHOD_NOT_ALLOWED','请求方法不支持');
            return $this->json($service->membership($token,$id,$this->input($request),(string)$request->header('idempotency-key')));
        }
        if($id!==null && str_starts_with($operation,'account-wallet/')) {
            if($method!=='POST')return $this->json(null,405,'METHOD_NOT_ALLOWED','请求方法不支持');
            return $this->json($service->walletAction($token,$id,substr($operation,15),$this->input($request),(string)$request->header('idempotency-key')),201);
        }
        if($id===null && $operation==='create'){
            if($method!=='POST')return $this->json(null,405,'METHOD_NOT_ALLOWED','请求方法不支持');
            if($request->get())return $this->json(null,422,'VALIDATION','创建会员不接受查询参数');
            return $this->json($service->create($token,$this->input($request),(string)$request->header('idempotency-key')),201);
        }
        $expected=in_array($operation,['display-name','status','password','entry-code'],true)?'PUT':'POST';
        if($method!==$expected)return $this->json(null,405,'METHOD_NOT_ALLOWED','请求方法不支持');
        if($request->get())return $this->json(null,422,'VALIDATION','会员修改不接受查询参数');
        return $this->json($service->mutate($token,$id,$operation,$this->input($request),(string)$request->header('idempotency-key')));
    }
    private function adminLogin($request)
    {
        if ($request->get()) return $this->json(null,422,'VALIDATION','管理员登录不接受查询参数');
        $result=(new AdminAuthService($this->store))->login($this->input($request),(($request->securityClientIp??null)?:$request->getRemoteIp()));
        return $this->json(['account'=>$result['account']],200,null,null,['Set-Cookie'=>AuthService::cookie('dfh_admin',$result['token']),'Cache-Control'=>'no-store']);
    }
    private function adminSession($request){$row=AdminAuthService::session($this->store->read(),(string)$request->cookie('dfh_admin'));if(!$row)return $this->json(null,401,'AUTH_REQUIRED','管理员会话无效');return $this->json(['account'=>$row]);}
    private function accountingLogin($request)
    {
        return $this->authResponse((new AccountingAccess($this->store))->login($this->input($request),(($request->securityClientIp??null)?:$request->getRemoteIp()),(string)$request->cookie('dfh_ledger')));
    }
    private function accountingSession($request)
    {
        $session=(new AccountingAccess($this->store))->session((string)$request->cookie('dfh_ledger'));
        return $session?$this->json($session):$this->json(null,401,'AUTH_REQUIRED','财务授权已失效');
    }
    private function adminLogout($request){$token=(string)$request->cookie('dfh_admin');$this->store->update(function(array $s)use($token){if(isset($s['adminSessions'][$token]))unset($s['adminSessions'][$token]);return $s;});return $this->json(['loggedOut'=>true],200,null,null,['Set-Cookie'=>AuthService::cookie('dfh_admin','',0)]);}
    private function accountingLogout($request)
    {
        return $this->authResponse((new AccountingAccess($this->store))->logout((string)$request->cookie('dfh_ledger')));
    }
    private function accountingGrants($request,string $method)
    {
        $actor=$this->adminActor($request,'');if(!$actor)return $this->lastError;
        $service=new AccountingAccess($this->store);
        return $method==='GET'?$this->json($service->summary($actor['login'])):$this->json($service->create($actor['login'],$this->input($request)),201);
    }
    private function revokeAccountingGrant($request,string $id)
    {
        $actor=$this->adminActor($request,'');if(!$actor)return $this->lastError;
        return $this->json((new AccountingAccess($this->store))->revoke($actor['login'],$id));
    }
    private function adminActor($request,string $scope): ?array
    {
        if($request->get('accountingGrantId')!==null && $request->get('accountingGrantId')!=='') {
            $this->lastError=$this->json(null,403,'FORBIDDEN','该账本授权尚未配置');return null;
        }
        $public=str_starts_with((string)parse_url($request->uri(),PHP_URL_PATH),'/api/accounting-access/public/');
        if($public){
            $row=(new AccountingAccess($this->store))->session((string)$request->cookie('dfh_ledger'));
        }else{
            $token=(string)$request->cookie('dfh_admin');$row=AdminAuthService::session($this->store->read(),$token);
            if($row&&($row['expiresAt']??0)<=time())$row=null;
        }
        if(!$row){
            $this->lastError=$this->json(null,401,'AUTH_REQUIRED',$public?'财务授权已失效':'管理员会话无效');return null;
        }
        if($public?!in_array($scope,$row['scopes']??[],true):!in_array('SUPER_ADMIN',$row['roles']??[],true)) {
            $this->lastError=$this->json(null,403,'FORBIDDEN','当前会话无此模块权限');return null;
        }
        return ['kind'=>$public?'accounting':'admin','login'=>$row['login']??'','scopes'=>$row['scopes']??[]];
    }
    private function adminRuntimeStatus($request)
    {
        if(!$this->adminActor($request,'DATA_MANAGEMENT'))return $this->lastError;
        return $this->json((new \app\support\AdminRuntimeStatus($this->store))->read());
    }
    private function adminOrderStatistics($request)
    {
        if(!$this->adminActor($request,'ORDER_STATISTICS'))return $this->lastError;
        return $this->json((new \app\support\AdminOrderStatistics($this->store))->read($request->get()));
    }
    private function adminOrderTraceOwners($request,string $method)
    {
        if($method!=='GET')return $this->json(null,405,'METHOD_NOT_ALLOWED','请求方法不支持');
        if($request->get())return $this->json(null,422,'VALIDATION','账户列表不接受查询参数');
        if(!$this->adminActor($request,'ORDER_STATISTICS'))return $this->lastError;
        return $this->json((new \app\support\AdminOrderTrace($this->store))->owners());
    }
    private function adminOrderTraceSalespeople($request,string $method)
    {
        if($method!=='GET')return $this->json(null,405,'METHOD_NOT_ALLOWED','请求方法不支持');
        if(!$this->adminActor($request,'ORDER_STATISTICS'))return $this->lastError;
        return $this->json((new \app\support\AdminOrderTrace($this->store))->salespeople($request->get()));
    }
    private function adminOrderTraceSearch($request,string $method)
    {
        if($method!=='POST')return $this->json(null,405,'METHOD_NOT_ALLOWED','请求方法不支持');
        if($request->get())return $this->json(null,422,'VALIDATION','单据查找不接受查询参数');
        if(!$this->adminActor($request,'ORDER_STATISTICS'))return $this->lastError;
        return $this->json((new \app\support\AdminOrderTrace($this->store))->search($this->input($request)));
    }
    private function adminOrderTraceDetail($request,string $method,string $orderId)
    {
        if($method!=='GET')return $this->json(null,405,'METHOD_NOT_ALLOWED','请求方法不支持');
        if(!$this->adminActor($request,'ORDER_STATISTICS'))return $this->lastError;
        return $this->json((new \app\support\AdminOrderTrace($this->store))->detail($request->get(),$orderId));
    }
    private function adminDailyTaskActivity($request,string $method)
    {
        if($method!=='GET')return $this->json(null,405,'METHOD_NOT_ALLOWED','请求方法不支持');
        if(!$this->adminActor($request,'ORDER_STATISTICS'))return $this->lastError;
        return $this->json((new \app\support\AdminDailyTaskActivity($this->store))->read($request->get()));
    }
    private function adminIssueOverview($request)
    {
        $store=$this->adminReadStore($request,'ADMIN_ISSUES');
        if($request->get())return $this->json(null,422,'VALIDATION','开奖管理只接受无参数读取');
        return $this->json((new \app\support\AdminIssueOverview($store))->read());
    }
    private function adminModuleSnapshot($request)
    {
        $module = $request->get('module');
        if (!is_string($module) || $module === '') return $this->json(null,422,'VALIDATION','后台模块参数无效');
        $store=$module==='data-center'?$this->adminReadStore($request,'ADMIN_DATA_CENTER'):$this->store;
        if($module!=='data-center'&&!$this->adminActor($request, 'ADMIN_'.strtoupper(str_replace('-', '_', $module)))) return $this->lastError;
        if (array_diff(array_keys($request->get()), ['module'])) return $this->json(null,422,'VALIDATION','模块快照只接受 module 参数');
        return $this->json((new \app\support\AdminModuleSnapshot($store))->read($module));
    }
    private function adminReadStore($request,string $permission): JsonStore
    {
        if($request->get('accountingGrantId')!==null&&$request->get('accountingGrantId')!=='')throw new \app\support\AccountException('FORBIDDEN','该账本授权尚未配置',403);
        if(str_starts_with((string)parse_url($request->uri(),PHP_URL_PATH),'/api/accounting-access/public/')){
            $scope=substr($permission,6);$guest=(new AccountingAccess($this->store))->session((string)$request->cookie('dfh_ledger'));
            if(!$guest)throw new \app\support\AccountException('AUTH_REQUIRED','财务授权已失效',401);
            if(!in_array($scope,$guest['scopes']??[],true))throw new \app\support\AccountException('FORBIDDEN','当前会话无此模块权限',403);return $this->store;
        }
        $store=new \app\support\AdminScopedReadStore($this->store,(string)$request->cookie('dfh_admin'),$permission);$store->read();return $store;
    }
    private function adminDashboard($request)
    {
        return $this->json((new \app\support\AdminFinance($this->adminReadStore($request,'ADMIN_OVERVIEW')))->dashboard());
    }
    private function adminAudit($request)
    {
        $store=$this->adminReadStore($request,'ADMIN_AUDIT');
        $defaultSize = str_contains($request->uri(), '/audit-logs') ? 50 : 20;
        return $this->json((new \app\support\AdminAuditLog($store))->read($request->get(), $defaultSize));
    }
    private function adminMembers($request)
    {
        return $this->json((new \app\support\AdminFinance($this->adminReadStore($request,'ADMIN_MEMBERS')))->members($request->get()));
    }
    private function adminPayments($request)
    {
        return $this->json((new \app\support\AdminFinance($this->adminReadStore($request,'ADMIN_PAYMENTS')))->payments($request->get()));
    }
    private function walletMutation($request,string $memberId,string $action)
    {
        $actor=$this->adminActor($request,'MEMBERS');if(!$actor)return $this->lastError;
        $result=(new \app\support\AdminFinance($this->store))->wallet($memberId,$action,$this->input($request),$actor['login'],(string)$request->header('idempotency-key'));
        return $this->json($result,isset($result['replayed'])?200:201);
    }
    private function forbidden(string $message){return $this->json(null,403,'FORBIDDEN',$message);}
    private function token($request): ?string { $auth=(string)$request->header('authorization');if(str_starts_with($auth,'Bearer '))return substr($auth,7);$cookie=(string)$request->cookie('dfh_session');return $cookie?:null; }
    private function session($request): ?array {return $this->auth->session($this->token($request)??'');}
    private function input($request): array { $data=$request->post();if(is_array($data)&&$data)return $data;$raw=$request->rawBody();$data=json_decode($raw?:'',true);return is_array($data)?$data:[]; }
    private function json($data, int $status=200, ?string $code=null, ?string $message=null, array $headers=[])
    { $payload=['code'=>$code===null?'0':$code,'message'=>$message??'ok','data'=>$data];$headers=array_merge(['Content-Type'=>'application/json; charset=utf-8','Cache-Control'=>'no-store'],$headers);return response(json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),$status,$headers); }
    private static function choose(int $n,int $k): int {if($k<0||$n<$k)return 0;$r=1;for($i=1;$i<=$k;$i++)$r=(int)round($r*($n-$i+1)/$i);return $r;}
}
