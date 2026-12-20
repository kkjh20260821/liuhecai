<?php
namespace app\support;

/** Announcement content, audience snapshots and receipts commit together. */
final class AnnouncementService
{
    public function __construct(private JsonStore $store,private ?int $clock=null) {}
    private function now(): int { return $this->clock??time(); }
    private function stamp(): string { return gmdate('Y-m-d\TH:i:s\Z',$this->now()); }
    private static function key(array $actor): string { return $actor['kind'].':'.$actor['id']; }
    private static function manage(array $actor): void
    {
        if(($actor['kind']??'')!=='admin'||!in_array('SUPER_ADMIN',$actor['roles']??[],true))throw new AnnouncementException('FORBIDDEN','仅超级管理员可管理公告',403);
    }
    private static function text(mixed $value,string $label,int $max,bool $required=true): string
    {
        if(!is_string($value)||!mb_check_encoding($value,'UTF-8'))throw new \InvalidArgumentException($label.'格式无效');
        $value=trim($value);
        if(($required&&$value==='')||strlen(mb_convert_encoding($value,'UTF-16LE','UTF-8'))/2>$max)throw new \InvalidArgumentException($label.'长度无效');
        return $value;
    }
    private static function page(array $query): int
    {
        $page=$query['page']??1;
        if(!is_scalar($page)||!preg_match('/^[1-9]\d{0,5}$/D',(string)$page))throw new \InvalidArgumentException('页码无效');
        return (int)$page;
    }
    private static function flag(array $query,string $key): bool
    {
        $value=$query[$key]??false;
        if(!in_array($value,[true,false,'true','false','1','0',1,0],true))throw new \InvalidArgumentException('筛选条件无效');
        return in_array($value,[true,'true','1',1],true);
    }
    private static function date(mixed $value,bool $nullable=false): ?string
    {
        if($nullable&&($value===null||$value===''))return null;
        if(!is_string($value)||!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,3})?(?:Z|[+-]\d{2}:\d{2})$/D',$value))throw new \InvalidArgumentException('公告时间须包含时区');
        try{$date=new \DateTimeImmutable($value);}catch(\Exception){throw new \InvalidArgumentException('公告时间无效');}
        $errors=\DateTimeImmutable::getLastErrors();
        if($errors&&($errors['warning_count']||$errors['error_count']))throw new \InvalidArgumentException('公告时间无效');
        return $date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }
    private static function directory(array $state): array
    {
        $admin=getenv('DEMO_ADMIN_LOGIN')?:'admin@example.test';
        $rows=[['id'=>'admin:'.$admin,'username'=>$admin,'displayName'=>'管理员','membershipStatus'=>'','parentId'=>null]];
        foreach(AccountDirectory::all($state) as $identity){
            if(($identity['status']??'ACTIVE')==='DELETED')continue;
            $rows[]=['id'=>'user:'.$identity['id'],'username'=>$identity['login'],'displayName'=>$identity['displayName'],
                'membershipStatus'=>AccountDirectory::expired($identity)?'EXPIRED':(($identity['membershipStatus']??'')==='DEMO'?'':($identity['membershipStatus']??'')),
                'parentId'=>empty($identity['parentId'])?null:'user:'.$identity['parentId']];
        }
        // Explicit account projection only; finance sample members are not login identities.
        foreach($state['announcementDirectory']??[] as $row){
            if(!is_array($row)||!isset($row['id'],$row['username'],$row['displayName']))continue;
            $rows[]=$row+['membershipStatus'=>'','parentId'=>null];
        }
        $unique=[];foreach($rows as $row)$unique[$row['id']]=$row;
        return array_values($unique);
    }
    private static function audienceRows(array $state,array $query): array
    {
        $search=mb_strtolower(self::text($query['query']??'','搜索',120,false));$status=$query['status']??'';
        if(!is_string($status)||!in_array($status,['','TRIAL','PAID','EXPIRED'],true))throw new \InvalidArgumentException('会员状态无效');
        $parent=$query['parent']??null;
        if($parent==='')$parent=null;
        if($parent!==null&&!is_string($parent))throw new \InvalidArgumentException('上级账号无效');
        $rows=self::directory($state);$byId=array_column($rows,null,'id');
        if($parent!==null&&!isset($byId[$parent]))throw new \InvalidArgumentException('上级账号不存在');
        return array_values(array_filter($rows,function($row)use($search,$status,$parent,$byId){
            if($search!==''&&!str_contains(mb_strtolower($row['username'].' '.$row['displayName']),$search))return false;
            if($status!==''&&$row['membershipStatus']!==$status)return false;
            if($parent===null)return true;
            $id=$row['id'];$seen=[];
            while($id!==null&&!isset($seen[$id])){if($id===$parent)return true;$seen[$id]=true;$id=$byId[$id]['parentId']??null;}
            return false;
        }));
    }
    public function recipients(array $actor,array $query): array
    {
        self::manage($actor);$rows=self::audienceRows($this->store->read(),$query);return self::paginate($rows,self::page($query));
    }
    private function active(array $row): bool { return $row['state']==='PUBLISHED'&&strtotime($row['startsAt'])<=$this->now()&&(!$row['endsAt']||strtotime($row['endsAt'])>$this->now()); }
    private function visible(array $row,array $actor): bool
    {
        return $row['state']==='PUBLISHED'&&strtotime($row['startsAt'])<=$this->now()&&($row['audience']==='ALL'||in_array(self::key($actor),$row['recipients'],true));
    }
    private static function get(array $state,string $id): array
    {
        $row=$state['announcements'][$id]??null;
        if(!$row)throw new AnnouncementException('ANNOUNCEMENT_NOT_FOUND','公告不存在或已撤回',404);
        return $row;
    }
    private function readable(array $state,string $id,array $actor,bool $management=false): array
    {
        if($management)self::manage($actor);
        $row=self::get($state,$id);
        if(!$management&&!$this->visible($row,$actor))throw new AnnouncementException('ANNOUNCEMENT_NOT_FOUND','公告不存在或已撤回',404);
        return $row;
    }
    private function row(array $row,array $actor,array $state,bool $management=false): array
    {
        $out=array_diff_key($row,array_flip(['images','recipients','recipientSnapshot']));$out['active']=$this->active($row);
        $receipt=$state['announcementReads'][$row['id']][self::key($actor)]??[];
        $out['readAt']=$receipt['readAt']??null;
        $out['pending']=$out['active']&&($row['reminder']==='LOGIN'?!isset($receipt['sessions'][$actor['session']??'']):!$out['readAt']);
        if($management){
            $recipients=$row['audience']==='ALL'?array_column(self::directory($state),'id'):$row['recipients'];
            $reads=$state['announcementReads'][$row['id']]??[];
            $out['recipientCount']=count($recipients);
            $out['shownCount']=count(array_filter($recipients,fn($key)=>isset($reads[$key]['firstShownAt'])));
            $out['readCount']=count(array_filter($recipients,fn($key)=>isset($reads[$key]['readAt'])));
        }
        return $out;
    }
    private static function paginate(array $rows,int $page): array {return ['items'=>array_slice($rows,($page-1)*20,20),'total'=>count($rows),'page'=>$page,'pageSize'=>20];}
    public function listing(array $actor,array $query,bool $management=false): array
    {
        if($management)self::manage($actor);$state=$this->store->read();$rows=[];$pending=self::flag($query,'pending');
        foreach($state['announcements']??[] as $row){
            if(!$management&&!$this->visible($row,$actor))continue;
            $item=$this->row($row,$actor,$state,$management);
            if(!$management&&$pending&&!$item['pending'])continue;
            unset($item['body']);$rows[]=$item;
        }
        usort($rows,fn($a,$b)=>[$b['publishedAt']??$b['createdAt'],$b['id']]<=>[$a['publishedAt']??$a['createdAt'],$a['id']]);
        $result=self::paginate($rows,self::page($query));
        // The public source list omits pageSize; management tables retain it for controls.
        if(!$management)unset($result['pageSize']);
        return $result;
    }
    private function detailFrom(array $state,array $row,array $actor,bool $management): array
    {
        return ['item'=>$this->row($row,$actor,$state,$management),'images'=>array_map(fn($image)=>array_diff_key($image,['data'=>true]),$row['images']),
            'recipients'=>$management?$row['recipients']:[]];
    }
    public function detail(array $actor,string $id,bool $management=false): array
    {
        $state=$this->store->read();return $this->detailFrom($state,$this->readable($state,$id,$actor,$management),$actor,$management);
    }
    private static function images(mixed $input,array $previous=[]): array
    {
        if(!is_array($input)||!array_is_list($input)||count($input)>6)throw new \InvalidArgumentException('每条公告最多6张图片');
        $images=[];$size=0;$old=array_column($previous,null,'id');
        foreach($input as $image){
            if(!is_array($image))throw new \InvalidArgumentException('图片格式无效');
            if(isset($image['id'])&&!isset($image['data'])){
                if(!is_string($image['id'])||!isset($old[$image['id']]))throw new \InvalidArgumentException('图片不属于此公告');
                $file=$old[$image['id']];
            }else{
                $name=self::text($image['name']??null,'图片名称',160);$type=$image['contentType']??null;$data=$image['data']??null;
                if(!in_array($type,['image/png','image/jpeg'],true)||!is_string($data)||strlen($data)>6990508)throw new \InvalidArgumentException('仅支持单张不超过5 MB的PNG/JPG图片');
                $bytes=base64_decode($data,true);$info=$bytes===false?false:@getimagesizefromstring($bytes);
                if(!$info||strlen($bytes)<1||strlen($bytes)>5242880||($info['mime']??'')!==$type||$info[0]*$info[1]>40000000)throw new \InvalidArgumentException('图片内容或尺寸无效');
                $file=['id'=>'img_'.bin2hex(random_bytes(12)),'name'=>$name,'contentType'=>$type,'size'=>strlen($bytes),'sha256'=>hash('sha256',$bytes),'data'=>base64_encode($bytes)];
            }
            $size+=$file['size'];if($size>15728640)throw new \InvalidArgumentException('图片合计不能超过15 MB');
            if(isset($images[$file['id']]))throw new \InvalidArgumentException('图片重复');$images[$file['id']]=$file;
        }
        return array_values($images);
    }
    private static function revision(array $row,array $input): void
    {
        if(!isset($input['revision'])||!is_int($input['revision'])||$input['revision']!==$row['revision'])throw new AnnouncementException('ANNOUNCEMENT_CHANGED','公告已更新，请重新打开后操作');
    }
    private function mutate(array $actor,string $operation,string $id,array $input,string $requestId,callable $change): array
    {
        self::manage($actor);
        if(!preg_match('/^[A-Za-z0-9_-]{8,100}$/D',$requestId))throw new \InvalidArgumentException('缺少有效请求标识');
        $fingerprint=hash('sha256',json_encode([$operation,$id,$input],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
        $key=hash('sha256',self::key($actor).':'.$requestId);$result=null;
        $this->store->update(function($state)use($actor,$operation,$id,$fingerprint,$key,$change,&$result){
            $saved=$state['announcementRequests'][$key]??null;
            if($saved){if(!hash_equals($saved['fingerprint'],$fingerprint))throw new AnnouncementException('IDEMPOTENCY_CONFLICT','相同请求标识不能用于不同操作');$result=$saved['result'];return $state;}
            $result=$change($state);
            $target=$result['item']['id']??$id;
            $state['announcementRequests'][$key]=['fingerprint'=>$fingerprint,'target'=>$target,'result'=>$result];
            $state['announcementAudit'][]=['announcementId'=>$target,'actor'=>self::key($actor),'action'=>$operation,'at'=>$this->stamp()];
            return $state;
        });
        return $result;
    }
    public function save(array $actor,?string $id,array $input,string $requestId): array
    {
        return $this->mutate($actor,'SAVE',$id??'',$input,$requestId,function(&$state)use($actor,$id,$input){
            $old=$id===null?null:self::get($state,$id);
            if($old){self::revision($old,$input);if($old['state']!=='DRAFT')throw new AnnouncementException('ANNOUNCEMENT_IMMUTABLE','已发布或撤回公告不能直接修改');}
            $title=self::text($input['title']??null,'标题',100);$body=self::text($input['body']??'','正文',20000,false);
            $images=self::images($input['images']??[],$old['images']??[]);
            if($body===''&&!$images)throw new \InvalidArgumentException('正文或图片至少填写一项');
            $kind=$input['kind']??'NORMAL';$audience=$input['audience']??'ALL';$reminder=$input['reminder']??'ONCE';
            if(!in_array($kind,['NORMAL','IMPORTANT','MAINTENANCE'],true)||!in_array($audience,['ALL','SELECTED','FILTER'],true)||!in_array($reminder,['ONCE','LOGIN'],true))throw new \InvalidArgumentException('公告选项无效');
            $starts=self::date($input['startsAt']??null);$ends=self::date($input['endsAt']??null,true);
            if($ends&&strtotime($ends)<=strtotime($starts))throw new \InvalidArgumentException('结束时间须晚于生效时间');
            $recipients=$input['recipients']??[];
            if(!is_array($recipients)||!array_is_list($recipients)||count($recipients)>10000||array_filter($recipients,fn($v)=>!is_string($v)))throw new \InvalidArgumentException('接收名单格式无效');
            $recipients=array_values(array_unique($recipients));
            if($audience==='SELECTED'&&(!$recipients||array_diff($recipients,array_column(self::directory($state),'id'))))throw new \InvalidArgumentException('请选择存在的接收账号');
            $filter=['status'=>$input['filterStatus']??'','parent'=>$input['filterParentId']??null];
            self::audienceRows($state,$filter);
            $row=['id'=>$id??'ann_'.bin2hex(random_bytes(12)),'title'=>$title,'body'=>$body,'images'=>$images,'kind'=>$kind,'audience'=>$audience,'reminder'=>$reminder,
                'startsAt'=>$starts,'endsAt'=>$ends,'filterStatus'=>$filter['status'],'filterParentId'=>$filter['parent'],'recipients'=>$audience==='SELECTED'?$recipients:[],
                'state'=>'DRAFT','revision'=>($old['revision']??0)+1,'createdAt'=>$old['createdAt']??$this->stamp(),'updatedAt'=>$this->stamp(),'publishedAt'=>null];
            $state['announcements'][$row['id']]=$row;return $this->detailFrom($state,$row,$actor,true);
        });
    }
    public function transition(array $actor,string $id,string $operation,array $input,string $requestId): array
    {
        if(!in_array($operation,['publish','withdraw','delete'],true))throw new \InvalidArgumentException('公告操作无效');
        return $this->mutate($actor,strtoupper($operation),$id,$input,$requestId,function(&$state)use($actor,$id,$operation,$input){
            $row=self::get($state,$id);self::revision($row,$input);
            if($operation==='delete'){
                unset($state['announcements'][$id],$state['announcementReads'][$id]);
                $state['announcementRequests']=array_filter($state['announcementRequests']??[],fn($r)=>$r['target']!==$id);
                $state['announcementAudit']=array_values(array_filter($state['announcementAudit']??[],fn($r)=>$r['announcementId']!==$id));
                // Keep only the deletion receipt, with no announcement content or recipient data.
                return ['deleted'=>true,'id'=>$id];
            }
            if($operation==='publish'){
                if($row['state']!=='DRAFT')throw new AnnouncementException('ANNOUNCEMENT_STATE','仅草稿可发布');
                if($row['endsAt']&&strtotime($row['endsAt'])<=$this->now())throw new AnnouncementException('ANNOUNCEMENT_ENDED','结束时间已过，请修改草稿');
                if($row['audience']==='FILTER')$row['recipients']=array_column(self::audienceRows($state,['status'=>$row['filterStatus'],'parent'=>$row['filterParentId']]),'id');
                if($row['audience']==='SELECTED')$row['recipients']=array_values(array_intersect($row['recipients'],array_column(self::directory($state),'id')));
                if($row['audience']!=='ALL'&&!$row['recipients'])throw new AnnouncementException('ANNOUNCEMENT_EMPTY_AUDIENCE','发布范围内没有有效接收账号');
                if($row['audience']!=='ALL')$row['recipientSnapshot']=array_values(array_filter(self::directory($state),fn($person)=>in_array($person['id'],$row['recipients'],true)));
                $row['state']='PUBLISHED';$row['publishedAt']=$this->stamp();
            }else{
                if($row['state']!=='PUBLISHED')throw new AnnouncementException('ANNOUNCEMENT_STATE','仅已发布公告可撤回');
                $row['state']='WITHDRAWN';$row['withdrawnAt']=$this->stamp();
            }
            $row['revision']++;$row['updatedAt']=$this->stamp();$state['announcements'][$id]=$row;
            return $this->detailFrom($state,$row,$actor,true);
        });
    }
    public function acknowledge(array $actor,string $id,bool $read): array
    {
        $result=null;
        $this->store->update(function($state)use($actor,$id,$read,&$result){
            $row=$this->readable($state,$id,$actor);
            if(!$this->active($row))throw new AnnouncementException('ANNOUNCEMENT_ENDED','公告已结束');
            $key=self::key($actor);$receipt=$state['announcementReads'][$id][$key]??[];
            if($read){
                if(empty($actor['session']))throw new AnnouncementException('AUTH_REQUIRED','会话无效',401);
                $receipt['readAt']??=$this->stamp();$receipt['sessions'][$actor['session']]=$this->stamp();
            }else{$receipt['firstShownAt']??=$this->stamp();$receipt['lastShownAt']=$this->stamp();}
            $state['announcementReads'][$id][$key]=$receipt;
            $result=['accepted'=>true,'readAt'=>$receipt['readAt']??null];return $state;
        });return $result;
    }
    public function receipts(array $actor,string $id,array $query): array
    {
        self::manage($actor);$state=$this->store->read();$row=self::get($state,$id);$rows=$row['audience']==='ALL'?self::directory($state):($row['recipientSnapshot']??self::directory($state));$unread=self::flag($query,'unreadOnly');$out=[];
        foreach($rows as $person){
            if($row['audience']!=='ALL'&&!in_array($person['id'],$row['recipients'],true))continue;
            $receipt=$state['announcementReads'][$id][$person['id']]??[];
            if($unread&&isset($receipt['readAt']))continue;
            $out[]=$person+['firstShownAt'=>$receipt['firstShownAt']??null,'lastShownAt'=>$receipt['lastShownAt']??null,'readAt'=>$receipt['readAt']??null];
        }
        return self::paginate($out,self::page($query));
    }
    public function image(array $actor,string $id,string $imageId,bool $management=false): array
    {
        $row=$this->readable($this->store->read(),$id,$actor,$management);
        foreach($row['images'] as $image)if($image['id']===$imageId)return $image;
        throw new AnnouncementException('ANNOUNCEMENT_IMAGE_NOT_FOUND','图片不存在',404);
    }
}
