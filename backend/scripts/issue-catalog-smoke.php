<?php
require __DIR__.'/bootstrap.php';

use app\support\IssueCatalog;

$passed=0;
function catalog_check(bool $ok,string $label):void {
    global $passed;if(!$ok)throw new RuntimeException('FAIL '.$label);
    echo 'PASS '.$label.PHP_EOL;$passed++;
}
function catalog_reject(array $catalog,string $label):void {
    try{IssueCatalog::validate($catalog);}catch(InvalidArgumentException $e){catalog_check(true,$label);return;}
    throw new RuntimeException('FAIL accepted '.$label);
}
function catalog_changed(array $base,array $path,mixed $value):array {
    $target=&$base;foreach($path as $key)$target=&$target[$key];$target=$value;return $base;
}
function catalog_row(string $issue,string $draw,bool $drawn=true):array {
    return ['issueNumber'=>$issue,'businessDate'=>substr($draw,0,10),'drawAt'=>$draw,'status'=>$drawn?'SETTLED':'CLOSED',
        'numbers'=>$drawn?[1,2,3,4,5,6]:[],'special'=>$drawn?7:null];
}

set_error_handler(static function($severity,$message,$file,$line){throw new ErrorException($message,0,$severity,$file,$line);});
try{
    $seedPath=dirname(__DIR__).'/database/seeds/issues.json';$seedHash=hash_file('sha256',$seedPath);
    $seed=IssueCatalog::seed();
    catalog_check(IssueCatalog::validate($seed)===$seed&&!array_key_exists('openAt',$seed['markets']['MACAU']['items'][0]),'existing seed without openAt remains accepted unchanged');
    foreach(['source'=>[null,[],1,'',' ',str_repeat('a',256)]] as $field=>$values)
        foreach($values as $value)catalog_reject(catalog_changed($seed,[$field],$value),'invalid '.$field.' '.json_encode($value));
    foreach([null,[],'',str_repeat('名',65)] as $value)catalog_reject(catalog_changed($seed,['markets','MACAU','name'],$value),'invalid market name '.json_encode($value));
    foreach([null,[],'21:34','24:00:00','21:60:00','21:34:60','21:34:00 '] as $value)catalog_reject(catalog_changed($seed,['markets','MACAU','drawTime'],$value),'invalid drawTime '.json_encode($value));
    foreach(['2025-02-29','2026-02-30','2026-04-31','2026-13-01','2026-00-01','0000-01-01','2026-1-01','2026-01-01T00:00:00Z',[],null] as $value)
        catalog_reject(catalog_changed($seed,['markets','MACAU','items',0,'businessDate'],$value),'invalid real business date '.json_encode($value));
    $leap=catalog_changed($seed,['markets','MACAU','items',0,'businessDate'],'2024-02-29');
    catalog_check(IssueCatalog::validate($leap)===$leap,'real leap day accepted');
    $badDates=['tomorrow','now','2026-11-23','2026-02-30 21:34:00','2026-11-23 24:00:00','2026-11-23 21:60:00','2026-11-23 21:34:60',
        '2026-11-23T21:34:00','2026-11-23T21:34:00+15:00','2026-11-23T21:34:00+14:01','2026-11-23T21:34:00+08:60',
        '2026-11-23T21:34:00+0800','2026-11-23 21:34:00+08:00','2026-11-23T21:34:00.1234567Z','2026-11-23T21:34:00Z junk',[],null,12345];
    foreach(['drawAt','openAt'] as $field)foreach($badDates as $value)
        catalog_reject(catalog_changed($seed,['markets','MACAU','items',0,$field],$value),'strict '.$field.' rejects '.json_encode($value));
    foreach(['2024-02-29 01:02:03','2026-11-23T13:34:00Z','2026-11-23T21:34:00+08:00','2026-11-23T01:34:00-12:00','2026-11-23T13:34:00.123456Z','2026-11-23T23:34:00+14:00'] as $value){
        $valid=catalog_changed($seed,['markets','MACAU','items',0,'openAt'],$value);
        catalog_check(IssueCatalog::validate($valid)['markets']['MACAU']['items'][0]['openAt']===$value,'strict timestamp preserved '.$value);
    }
    foreach([['markets','MACAU','current'],['markets','MACAU','items',0,'issueNumber'],['markets','MACAU','items',0,'status']] as $path)
        catalog_reject(catalog_changed($seed,$path,[]),'array rejected without warnings at '.implode('.',$path));
    catalog_reject(catalog_changed($seed,['markets','MACAU','items'],['named'=>$seed['markets']['MACAU']['items'][0]]),'associative issue list rejected');
    catalog_reject(catalog_changed($seed,['markets','MACAU','items',1,'issueNumber'],$seed['markets']['MACAU']['current']),'duplicate issue rejected');
    catalog_reject(catalog_changed($seed,['markets','MACAU','current'],'1900001'),'current issue must exist in catalog');

    $meta=$seed;
    $expected=array_merge($meta['markets']['MACAU']['items'][1]['numbers'],[$meta['markets']['MACAU']['items'][1]['special']]);
    $metadata=array_map(fn($n)=>['number'=>str_pad((string)$n,2,'0',STR_PAD_LEFT),'zodiac'=>'蛇','element'=>'','color'=>'blue'],$expected);
    $meta['markets']['MACAU']['items'][1]['winningNumbers']=$metadata;
    $meta['markets']['MACAU']['items'][0]['winningNumbers']=[];
    catalog_check(IssueCatalog::validate($meta)===$meta,'seven matching historical metadata and empty undrawn metadata preserved');
    $minimal=$meta;$minimal['markets']['MACAU']['items'][1]['winningNumbers']=array_map(fn($n)=>['number'=>$n],$expected);
    catalog_check(IssueCatalog::validate($minimal)===$minimal,'missing metadata attributes stay absent without inference');
    foreach([null,'result',[],array_slice($metadata,0,6),array_merge($metadata,[$metadata[0]]),array_reverse($metadata)] as $value)
        catalog_reject(catalog_changed($meta,['markets','MACAU','items',1,'winningNumbers'],$value),'invalid metadata count/type/order '.json_encode($value));
    catalog_reject(catalog_changed($meta,['markets','MACAU','items',0,'winningNumbers'],$metadata),'undrawn numbers cannot have drawn metadata');
    foreach(['number'=>['00','50',0,50,1.5,true,[],null,'001'],
        'color'=>['yellow','RED','',[],null],
        'zodiac'=>['猫','',[],null],
        'element'=>[[],null,123,str_repeat('金',33)]] as $field=>$values)
        foreach($values as $value)catalog_reject(catalog_changed($meta,['markets','MACAU','items',1,'winningNumbers',0,$field],$value),'invalid metadata '.$field.' '.json_encode($value));
    catalog_reject(catalog_changed($meta,['markets','MACAU','items',1,'winningNumbers',1,'number'],$metadata[0]['number']),'duplicate metadata number rejected');
    foreach(['numbers'=>[[1,2,3,4,5,5],['1',2,3,4,5,6],[[],2,3,4,5,6]],'special'=>[[],null,50,'23']] as $field=>$values)
        foreach($values as $value)catalog_reject(catalog_changed($meta,['markets','MACAU','items',1,$field],$value),'invalid legacy result '.$field.' '.json_encode($value));
    $longElement=catalog_changed($meta,['markets','MACAU','items',1,'winningNumbers',0,'element'],str_repeat('金',32));
    catalog_check(IssueCatalog::validate($longElement)===$longElement,'element 32-character boundary accepted');

    $history=$seed;
    $history['markets']['MACAU']['current']='2026004';
    $history['markets']['MACAU']['items']=[
        catalog_row('2026005','2026-01-04T14:00:00Z'),
        catalog_row('2026001','2026-01-01 21:00:00'),
        catalog_row('2026002','2026-01-04T21:00:00+08:00'),
        catalog_row('2026006','2026-01-04T12:59:59.9Z',false),
        catalog_row('2026004','2026-01-04T13:00:00Z'),
        catalog_row('2026003','2026-01-04T20:59:59+08:00'),
    ];
    $history=IssueCatalog::validate($history);
    $context=IssueCatalog::context(['issueCatalog'=>$history],'MACAU');
    catalog_check($context['previous']==='2026003'&&$context['status']==='SETTLED','latest strictly earlier drawn issue wins over unordered, future, equal-time and undrawn rows');
    $reversed=$history;$reversed['markets']['MACAU']['items']=array_reverse($history['markets']['MACAU']['items']);
    catalog_check(IssueCatalog::context(['issueCatalog'=>$reversed],'MACAU')===$context,'previous context independent of directory order');
    $history['markets']['MACAU']['items'][]=catalog_row('2026007','2026-01-04T12:59:59.5Z');
    catalog_check(IssueCatalog::context(['issueCatalog'=>$history],'MACAU')['previous']==='2026007','UTC and fractional instants compare absolutely, not by local timestamp text');
    $history['markets']['MACAU']['items'][]=catalog_row('2025009','2026-01-04T20:59:59.5+08:00');
    $tie=IssueCatalog::context(['issueCatalog'=>$history],'MACAU');$history['markets']['MACAU']['items']=array_reverse($history['markets']['MACAU']['items']);
    catalog_check($tie['previous']==='2026007'&&IssueCatalog::context(['issueCatalog'=>$history],'MACAU')===$tie,'equal prior instants have stable issue-number tie-break');
    $timezone=date_default_timezone_get();date_default_timezone_set('Pacific/Honolulu');
    try{catalog_check(IssueCatalog::context(['issueCatalog'=>$history],'MACAU')===$tie,'legacy timestamps use Shanghai independently of host timezone');}
    finally{date_default_timezone_set($timezone);}
    foreach($history['markets']['MACAU']['items'] as &$row)if($row['issueNumber']==='2026004')$row['drawAt']='2026-01-01T00:00:00Z';unset($row);
    $none=IssueCatalog::context(['issueCatalog'=>$history],'MACAU');
    catalog_check($none['previous']===null&&$none['numbers']===[]&&$none['special']===null,'no eligible previous issue returns empty result instead of future data');
    catalog_check(hash_file('sha256',$seedPath)===$seedHash,'formal seed remains untouched');
    echo 'PASSED '.$passed.' assertions; in-memory catalog only, no preview or global state mutation.'.PHP_EOL;
}finally{restore_error_handler();}
