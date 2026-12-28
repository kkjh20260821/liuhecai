<?php
namespace app\support;

/** One-row-per-account scheduler for durable, pre-parsed WeChat receipts. */
final class WechatAutoSubmitWorker
{
    public function __construct(private JsonStore $root) {}
    public function tick():void
    {
        if(getenv('QUICK_WORKER_ENABLED')==='false')return;
        $root=$this->root->read();$primary=AccountDirectory::primary($root)['id'];
        foreach(AccountDirectory::all($root) as $owner=>$identity){
            $business=$owner===$primary?$root:($root['accountBusiness'][$owner]??[]);
            foreach($business['wechatInbox']??[] as $id=>$row){
                if(!is_array($row)||empty($row['automaticQueued'])||($row['status']??null)!=='QUEUED'||($row['taskId']??null)!==null)continue;
                $snapshot=AccountStore::snapshot($root,(string)$owner,WechatInboxBodyStore::pathFor($this->root));
                (new WechatInboxService(new AccountStore($this->root,(string)$owner,true),(string)$owner))->processAutomatic((string)$id,$snapshot);
                break;
            }
        }
    }
}
