<?php
/** Snapshot the JSON state and SQLite sidecar as a consistent private backup. */
if($argc!==3){fwrite(STDERR,"Usage: php scripts/backup-local-business-state.php <environment.json> <new-backup-directory>\n");exit(2);}
[, $config, $target]=$argv;
try{
    $settings=file_get_contents($config);
    if($settings===false)throw new RuntimeException('Runtime configuration read failed');
    $env=json_decode($settings,true,512,JSON_THROW_ON_ERROR)['environment']??[];
    if(($env['DB_DRIVER']??null)!=='json'||empty($env['DFH_STATE_PATH']))throw new RuntimeException('Expected an explicit JSON state path');
    $path=$env['DFH_STATE_PATH'];$sidecar=($env['DFH_WECHAT_BODY_PATH']??'')?:$path.'.wechat-inbox.sqlite';
    if(file_exists($target)||!mkdir($target,0700))throw new RuntimeException('Backup directory must be new');
    $handle=fopen($path,'rb');if(!$handle)throw new RuntimeException('State read failed');
    $save=static function(string $dst,string $data):void{
        if(file_put_contents($dst,$data)!==strlen($data)||hash_file('sha256',$dst)!==hash('sha256',$data))throw new RuntimeException('Backup file verification failed');
    };
    try{
        if(!flock($handle,LOCK_SH))throw new RuntimeException('State snapshot lock failed');
        $raw=stream_get_contents($handle);$state=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
        if(!is_array($state)||!isset($state['orders']))throw new RuntimeException('Invalid business snapshot');
        $save($target.'/state.json',$raw);
        $save($target.'/environment.json',$settings);
        $counts=['orders'=>0,'wechatReceipts'=>0,'inlineWeChatBodies'=>0,'diagnostics'=>0,'documentRuns'=>count($state['currentDocumentRuns']??[]),'documentCache'=>count($state['currentDocumentCache']??[])];
        foreach(array_merge([$state],array_values($state['accountBusiness']??[])) as $business){
            $counts['orders']+=count($business['orders']??[]);$counts['wechatReceipts']+=count($business['wechatInbox']??[]);
            foreach($business['wechatInbox']??[] as $receipt)if(array_key_exists('content',$receipt)||array_key_exists('raw_xml',$receipt))$counts['inlineWeChatBodies']++;
        }
        foreach($state['clientDiagnostics']??[] as $rows)$counts['diagnostics']+=count($rows);
        $size=['stateBytes'=>strlen($raw),'sqliteBytes'=>0];
        if(is_file($sidecar)){
            $src=new SQLite3($sidecar,SQLITE3_OPEN_READONLY);$src->enableExceptions(true);$src->busyTimeout(5000);
            $dst=new SQLite3($target.'/wechat-inbox.sqlite');$dst->enableExceptions(true);
            try{
                if(!$src->backup($dst)||$dst->querySingle('PRAGMA integrity_check')!=='ok')throw new RuntimeException('WeChat database backup verification failed');
                $counts['sqliteBodies']=(int)$dst->querySingle('SELECT COUNT(*) FROM wechat_message_bodies');
            }finally{$dst->close();$src->close();}
            $size['sqliteBytes']=filesize($target.'/wechat-inbox.sqlite');
        }elseif($counts['wechatReceipts']>$counts['inlineWeChatBodies'])throw new RuntimeException('Referenced WeChat body database is missing');
        $manifest=json_encode($size+$counts+['createdAt'=>gmdate(DATE_ATOM)],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR).PHP_EOL;
        $save($target.'/manifest.json',$manifest);echo $manifest;
    }finally{flock($handle,LOCK_UN);fclose($handle);}
}catch(Throwable $e){fwrite(STDERR,'Business backup failed: '.get_class($e).' / '.$e->getMessage().PHP_EOL);exit(1);}
