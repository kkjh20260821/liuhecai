<?php
namespace app\support;

/** Private feedback threads. Every mutation, receipt and version check shares the store transaction. */
final class FeedbackService
{
    public const STATUSES = ['OPEN', 'PROCESSING', 'CONFIRM', 'CLOSED', 'ADMIN_CLOSED'];
    public const CATEGORIES = ['PROBLEM', 'SUGGESTION', 'OTHER'];
    private const MAX_FILE = 5 * 1024 * 1024;

    public function __construct(private JsonStore $store) {}

    public static function upgrade(array $state): array
    {
        $state['feedback'] ??= [];
        $state['feedbackFiles'] ??= [];
        $state['feedbackReceipts'] ??= [];
        $state['feedbackRevision'] ??= 0;
        $identity = $state['identity'] ?? [];
        $statusMap = ['待处理'=>'OPEN', '处理中'=>'PROCESSING', '待我确认'=>'CONFIRM', '已解决'=>'CLOSED', '已关闭'=>'ADMIN_CLOSED'];
        $categoryMap = ['问题反馈'=>'PROBLEM', '功能建议'=>'SUGGESTION', '其他'=>'OTHER', '其他问题'=>'OTHER'];
        foreach ($state['feedback'] as &$ticket) {
            if (($ticket['schemaVersion'] ?? 0) >= 1) continue;
            $ticket['ownerAccountId'] ??= $identity['id'] ?? 'demo-account';
            $ticket['ownerUsername'] ??= $identity['login'] ?? (getenv('DEMO_LOGIN') ?: 'demo@example.test');
            $ticket['ownerName'] ??= $identity['displayName'] ?? '演示账号';
            $ticket['assignedAdmin'] ??= getenv('DEMO_ADMIN_LOGIN') ?: 'admin@example.test';
            $ticket['adminName'] ??= '管理员';
            $ticket['status'] = $statusMap[$ticket['status'] ?? ''] ?? ($ticket['status'] ?? 'OPEN');
            $ticket['category'] = $categoryMap[$ticket['category'] ?? ''] ?? ($ticket['category'] ?? 'OTHER');
            $ticket['createdAt'] ??= $ticket['updatedAt'] ?? self::now();
            $ticket['updatedAt'] ??= $ticket['createdAt'];
            $messages = [['id'=>$ticket['id'].'_initial', 'kind'=>'MESSAGE', 'side'=>'USER', 'actorName'=>$ticket['ownerName'],
                'body'=>$ticket['body'] ?? '', 'createdAt'=>$ticket['createdAt'], 'attachments'=>[]]];
            foreach ($ticket['messages'] ?? [] as $index=>$message) {
                // Retain legacy fields as well as their normalized equivalents.
                $messages[] = $message + ['id'=>$ticket['id'].'_legacy_'.$index, 'kind'=>'MESSAGE',
                    'side'=>($message['author'] ?? '我') === '管理员' ? 'ADMIN' : 'USER',
                    'actorName'=>$message['author'] ?? $ticket['ownerName'], 'createdAt'=>$ticket['updatedAt'], 'attachments'=>[]];
            }
            $ticket['messages'] = $messages;
            $ticket['version'] = max(count($messages), (int)($ticket['version'] ?? 1));
            $ticket['organizationVersion'] ??= 1;
            $ticket['readVersions'] ??= [];
            $ticket['archivedAt'] ??= null;
            $ticket['deletedAt'] ??= null;
            $ticket['schemaVersion'] = 1;
        }
        unset($ticket);
        return $state;
    }

    private static function now(): string { return gmdate('Y-m-d\TH:i:s\Z'); }
    private static function actorKey(array $actor): string { return $actor['kind'].':'.$actor['id']; }
    private static function visible(array $ticket, array $actor): bool
    {
        return empty($ticket['deletedAt']) && ($actor['kind'] === 'admin'
            ? $ticket['assignedAdmin'] === $actor['id'] : $ticket['ownerAccountId'] === $actor['id']);
    }
    private static function index(array $state, string $id, array $actor): int
    {
        foreach ($state['feedback'] as $index=>$ticket) if ($ticket['id'] === $id && self::visible($ticket, $actor)) return $index;
        throw new FeedbackException('FEEDBACK_NOT_FOUND', '反馈不存在或无权查看', 404);
    }
    private static function thread(array $ticket, array $actor): array
    {
        $last = end($ticket['messages']) ?: [];
        return array_intersect_key($ticket, array_flip(['id','title','category','status','ownerName','ownerUsername','adminName',
            'createdAt','updatedAt','archivedAt','version','organizationVersion'])) + [
            'unread'=>$ticket['version'] > ($ticket['readVersions'][self::actorKey($actor)] ?? 0),
            'latestSide'=>$last['side'] ?? 'USER', 'latestMessage'=>$last['body'] ?? '', 'messageCount'=>count($ticket['messages'])];
    }
    private static function detailFrom(array $ticket, array $actor): array
    {
        return ['thread'=>self::thread($ticket,$actor), 'messages'=>array_map(fn($m)=>array_intersect_key($m,
            array_flip(['id','kind','side','actorName','body','createdAt','attachments'])), $ticket['messages'])];
    }
    public function detail(string $id, array $actor): array
    {
        $state=$this->store->read(); return self::detailFrom($state['feedback'][self::index($state,$id,$actor)],$actor);
    }
    public function overview(array $actor): array
    {
        $counts=['open'=>0,'processing'=>0,'confirm'=>0,'closed'=>0,'adminClosed'=>0];
        $keys=array_combine(self::STATUSES,array_keys($counts));$years=[];$unread=0;$archived=0;
        foreach ($this->store->read()['feedback'] as $ticket) {
            if (!self::visible($ticket,$actor)) continue;
            $year=substr($ticket['createdAt'],0,4);if(ctype_digit($year))$years[$year]=(int)$year;
            if ($ticket['archivedAt']) { $archived++; if($actor['kind']==='admin')continue; }
            $counts[$keys[$ticket['status']]]++;
            if (self::thread($ticket,$actor)['unread']) $unread++;
        }
        rsort($years);
        return ['counts'=>$counts,'unread'=>$unread,'archived'=>$archived,'years'=>array_values($years),
            'recipient'=>$actor['kind']==='user'?['displayName'=>'管理员','username'=>getenv('DEMO_ADMIN_LOGIN')?:'admin@example.test']:null];
    }
    private static function text(mixed $value, string $field, int $max, bool $required=true): string
    {
        if(!is_string($value)||!mb_check_encoding($value,'UTF-8'))throw new \InvalidArgumentException($field.'格式无效');
        $value=trim($value);
        if(($required&&$value==='')||mb_strlen($value)>$max)throw new \InvalidArgumentException($field.'须为'.($required?'1':'0').' 至 '.$max.' 字');
        return $value;
    }
    private static function number(mixed $value, string $field, int $min=1, int $max=PHP_INT_MAX): int
    {
        if(!is_int($value)&&!(is_string($value)&&preg_match('/^[0-9]+$/D',$value)))throw new \InvalidArgumentException($field.'须为整数');
        if($value<$min||$value>$max)throw new \InvalidArgumentException($field.'超出范围');
        return (int)$value;
    }
    private static function boolean(mixed $value, string $field): bool
    {
        if(in_array($value,[true,'true','1',1],true))return true;
        if(in_array($value,[false,'false','0',0,'',null],true))return false;
        throw new \InvalidArgumentException($field.'无效');
    }
    public function listing(array $actor, array $query): array
    {
        $page=self::number($query['page']??1,'页码',1,1000000);
        $size=self::number($query['pageSize']??20,'每页数量',1,100);
        $archived=self::boolean($query['archived']??false,'归档筛选');
        $unread=self::boolean($query['unreadOnly']??false,'未读筛选');
        $keyword=self::text($query['query']??'','搜索词',200,false);
        $status=self::text($query['status']??'','状态',24,false);
        $category=self::text($query['category']??'','类型',24,false);
        $year=self::text($query['year']??'','年份',4,false);
        if($status!==''&&!in_array($status,self::STATUSES,true))throw new \InvalidArgumentException('状态无效');
        if($category!==''&&!in_array($category,self::CATEGORIES,true))throw new \InvalidArgumentException('类型无效');
        if($year!==''&&!preg_match('/^[12][0-9]{3}$/D',$year))throw new \InvalidArgumentException('年份无效');
        $rows=[];
        foreach($this->store->read()['feedback'] as $ticket){
            if(!self::visible($ticket,$actor)||($actor['kind']==='admin'&&(bool)$ticket['archivedAt']!==$archived))continue;
            if($status!==''&&$status!==$ticket['status']||$category!==''&&$category!==$ticket['category']||$year!==''&&substr($ticket['createdAt'],0,4)!==$year)continue;
            $row=self::thread($ticket,$actor);if($unread&&!$row['unread'])continue;
            $haystack=$ticket['title']."\n".implode("\n",array_column($ticket['messages'],'body'));
            if($actor['kind']==='admin')$haystack.="\n".$ticket['ownerName']."\n".$ticket['ownerUsername'];
            if($keyword!==''&&mb_stripos($haystack,$keyword)===false)continue;
            $rows[]=$row;
        }
        usort($rows,fn($a,$b)=>strcmp($b['updatedAt'],$a['updatedAt'])?:strcmp($b['id'],$a['id']));
        return ['items'=>array_slice($rows,($page-1)*$size,$size),'total'=>count($rows),'page'=>$page,'pageSize'=>$size];
    }
    public function events(array $actor): array
    {
        // A scoped opaque revision avoids exposing updates to another account's private threads.
        $rows=[];
        foreach($this->store->read()['feedback'] as $ticket)if(self::visible($ticket,$actor))$rows[]=[$ticket['id'],$ticket['version'],$ticket['organizationVersion'],$ticket['readVersions'][self::actorKey($actor)]??0];
        return ['revision'=>hash('sha256',json_encode($rows))];
    }
    private static function version(array $ticket,array $input): void
    {
        if(self::number($input['version']??null,'工单版本')!==$ticket['version'])throw new FeedbackException('FEEDBACK_CHANGED','反馈已有更新，请刷新后重试');
    }
    private static function receipts(array $state,array $actor,array $input,string $operation): array
    {
        $requestId=$input['requestId']??null;
        if(!is_string($requestId)||!preg_match('/^[A-Za-z0-9_-]{8,100}$/D',$requestId))throw new \InvalidArgumentException('请求 ID 格式无效');
        $key=hash('sha256',self::actorKey($actor).'|'.$requestId);
        $hash=hash('sha256',$operation.'|'.json_encode($input,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
        $receipt=$state['feedbackReceipts'][$key]??null;
        if($receipt&&$receipt['hash']!==$hash)throw new FeedbackException('FEEDBACK_REQUEST_CONFLICT','请求 ID 已用于其他内容');
        return [$key,$hash,$receipt];
    }
    private static function storage(): string
    {
        $path=getenv('DFH_FEEDBACK_STORAGE')?:dirname(__DIR__,2).'/storage/feedback-attachments';
        if(!is_dir($path)&&!mkdir($path,0700,true)&&!is_dir($path))throw new \RuntimeException('附件目录不可用');
        return $path;
    }
    private static function attachments(mixed $items): array
    {
        if(!is_array($items)||!array_is_list($items)||count($items)>3)throw new \InvalidArgumentException('最多上传 3 张截图');
        $files=[];
        foreach($items as $item){
            if(!is_array($item))throw new \InvalidArgumentException('截图格式无效');
            $name=self::text($item['name']??null,'文件名',160);
            if(preg_match('/[\x00-\x1f\x7f\/\\\\]/u',$name))throw new \InvalidArgumentException('文件名包含无效字符');
            $type=$item['contentType']??null;$data=$item['data']??null;
            if(!in_array($type,['image/png','image/jpeg','image/webp'],true)||!is_string($data))throw new \InvalidArgumentException('仅支持 PNG、JPEG、WebP 截图');
            if(strlen($data)>4*(int)ceil(self::MAX_FILE/3))throw new \InvalidArgumentException('每张截图不能超过 5 MB');
            $bytes=base64_decode($data,true);
            if($bytes===false||$bytes===''||strlen($bytes)>self::MAX_FILE||base64_encode($bytes)!==$data)throw new \InvalidArgumentException('截图内容或大小无效');
            $info=@getimagesizefromstring($bytes);
            if(!$info||($info['mime']??'')!==$type||(new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes)!==$type||$info[0]*$info[1]>40000000)throw new \InvalidArgumentException('截图内容与类型不符或尺寸过大');
            $files[]=['name'=>$name,'contentType'=>$type,'bytes'=>$bytes,'size'=>strlen($bytes),'sha256'=>hash('sha256',$bytes)];
        }
        return $files;
    }
    private static function saveFiles(array &$state,array $files,string $ticketId,array &$written): array
    {
        $public=[];
        foreach($files as $file){
            $id=bin2hex(random_bytes(16));$path=self::storage().DIRECTORY_SEPARATOR.$id;
            $fp=fopen($path,'xb');if(!$fp)throw new \RuntimeException('无法保存截图');
            $written[]=$path;
            try{if(fwrite($fp,$file['bytes'])!==$file['size'])throw new \RuntimeException('截图写入不完整');}finally{fclose($fp);}
            chmod($path,0600);unset($file['bytes']);
            $state['feedbackFiles'][$id]=$file+['id'=>$id,'ticketId'=>$ticketId];
            $public[]=['id'=>$id,'name'=>$file['name'],'contentType'=>$file['contentType'],'size'=>$file['size']];
        }
        return $public;
    }
    private static function message(array &$ticket,array $actor,string $body,string $kind,array $attachments=[]): void
    {
        $ticket['messages'][]=['id'=>'msg_'.bin2hex(random_bytes(12)),'kind'=>$kind,'side'=>strtoupper($actor['kind']),
            'actorName'=>$actor['name'],'body'=>$body,'createdAt'=>self::now(),'attachments'=>$attachments];
        $ticket['version']++;$ticket['updatedAt']=self::now();$ticket['readVersions'][self::actorKey($actor)]=$ticket['version'];
    }
    public function create(array $actor,array $input): array
    {
        if($actor['kind']!=='user')throw new FeedbackException('FORBIDDEN','只有业务账户可发起反馈',403);
        $title=self::text($input['title']??null,'标题',60);$body=self::text($input['body']??null,'详细描述',1200);
        $category=$input['category']??null;if(!in_array($category,self::CATEGORIES,true))throw new \InvalidArgumentException('反馈类型无效');
        $files=self::attachments($input['attachments']??[]);$written=[];$result=[];
        try{
            $this->store->update(function(array $s)use($actor,$input,$title,$body,$category,$files,&$written,&$result){
                [$key,$hash,$receipt]=self::receipts($s,$actor,$input,'create');
                if($receipt){$ticket=$s['feedback'][self::index($s,$receipt['ticketId'],$actor)];$result=self::detailFrom($ticket,$actor);return $s;}
                $id='fb_'.bin2hex(random_bytes(12));$now=self::now();
                $ticket=['id'=>$id,'title'=>$title,'body'=>$body,'category'=>$category,'status'=>'OPEN','schemaVersion'=>1,
                    'ownerAccountId'=>$actor['id'],'ownerName'=>$actor['name'],'ownerUsername'=>$actor['login'],
                    'assignedAdmin'=>getenv('DEMO_ADMIN_LOGIN')?:'admin@example.test','adminName'=>'管理员',
                    'createdAt'=>$now,'updatedAt'=>$now,'archivedAt'=>null,'deletedAt'=>null,'version'=>0,'organizationVersion'=>1,'readVersions'=>[],'messages'=>[]];
                self::message($ticket,$actor,$body,'MESSAGE',self::saveFiles($s,$files,$id,$written));
                $s['feedback'][]=$ticket;$s['feedbackRevision']++;
                $s['feedbackReceipts'][$key]=['hash'=>$hash,'ticketId'=>$id];$result=self::detailFrom($ticket,$actor);return $s;
            });
        }catch(\Throwable $e){foreach($written as $path)if(is_file($path))unlink($path);throw $e;}
        return $result;
    }
    public function reply(string $id,array $actor,array $input): array
    {
        $files=self::attachments($input['attachments']??[]);$body=self::text($input['body']??'','回复',1200);
        if(isset($input['markProcessed'])&&!is_bool($input['markProcessed']))throw new \InvalidArgumentException('处理标记无效');
        $processed=$input['markProcessed']??false;
        if($processed&&$actor['kind']!=='admin')throw new FeedbackException('FORBIDDEN','只有管理员可标记处理完成',403);
        $written=[];$result=[];
        try{
            $this->store->update(function(array $s)use($id,$actor,$input,$files,$body,$processed,&$written,&$result){
                $index=self::index($s,$id,$actor);[$key,$hash,$receipt]=self::receipts($s,$actor,$input,'reply:'.$id);
                $ticket=&$s['feedback'][$index];
                if($receipt){$result=self::detailFrom($ticket,$actor);return $s;}
                self::version($ticket,$input);
                if(in_array($ticket['status'],['CLOSED','ADMIN_CLOSED'],true))throw new FeedbackException('FEEDBACK_CLOSED','工单已结束，请先重新打开');
                if($processed)$ticket['status']='CONFIRM';
                elseif($actor['kind']==='admin'||$ticket['status']==='CONFIRM')$ticket['status']='PROCESSING';
                self::message($ticket,$actor,$body,$processed?'PROCESSED':'MESSAGE',self::saveFiles($s,$files,$id,$written));
                $s['feedbackReceipts'][$key]=['hash'=>$hash,'ticketId'=>$id];$s['feedbackRevision']++;
                $result=self::detailFrom($ticket,$actor);return $s;
            });
        }catch(\Throwable $e){foreach($written as $path)if(is_file($path))unlink($path);throw $e;}
        return $result;
    }
    public function action(string $id,array $actor,array $input): array
    {
        $action=$input['action']??null;
        if(!in_array($action,['START','RESOLVE','REOPEN','ADMIN_CLOSE','ADMIN_REOPEN'],true))throw new \InvalidArgumentException('工单操作无效');
        $isAdmin=$actor['kind']==='admin';
        if($isAdmin!==in_array($action,['START','ADMIN_CLOSE','ADMIN_REOPEN'],true))throw new FeedbackException('FORBIDDEN','无权执行此操作',403);
        $reason=$action==='ADMIN_CLOSE'?self::text($input['reason']??null,'关闭原因',300):'';$result=[];
        $this->store->update(function(array $s)use($id,$actor,$input,$action,$reason,&$result){
            $index=self::index($s,$id,$actor);[$key,$hash,$receipt]=self::receipts($s,$actor,$input,'action:'.$id);
            $ticket=&$s['feedback'][$index];if($receipt){$result=self::detailFrom($ticket,$actor);return $s;}
            self::version($ticket,$input);
            $required=['START'=>'OPEN','RESOLVE'=>'CONFIRM','REOPEN'=>'CLOSED','ADMIN_REOPEN'=>'ADMIN_CLOSED'];
            if($action==='ADMIN_CLOSE'?$ticket['status']==='ADMIN_CLOSED':$ticket['status']!==$required[$action])throw new FeedbackException('FEEDBACK_INVALID_STATE','当前状态不能执行此操作');
            $ticket['status']=match($action){'RESOLVE'=>'CLOSED','ADMIN_CLOSE'=>'ADMIN_CLOSED',default=>'PROCESSING'};
            // Archival is an administrator list organization, not loss of the user's conversation.
            if($ticket['archivedAt']&&$ticket['status']==='PROCESSING'){$ticket['archivedAt']=null;$ticket['organizationVersion']++;}
            $body=match($action){'START'=>'管理员开始处理','RESOLVE'=>'用户确认问题已解决','REOPEN'=>'用户重新打开工单','ADMIN_CLOSE'=>$reason,'ADMIN_REOPEN'=>'管理员重新打开工单'};
            self::message($ticket,$actor,$body,$action);$s['feedbackRevision']++;
            $s['feedbackReceipts'][$key]=['hash'=>$hash,'ticketId'=>$id];$result=self::detailFrom($ticket,$actor);return $s;
        });return $result;
    }
    public function read(string $id,array $actor,array $input): array
    {
        $version=self::number($input['version']??null,'已读版本',0);$result=[];
        $this->store->update(function(array $s)use($id,$actor,$version,&$result){
            $index=self::index($s,$id,$actor);$ticket=&$s['feedback'][$index];
            if($version>$ticket['version'])throw new FeedbackException('FEEDBACK_CHANGED','已读版本超出工单当前版本');
            $key=self::actorKey($actor);$ticket['readVersions'][$key]=max($ticket['readVersions'][$key]??0,$version);
            $result=['read'=>true,'version'=>$ticket['readVersions'][$key]];return $s;
        });return $result;
    }
    public function organize(array $actor,array $input): array
    {
        if($actor['kind']!=='admin')throw new FeedbackException('FORBIDDEN','仅管理员可整理工单',403);
        $action=$input['action']??null;$items=$input['items']??null;
        if(!in_array($action,['ARCHIVE','UNARCHIVE','DELETE'],true)||!is_array($items)||!array_is_list($items)||!count($items)||count($items)>100)throw new \InvalidArgumentException('整理操作或选择数量无效');
        $result=[];
        $this->store->update(function(array $s)use($actor,$input,$action,$items,&$result){
            [$key,$hash,$receipt]=self::receipts($s,$actor,$input,'organize');
            if($receipt){$result=$receipt['result'];return $s;}
            $indices=[];
            foreach($items as $item){
                if(!is_array($item)||!is_string($item['id']??null))throw new \InvalidArgumentException('工单选择无效');
                $index=self::index($s,$item['id'],$actor);$ticket=$s['feedback'][$index];
                if(in_array($index,$indices,true))throw new \InvalidArgumentException('不能重复选择工单');
                self::version($ticket,$item);
                if(self::number($item['organizationVersion']??null,'整理版本')!==$ticket['organizationVersion'])throw new FeedbackException('FEEDBACK_ORGANIZATION_CHANGED','工单整理状态已改变，请刷新');
                if($action==='ARCHIVE'&&($ticket['archivedAt']||!in_array($ticket['status'],['CLOSED','ADMIN_CLOSED'],true)))throw new FeedbackException('FEEDBACK_ARCHIVE_ACTIVE','仅可归档已结束的未归档工单');
                if($action!=='ARCHIVE'&&!$ticket['archivedAt'])throw new FeedbackException($action==='DELETE'?'FEEDBACK_DELETE_NOT_ARCHIVED':'FEEDBACK_ORGANIZATION_CHANGED','请先归档工单');
                $indices[]=$index;
            }
            foreach($indices as $index){
                $ticket=&$s['feedback'][$index];$ticket['organizationVersion']++;
                if($action==='DELETE')$ticket['deletedAt']=self::now();else $ticket['archivedAt']=$action==='ARCHIVE'?self::now():null;
                $s['adminAudit'][]=['id'=>'audit_'.bin2hex(random_bytes(12)),'actor'=>$actor['id'],'action'=>'FEEDBACK_'.$action,'entityId'=>$ticket['id'],'createdAt'=>self::now()];unset($ticket);
            }
            $s['feedbackRevision']++;$result=['affected'=>count($indices)];
            $s['feedbackReceipts'][$key]=['hash'=>$hash,'result'=>$result];return $s;
        });return $result;
    }
    public function attachment(string $id,array $actor): array
    {
        $s=$this->store->read();$file=$s['feedbackFiles'][$id]??null;
        if(!$file||!preg_match('/^[a-f0-9]{32}$/D',$id))throw new FeedbackException('FEEDBACK_NOT_FOUND','截图不存在',404);
        self::index($s,$file['ticketId'],$actor);
        $path=self::storage().DIRECTORY_SEPARATOR.$id;
        if(!is_file($path))throw new FeedbackException('FEEDBACK_NOT_FOUND','截图文件不可用',404);
        $bytes=file_get_contents($path);
        if($bytes===false||!hash_equals($file['sha256'],hash('sha256',$bytes)))throw new \RuntimeException('截图文件完整性校验失败');
        return $file+['bytes'=>$bytes];
    }
}
