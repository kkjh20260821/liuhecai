<?php
namespace app\support;

/** Bounded telemetry retention on the background process, never on an HTTP request. */
final class JsonRetentionService
{
    private float $lastChecked=0;
    public function __construct(private JsonStore $store) {}
    public function tick():void
    {
        $now=microtime(true);if($now-$this->lastChecked<3600)return;
        $bodyPath=WechatInboxBodyStore::pathFor($this->store);
        $before=$this->store->read();$trimmed=WechatInboxBodyStore::compactState(self::pruneState($before,(int)$now),$bodyPath);
        if($trimmed!==$before)$this->store->update(static fn(array $state):array=>WechatInboxBodyStore::compactState(self::pruneState($state,(int)$now),$bodyPath));
        $this->lastChecked=$now;
    }

    public static function pruneState(array $state,int $now):array
    {
        $state=ClientDiagnostics::pruneState($state,$now);
        if(!is_array($state['currentDocumentCache']??null))return $state;
        $cache=array_filter($state['currentDocumentCache'],static fn($row)=>is_array($row)&&(strtotime((string)($row['createdAt']??''))?:0)>=$now-7*86400);
        uasort($cache,static fn($a,$b)=>strcmp((string)($a['createdAt']??''),(string)($b['createdAt']??'')));
        $state['currentDocumentCache']=array_slice($cache,-2000,null,true);
        return $state;
    }
}
