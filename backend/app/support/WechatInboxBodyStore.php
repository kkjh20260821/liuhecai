<?php
namespace app\support;

/** Durable SQLite sidecar for WeChat message text, kept out of the shared business JSON. */
final class WechatInboxBodyStore
{
    private static array $databases=[];

    public static function pathFor(JsonStore $root):string
    {
        $configured=getenv('DFH_WECHAT_BODY_PATH');
        if(is_string($configured)&&$configured!=='')return $configured;
        return $root instanceof MySqlStore?dirname(__DIR__,2).'/runtime/wechat-inbox.sqlite':$root->path().'.wechat-inbox.sqlite';
    }

    private static function database(?string $path):\SQLite3
    {
        $path??=getenv('DFH_WECHAT_BODY_PATH')?:((getenv('DFH_STATE_PATH')?:dirname(__DIR__,2).'/storage/state.json').'.wechat-inbox.sqlite');
        if(isset(self::$databases[$path]))return self::$databases[$path];
        $directory=dirname($path);
        if(!is_dir($directory)&&!@mkdir($directory,0700,true)&&!is_dir($directory))throw new \RuntimeException('WeChat body storage unavailable');
        $db=new \SQLite3($path,SQLITE3_OPEN_READWRITE|SQLITE3_OPEN_CREATE);$db->enableExceptions(true);$db->busyTimeout(1500);
        if(strtolower((string)$db->querySingle('PRAGMA journal_mode=WAL'))!=='wal')throw new \RuntimeException('WeChat body WAL unavailable');
        $db->exec('PRAGMA synchronous=FULL');
        if((int)$db->querySingle('PRAGMA user_version')<1){
            $db->exec('BEGIN IMMEDIATE');
            try{
                $db->exec("CREATE TABLE IF NOT EXISTS wechat_message_bodies (owner_id TEXT NOT NULL, receipt_id TEXT NOT NULL, payload_digest TEXT NOT NULL, content TEXT NOT NULL, raw_xml TEXT NOT NULL DEFAULT '', created_at INTEGER NOT NULL, PRIMARY KEY(owner_id,receipt_id)) WITHOUT ROWID");
                $info=$db->query('PRAGMA table_info(wechat_message_bodies)');$hasXml=false;while($column=$info->fetchArray(SQLITE3_ASSOC))$hasXml=$hasXml||$column['name']==='raw_xml';$info->finalize();
                if(!$hasXml)$db->exec("ALTER TABLE wechat_message_bodies ADD COLUMN raw_xml TEXT NOT NULL DEFAULT ''");
                $db->exec('PRAGMA user_version=1');$db->exec('COMMIT');
            }catch(\Throwable $e){$db->exec('ROLLBACK');throw $e;}
        }
        return self::$databases[$path]=$db;
    }

    private static function fetch(\SQLite3 $db,string $owner,string $receipt):array|false
    {
        $query=$db->prepare('SELECT payload_digest,content,raw_xml FROM wechat_message_bodies WHERE owner_id=:owner AND receipt_id=:receipt');
        $query->bindValue(':owner',$owner,SQLITE3_TEXT);$query->bindValue(':receipt',$receipt,SQLITE3_TEXT);$result=$query->execute();
        try{return $result->fetchArray(SQLITE3_ASSOC);}finally{$result->finalize();$query->close();}
    }

    public static function put(string $owner,string $receipt,string $digest,string $content,?string $path=null,string $rawXml=''):void
    {
        if($owner===''||!preg_match('/^[a-f0-9]{64}$/D',$receipt)||!preg_match('/^[a-f0-9]{64}$/D',$digest))throw new \InvalidArgumentException('WeChat body identity is invalid');
        $db=self::database($path);$db->exec('BEGIN IMMEDIATE');
        try{
            $row=self::fetch($db,$owner,$receipt);
            if($row!==false){
                if(!hash_equals((string)$row['payload_digest'],$digest)||$row['content']!==$content||($rawXml!==''&&$row['raw_xml']!==''&&$row['raw_xml']!==$rawXml))throw new QuickParseException('相同微信消息 ID 已存在，但消息内容不同','WECHAT_MESSAGE_CONFLICT',409);
                if($rawXml!==''&&$row['raw_xml']===''){
                    $update=$db->prepare('UPDATE wechat_message_bodies SET raw_xml=:xml WHERE owner_id=:owner AND receipt_id=:receipt');$update->bindValue(':xml',$rawXml,SQLITE3_TEXT);$update->bindValue(':owner',$owner,SQLITE3_TEXT);$update->bindValue(':receipt',$receipt,SQLITE3_TEXT);$update->execute()->finalize();$update->close();
                }
            }else{
                $insert=$db->prepare('INSERT INTO wechat_message_bodies(owner_id,receipt_id,payload_digest,content,raw_xml,created_at) VALUES(:owner,:receipt,:digest,:content,:xml,:at)');
                $insert->bindValue(':owner',$owner,SQLITE3_TEXT);$insert->bindValue(':receipt',$receipt,SQLITE3_TEXT);$insert->bindValue(':digest',$digest,SQLITE3_TEXT);$insert->bindValue(':content',$content,SQLITE3_TEXT);$insert->bindValue(':xml',$rawXml,SQLITE3_TEXT);$insert->bindValue(':at',time(),SQLITE3_INTEGER);$insert->execute()->finalize();$insert->close();
            }
            $db->exec('COMMIT');
        }catch(\Throwable $e){$db->exec('ROLLBACK');throw $e;}
    }

    public static function compactState(array $state,?string $path=null):array
    {
        $primary=(string)AccountDirectory::primary($state)['id'];$owners=array_unique(array_merge([$primary],array_keys($state['accountBusiness']??[])));
        foreach($owners as $owner){
            $business=$owner===$primary?$state:($state['accountBusiness'][$owner]??[]);
            foreach($business['wechatInbox']??[] as $id=>$row){
                if(!is_array($row)||(!is_string($row['content']??null)&&!is_string($row['raw_xml']??null)))continue;
                $digest=(string)($row['payloadDigest']??'');if(!preg_match('/^[a-f0-9]{64}$/D',(string)$id)||!preg_match('/^[a-f0-9]{64}$/D',$digest)||($row['id']??null)!==$id)continue;
                self::put((string)$owner,$id,$digest,self::content((string)$owner,$row,$path),$path,(string)($row['raw_xml']??''));
                if($owner===$primary)unset($state['wechatInbox'][$id]['content'],$state['wechatInbox'][$id]['raw_xml']);else unset($state['accountBusiness'][$owner]['wechatInbox'][$id]['content'],$state['accountBusiness'][$owner]['wechatInbox'][$id]['raw_xml']);
            }
        }
        return $state;
    }

    public static function rawXml(string $owner,array $row,?string $path=null):string
    {
        $receipt=(string)($row['id']??'');$digest=(string)($row['payloadDigest']??'');
        if(!preg_match('/^[a-f0-9]{64}$/D',$receipt)||!preg_match('/^[a-f0-9]{64}$/D',$digest))throw new \RuntimeException('WeChat receipt body reference is invalid');
        $stored=self::fetch(self::database($path),$owner,$receipt);if(!$stored||!hash_equals($stored['payload_digest'],$digest))throw new \RuntimeException('WeChat receipt body is unavailable');return $stored['raw_xml'];
    }

    public static function closeAll():void
    {foreach(self::$databases as $db)$db->close();self::$databases=[];}

    public static function content(string $owner,array $row,?string $path=null):string
    {
        if(is_string($row['content']??null))return $row['content'];
        $receipt=(string)($row['id']??'');$digest=(string)($row['payloadDigest']??'');
        if(!preg_match('/^[a-f0-9]{64}$/D',$receipt)||!preg_match('/^[a-f0-9]{64}$/D',$digest))throw new \RuntimeException('WeChat receipt body reference is invalid');
        $stored=self::fetch(self::database($path),$owner,$receipt);if(!$stored||!hash_equals($stored['payload_digest'],$digest))throw new \RuntimeException('WeChat receipt body is unavailable');return $stored['content'];
    }
}
