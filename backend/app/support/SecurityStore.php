<?php
namespace app\support;

/** Small transactional records, isolated from the business store. All access uses one admission lock. */
final class SecurityStore
{
    private ?\PDO $pdo;
    private string $path;
    private bool $inside=false;
    private bool $dirty=false;
    private array $pending=[];

    public function __construct(?string $path=null,?\PDO $pdo=null)
    {
        $this->pdo=$pdo??($path===null&&getenv('DB_DRIVER')==='mysql'?self::connect():null);
        $this->path=$path??(getenv('SECURITY_STATE_PATH')?:((getenv('DFH_STATE_PATH')?:dirname(__DIR__,2).'/storage/state.json').'.security'));
        if($this->pdo){$this->pdo->setAttribute(\PDO::ATTR_ERRMODE,\PDO::ERRMODE_EXCEPTION);$this->pdo->exec("INSERT IGNORE INTO security_control(id,revision,control_json) VALUES(1,0,'{}')");}
        elseif(!is_dir($this->path)&&!mkdir($this->path,0700,true)&&!is_dir($this->path))throw new \RuntimeException('Security storage unavailable');
    }
    public static function connect(int $timeout=0): \PDO
    {
        $options=[\PDO::ATTR_ERRMODE=>\PDO::ERRMODE_EXCEPTION,\PDO::ATTR_DEFAULT_FETCH_MODE=>\PDO::FETCH_ASSOC,\PDO::ATTR_EMULATE_PREPARES=>false];
        if($timeout>0)$options[\PDO::ATTR_TIMEOUT]=$timeout;
        return new \PDO('mysql:host='.(getenv('DB_HOST')?:'127.0.0.1').';port='.(getenv('DB_PORT')?:'3306').';dbname='.(getenv('DB_NAME')?:'dafuhao_rebuild').';charset=utf8mb4',getenv('DB_USER')?:'dafuhao_app',getenv('DB_PASSWORD')?:'',$options);
    }
    public function transaction(callable $fn): mixed
    {
        if($this->inside)return $fn($this);
        $lock=null;$this->pending=[];$this->dirty=false;
        try{
            if($this->pdo){$this->pdo->beginTransaction();$this->pdo->query('SELECT id FROM security_control WHERE id=1 FOR UPDATE')->fetchColumn();}
            else{$lock=fopen($this->path.'/.lock','c+b');if(!$lock||!flock($lock,LOCK_EX))throw new \RuntimeException('Security lock unavailable');$this->recover();}
            $this->inside=true;$result=$fn($this);
            if($this->pdo){if($this->dirty)$this->pdo->exec('UPDATE security_control SET revision=revision+1 WHERE id=1');$this->pdo->commit();}
            elseif($this->pending){$this->replace($this->path.'/.journal.json',json_encode($this->pending,JSON_THROW_ON_ERROR));$this->recover();}
            return $result;
        }catch(\Throwable $e){if($this->pdo&&$this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
        finally{$this->inside=false;$this->pending=[];if(is_resource($lock)){flock($lock,LOCK_UN);fclose($lock);}}
    }
    private function check(string $space,string $key):void
    {
        if(!preg_match('/^[a-z_]{1,32}$/D',$space)||!preg_match('/^[A-Za-z0-9_.:-]{1,191}$/D',$key))throw new \InvalidArgumentException('Invalid security record key');
    }
    private function file(string $space,string $key):string{return $this->path.'/'.$space.'/'.rawurlencode($key).'.json';}
    public function get(string $space,string $key):?array
    {
        $this->check($space,$key);if(!$this->inside)return $this->transaction(fn()=> $this->get($space,$key));
        if(array_key_exists($space.'/'.$key,$this->pending))return $this->pending[$space.'/'.$key]['value']??null;
        if($this->pdo){$q=$this->pdo->prepare('SELECT payload_json FROM security_records WHERE space=? AND record_key=?');$q->execute([$space,$key]);$raw=$q->fetchColumn();return $raw===false?null:json_decode($raw,true,512,JSON_THROW_ON_ERROR);}
        $file=$this->file($space,$key);if(!is_file($file))return null;$data=json_decode(file_get_contents($file),true,512,JSON_THROW_ON_ERROR);return $data['value'];
    }
    public function put(string $space,string $key,array $value,?float $at=null):void
    {
        $this->check($space,$key);if(!$this->inside){$this->transaction(fn()=> $this->put($space,$key,$value,$at));return;}$this->dirty=true;$at??=microtime(true);
        if($this->pdo){$q=$this->pdo->prepare('INSERT INTO security_records(space,record_key,payload_json,occurred_at) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE payload_json=VALUES(payload_json),occurred_at=VALUES(occurred_at)');$q->execute([$space,$key,json_encode($value,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),$at]);}
        else $this->pending[$space.'/'.$key]=['space'=>$space,'key'=>$key,'value'=>$value,'at'=>$at];
    }
    public function delete(string $space,string $key):void
    {
        $this->check($space,$key);if(!$this->inside){$this->transaction(fn()=> $this->delete($space,$key));return;}$this->dirty=true;
        if($this->pdo){$q=$this->pdo->prepare('DELETE FROM security_records WHERE space=? AND record_key=?');$q->execute([$space,$key]);}
        else $this->pending[$space.'/'.$key]=['space'=>$space,'key'=>$key,'value'=>null,'at'=>0];
    }
    /** @return array<string,array> keyed by the internal record key, sorted by timestamp/key. */
    public function rows(string $space,?float $since=null,?float $until=null,int $limit=0):array
    {
        $this->check($space,'x');if(!$this->inside)return $this->transaction(fn()=> $this->rows($space,$since,$until,$limit));
        if($this->pdo){$sql='SELECT record_key,payload_json FROM security_records WHERE space=?';$args=[$space];if($since!==null){$sql.=' AND occurred_at>=?';$args[]=$since;}if($until!==null){$sql.=' AND occurred_at<?';$args[]=$until;}$sql.=' ORDER BY occurred_at,record_key';if($limit>0)$sql.=' LIMIT '.(int)$limit;$q=$this->pdo->prepare($sql);$q->execute($args);$out=[];foreach($q->fetchAll() as $row)$out[$row['record_key']]=json_decode($row['payload_json'],true,512,JSON_THROW_ON_ERROR);return $out;}
        $records=[];foreach(glob($this->path.'/'.$space.'/*.json')?:[] as $file){$key=rawurldecode(basename($file,'.json'));$records[$key]=json_decode(file_get_contents($file),true,512,JSON_THROW_ON_ERROR);$records[$key]['key']=$key;}
        foreach($this->pending as $row)if($row['space']===$space){if($row['value']===null)unset($records[$row['key']]);else $records[$row['key']]=$row;}
        uasort($records,static fn($a,$b)=>($a['at']<=>$b['at'])?:strcmp($a['key'],$b['key']));$out=[];foreach($records as $key=>$r){if(($since===null||$r['at']>=$since)&&($until===null||$r['at']<$until)){$out[$key]=$r['value'];if($limit>0&&count($out)>=$limit)break;}}return $out;
    }
    private function recover():void
    {
        $journal=$this->path.'/.journal.json';if(!is_file($journal))return;$rows=json_decode(file_get_contents($journal),true,512,JSON_THROW_ON_ERROR);
        foreach($rows as $r){$this->check($r['space'],$r['key']);$file=$this->file($r['space'],$r['key']);if($r['value']===null){if(is_file($file)&&!unlink($file))throw new \RuntimeException('Security journal delete failed');}
            else{$dir=dirname($file);if(!is_dir($dir)&&!mkdir($dir,0700,true)&&!is_dir($dir))throw new \RuntimeException('Security directory unavailable');$this->replace($file,json_encode(['at'=>$r['at'],'value'=>$r['value']],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));}}
        if(!unlink($journal))throw new \RuntimeException('Security journal acknowledge failed');
    }
    private function replace(string $file,string $data):void
    {
        $temp=$file.'.'.bin2hex(random_bytes(6)).'.tmp';$fp=fopen($temp,'xb');if(!$fp)throw new \RuntimeException('Security write unavailable');
        try{$length=strlen($data);$offset=0;while($offset<$length){$n=fwrite($fp,substr($data,$offset));if($n===false||$n===0)throw new \RuntimeException('Security short write');$offset+=$n;}fflush($fp);if(function_exists('fsync'))fsync($fp);}finally{fclose($fp);}
        if(!rename($temp,$file)){@unlink($temp);throw new \RuntimeException('Security atomic replace failed');}
    }
}
