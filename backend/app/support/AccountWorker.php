<?php
namespace app\support;

final class AccountWorker
{
    public function __construct(private JsonStore $store) {}
    public function tick(): void
    {
        $root=$this->store->read();
        foreach(AccountDirectory::all($root) as $owner=>$row){
            $snapshot=AccountStore::snapshot($root,(string)$owner,WechatInboxBodyStore::pathFor($this->store));$ready=false;
            foreach($snapshot['quickTasks']??[] as $task){
                if(in_array($task['status']??null,['PENDING','PROCESSING','PREVIEW'],true)&&!IssueDeletionGuard::freezesRecord($snapshot,$task['ownerId'],$task)){$ready=true;break;}
            }
            if($ready)(new QuickTaskService(new AccountStore($this->store,(string)$owner,true)))->tick();
        }
    }
}
