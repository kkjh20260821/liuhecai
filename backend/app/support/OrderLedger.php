<?php
namespace app\support;

/** Identity and visibility shared by order mutations, reads and idempotent receipts. */
final class OrderLedger
{
    public static function active(array $order): bool { return ($order['status']??'')!=='DELETED'; }
    public static function owned(array $order,string $owner): bool { return ($order['ownerId']??'demo-account')===$owner; }
    public static function normalize(array $order): array
    {
        $order['revision']??=0;
        // Early demo rows stored the canonical name before playCode was introduced.
        $order['playCode']??=PlayRules::codes()[$order['playName']??'']??null;
        foreach ($order['items']??[] as $index=>$item) {
            // Existing rows get deterministic IDs; surviving IDs are persisted before any removal.
            $item['id']??='item_'.substr(hash('sha256',$order['id'].':'.$order['revision'].':'.$index),0,32);
            $kind=PlayRules::definitions()[$order['playName']]['kind']??'号码';
            $item['label']??=implode(',',array_map(fn($value)=>$kind==='尾数'?$value.'尾':($kind==='号码'?str_pad((string)$value,2,'0',STR_PAD_LEFT):(string)$value),$item['selection']??[]));
            $order['items'][$index]=$item;
        }
        return $order;
    }
    public static function items(array $order): array
    {
        $order=self::normalize($order);$config=$order['configSnapshot']??[];$rule=PlayRules::definitions()[$order['playName']]??['kind'=>'号码','size'=>1];
        $yearZodiac=$config['zodiacConfig']['yearZodiac']??ZodiacConfig::defaultZodiac((int)substr($order['issueNumber'],0,4));
        return array_map(function($item)use($order,$config,$rule,$yearZodiac){
            $variant=$item['variantCode']??(($rule['kind']==='生肖'&&in_array($yearZodiac,$item['selection'],true)||$rule['kind']==='尾数'&&in_array(0,$item['selection'],true))?'B':'A');
            return $item+['playCode'=>$order['playCode'],'betNumber'=>$rule['kind']==='号码'&&$rule['size']===1?($item['number']??null):null,
                'selectionText'=>$item['label'],'odds'=>$variant==='B'?($config['oddsB']??$config['oddsA']??null):($config['oddsA']??null),'oddsB'=>$config['oddsB']??null,
                'rebateRate'=>($config['rebateEnabled']??true)?($variant==='B'?($config['rebateRateB']??$config['rebateRate']??null):($config['rebateRate']??null)):0,
                'orderRevision'=>$order['revision']];
        },$order['items']);
    }
    public static function visible(array $state,string $owner): array
    {
        return array_map([self::class,'normalize'],array_values(array_filter($state['orders'],fn($o)=>self::owned($o,$owner)&&self::active($o))));
    }
    public static function find(array $state,string $owner,string $id,bool $includeDeleted=false): array
    {
        foreach ($state['orders'] as $order) if ($order['id']===$id && self::owned($order,$owner) && ($includeDeleted||self::active($order))) return self::normalize($order);
        throw new QuickParseException('单据不存在','ORDER_NOT_FOUND',404);
    }
    public static function mutable(array $state,array $order): void
    {
        if (!in_array($order['status'],['RECORDED','ERROR'],true) || !empty($order['settledAt'])) throw new QuickParseException('当前单据状态不允许修改或删除','ORDER_STATE_CHANGED',409);
        $current=IssueCatalog::current($state,$order['lotteryCode']);
        if ($current['issueNumber']!==$order['issueNumber']) throw new QuickParseException('原单期次已变化，请刷新列表','ISSUE_CHANGED',409);
        if ($current['status']!=='OPEN') throw new QuickParseException('当前期已关闭，不允许修改或删除','ISSUE_CLOSED',409);
    }
    public static function submission(array $state,string $owner,string $requestId): array
    {
        foreach ($state['orders'] as $order) if (($order['requestId']??'')===$requestId && self::owned($order,$owner)) return ['status'=>self::active($order)?'RECORDED':'REMOVED','order'=>self::normalize($order)];
        return ['status'=>'MISSING'];
    }
}
