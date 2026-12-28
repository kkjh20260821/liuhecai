<?php
namespace app\support;

/** Durable case leases and deterministic QuickTask IDs prevent duplicate recording. */
final class ImageOcrWorker
{
    private ?ImageOcrEngine $engine=null;
    private ?array $claim=null;
    public function __construct(private JsonStore $root) {}

    private static function stamp(array &$row,string $status,?string $error=null): void
    { $row['status']=$status;$row['errorMessage']=$error;$row['updatedAt']=date(DATE_ATOM); }

    public function tick(): void
    {
        if($this->engine&&$this->claim){
            try{
                $result=$this->engine->poll();if($result===null)return;
                $this->finish($result,null);
            }catch(\Throwable $e){$this->finish(null,$e->getMessage());}
            finally{if($this->claim===null){$this->engine=null;}}
        }
        if(RecordingStatus::rejection()!==null)return;
        $rootSnapshot=$this->root->read();
        foreach(AccountDirectory::all($rootSnapshot) as $account){
            $owner=(string)$account['id'];$store=new AccountStore($this->root,$owner,true);$snapshot=AccountStore::snapshot($rootSnapshot,$owner,WechatInboxBodyStore::pathFor($this->root));
            $candidates=array_filter($snapshot['quickImageCases']??[],static fn($row)=>in_array($row['status']??null,['OCR_QUEUED','OCR_PROCESSING'],true));
            if(!$candidates)continue;
            foreach($candidates as $row){
                if(IssueDeletionGuard::freezesRecord($snapshot,$owner,$row))continue;
                if(($row['ocrPhase']??null)==='RECORDING'){$this->record($store,$owner,$row['id']);continue;}
                if(!ImageOcrEngine::configured())continue;
                if(($row['leaseUntil']??0)>time())continue;
                $claim=null;$token=bin2hex(random_bytes(16));
                $store->update(function($state)use($row,$token,&$claim){
                    if(!isset($state['quickImageCases'][$row['id']])||IssueDeletionGuard::freezesRecord($state,$state['_account']['id'],$state['quickImageCases'][$row['id']]))return $state;
                    $case=&$state['quickImageCases'][$row['id']];
                    if(!is_array($case)||!in_array($case['status'],['OCR_QUEUED','OCR_PROCESSING'],true)||($case['leaseUntil']??0)>time())return $state;
                    try{AccountDirectory::writable($state['_account']);MembershipEntitlements::assertSnapshotFeature($state,'IMAGE_BET');MembershipEntitlements::assertSnapshotFeature($state,'AUTO_PROCESS');}
                    catch(\Throwable $e){self::stamp($case,'OCR_FAILED',$e->getMessage());return $state;}
                    self::stamp($case,'OCR_PROCESSING');$case['ocrPhase']='OCR';$case['leaseToken']=$token;$case['leaseUntil']=time()+60;$claim=$case;
                    return $state;
                });
                if(!$claim)continue;
                $this->claim=['owner'=>$owner,'id'=>$claim['id'],'token'=>$token];$this->engine=new ImageOcrEngine();
                try{$this->engine->start($claim['filePath']);}catch(\Throwable $e){$this->finish(null,$e->getMessage());$this->engine=null;}
                return;
            }
        }
    }

    private function finish(?array $result,?string $error): void
    {
        $claim=$this->claim;if(!$claim)return;
        (new AccountStore($this->root,$claim['owner'],true))->update(function($state)use($claim,$result,$error){
            if(!isset($state['quickImageCases'][$claim['id']])||IssueDeletionGuard::freezesRecord($state,$claim['owner'],$state['quickImageCases'][$claim['id']]))return $state;
            $case=&$state['quickImageCases'][$claim['id']];
            if(!is_array($case)||($case['leaseToken']??null)!==$claim['token'])return $state;
            unset($case['leaseToken'],$case['leaseUntil']);
            if($error!==null){self::stamp($case,'OCR_FAILED',$error);return $state;}
            $case['ocrText']=$result['text'];$case['ocrRawText']=$result['rawText']??$result['text'];$case['ocrEngine']=$result['engine'];$case['ocrLanguage']=$result['language']??null;
            if(trim($case['ocrText'])===''){self::stamp($case,'REVIEW_REQUIRED','未识别到文字，请对照原图手工核对');return $state;}
            $case['ocrPhase']='RECORDING';self::stamp($case,'OCR_PROCESSING');return $state;
        });
        $this->claim=null;
    }

    private function record(AccountStore $store,string $owner,string $id): void
    {
        if(RecordingStatus::rejection()!==null)return;
        $row=$store->read()['quickImageCases'][$id]??null;if(!$row||($row['ocrPhase']??null)!=='RECORDING')return;
        if(IssueDeletionGuard::freezesRecord($store->read(),$owner,$row))return;
        $tasks=new QuickTaskService($store);$taskId='image_'.$id.'_'.($row['ocrAttempt']??0);
        try{
            $snapshot=$store->read();AccountDirectory::writable($snapshot['_account']);
            MembershipEntitlements::assertSnapshotFeature($snapshot,'IMAGE_BET');MembershipEntitlements::assertSnapshotFeature($snapshot,'AUTO_PROCESS');
            $task=$tasks->enqueue($owner,['taskId'=>$taskId,'sourceBatchId'=>$taskId,'rawText'=>$row['ocrText'],
                'salespersonId'=>$row['salespersonId'],'sourceLotteryCode'=>$row['fallbackLotteryCode'],'fallbackLotteryCode'=>$row['fallbackLotteryCode'],
                'sourceIssueNumber'=>$row['sourceIssueNumber'],'autoRegionDetect'=>true]+(isset($row['repairTraceCheck'])?['sourceTraceCheck'=>$row['repairTraceCheck']]:[]));
            if(!in_array($task['status'],['SUCCESS','FAILED','CANCELLED'],true))return;
            $store->update(function($state)use($id,$task){
                if(!isset($state['quickImageCases'][$id])||IssueDeletionGuard::freezesRecord($state,$state['_account']['id'],$state['quickImageCases'][$id]))return $state;
                $case=&$state['quickImageCases'][$id];if(($case['ocrPhase']??null)!=='RECORDING')return $state;
                $case['taskId']=$task['taskId'];$case['orderId']=$task['orderId'];$case['orderIds']=$task['orderIds'];
                self::stamp($case,$task['status']==='SUCCESS'?'RESOLVED':'REVIEW_REQUIRED',$task['errorMessage']);$case['ocrPhase']='DONE';return $state;
            });
        }catch(\Throwable $e){
            $store->update(function($state)use($id,$e){if(!isset($state['quickImageCases'][$id])||IssueDeletionGuard::freezesRecord($state,$state['_account']['id'],$state['quickImageCases'][$id]))return $state;$case=&$state['quickImageCases'][$id];if(($case['ocrPhase']??null)==='RECORDING'){self::stamp($case,'REVIEW_REQUIRED',$e->getMessage());$case['ocrPhase']='DONE';}return $state;});
        }
    }
}
