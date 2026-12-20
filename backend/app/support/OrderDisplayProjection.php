<?php
namespace app\support;

/** Read-only display values. This class never settles an order or reads current configuration. */
final class OrderDisplayProjection
{
    public const FIELDS=['amount','rebate','win','settlement'];

    public static function hasLocalReceipt(array $order):bool
    {
        return array_key_exists('settlementResult',$order)||array_key_exists('settlementModel',$order)||array_key_exists('settlementOperationId',$order);
    }
    private static function receiptRead(array $receipt):array
    {
        $records=$receipt['status']==='SETTLED'?array_map(fn($item)=>['settlement'=>$item],array_values($receipt['items'])):[['settlement'=>['status'=>$receipt['status']]]];
        return DataCenterSettlementProjection::aggregate($records,false);
    }

    public static function cents(mixed $value,bool $signed=false): ?int
    {
        if(!is_int($value)&&!is_float($value)&&!is_string($value))return null;
        $text=(string)$value;
        if(!preg_match($signed?'/^-?\d{1,12}(?:\.\d{1,2})?$/D':'/^\d{1,12}(?:\.\d{1,2})?$/D',$text))return null;
        $negative=str_starts_with($text,'-');
        [$whole,$fraction]=array_pad(explode('.',ltrim($text,'-')),2,'');
        $cents=(int)$whole*100+(int)str_pad($fraction,2,'0');
        return $negative?-$cents:$cents;
    }

    public static function money(?int $cents): ?string
    {
        if($cents===null)return null;
        return ($cents<0?'-':'').intdiv(abs($cents),100).'.'.str_pad((string)(abs($cents)%100),2,'0',STR_PAD_LEFT);
    }

    private static function add(?int $sum,?int $value): ?int
    {
        if($sum===null||$value===null)return null;
        if(($value>0&&$sum>PHP_INT_MAX-$value)||($value<0&&$sum<PHP_INT_MIN-$value))return null;
        return $sum+$value;
    }

    private static function rate(mixed $value): ?int
    {
        if(!is_int($value)&&!is_float($value)&&!is_string($value))return null;
        if(!preg_match('/^\d{1,3}(?:\.\d{1,3})?$/D',(string)$value))return null;
        [$whole,$fraction]=array_pad(explode('.',(string)$value),2,'');
        $rate=(int)$whole*1000+(int)str_pad($fraction,3,'0');
        return $rate<=100000?$rate:null;
    }

    private static function status(mixed $value): ?string
    {
        return $value==='RECORDED'?'PENDING':(in_array($value,['PENDING','SETTLED','ERROR','CANCELLED'],true)?$value:null);
    }

    /** Existing item identity and historical odds are supplemented without changing stored values. */
    private static function historicalItems(array $order): array
    {
        $items=$order['items']??[];
        if(!is_array($items))return [];
        $config=is_array($order['configSnapshot']??null)?$order['configSnapshot']:[];
        $rule=PlayRules::definitions()[$order['playName']??'']??['kind'=>'号码','size'=>1];
        $year=(int)substr((string)($order['issueNumber']??''),0,4);
        $yearZodiac=$config['zodiacConfig']['yearZodiac']??($year>=4?ZodiacConfig::defaultZodiac($year):null);
        $out=[];
        foreach($items as $index=>$item){
            if(!is_array($item)){$out[]=['amount'=>null];continue;}
            $selection=is_array($item['selection']??null)?$item['selection']:[];
            $item['id']??='item_'.substr(hash('sha256',($order['id']??'').':'.($order['revision']??0).':'.$index),0,32);
            $item['label']??=implode(',',array_map(static function($value)use($rule){
                if(!is_scalar($value))return '';
                return $rule['kind']==='尾数'?$value.'尾':($rule['kind']==='号码'?str_pad((string)$value,2,'0',STR_PAD_LEFT):(string)$value);
            },$selection));
            $variant=$item['variantCode']??(($rule['kind']==='生肖'&&$yearZodiac!==null&&in_array($yearZodiac,$selection,true)||$rule['kind']==='尾数'&&in_array(0,$selection,true))?'B':'A');
            $rate=$variant==='B'?($config['rebateRateB']??$config['rebateRate']??null):($config['rebateRate']??null);
            if(!in_array($variant,['A','B'],true)||($rule['kind']==='生肖'&&$yearZodiac===null&&!array_key_exists('variantCode',$item)))$rate=null;
            $enabled=array_key_exists('rebateEnabled',$config)?$config['rebateEnabled']:true;
            $item+=['playCode'=>$order['playCode']??PlayRules::codes()[$order['playName']??'']??null,
                'betNumber'=>$rule['kind']==='号码'&&$rule['size']===1?($item['number']??null):null,
                'selectionText'=>$item['label']??'',
                'odds'=>$variant==='B'?($config['oddsB']??$config['oddsA']??null):($config['oddsA']??null),
                'oddsB'=>$config['oddsB']??null,'rebateRate'=>is_bool($enabled)?($enabled?$rate:0):null,
                'orderRevision'=>$order['revision']??0];
            $out[]=$item;
        }
        return $out;
    }

    public static function items(array $order,?array $receipt=null): array
    {
        $local=self::hasLocalReceipt($order);if($local)$receipt??=DataCenterSettlementProjection::order($order);
        $parentStatus=self::status($order['status']??null);$out=[];
        foreach(self::historicalItems($order) as $item){
            $amount=self::cents($item['amount']??null);
            if(array_key_exists('cents',$item)&&(!is_int($item['cents'])||$item['cents']!==$amount))$amount=null;
            $status=self::status($item['orderStatus']??$order['status']??null);
            $derived=false;
            if(array_key_exists('rebateAmount',$item))$rebate=self::cents($item['rebateAmount']);
            else{
                $rate=self::rate($item['rebateRate']??null);$rebate=null;
                if($amount!==null&&$rate!==null){
                    // Split before multiplication so 12-digit currency values cannot overflow.
                    $rebate=intdiv($amount,100000)*$rate+intdiv(($amount%100000)*$rate+50000,100000);$derived=true;
                }
            }
            if($amount!==null&&$rebate!==null&&$rebate>$amount)$rebate=null;
            $win=$parentStatus==='SETTLED'&&$status==='SETTLED'?self::cents($item['winAmount']??null):null;
            $result=$win===null?($status==='PENDING'?'PENDING':null):($win>0?'WON':'LOST');
            if($win!==null&&array_key_exists('resultStatus',$item)&&$item['resultStatus']!==$result){$win=null;$result=null;}
            $extra=[];
            if($local){
                $saved=$receipt['items'][$item['id']]??null;$valid=$receipt['status']==='SETTLED'&&$saved!==null;
                $win=$valid?self::cents($saved['money']['payout']):null;$result=$valid?($saved['won']?'WON':'LOST'):($parentStatus==='PENDING'?'PENDING':null);
                if($parentStatus==='SETTLED'){$rebate=$valid?self::cents($saved['money']['rebate']):null;$derived=false;}
                $extra=['settlementAmount'=>$valid?$saved['money']['playerNet']:null,'settlementRead'=>self::receiptRead($valid?['status'=>'SETTLED','items'=>[$saved]]:$receipt)];
            }
            $out[]=array_merge($item,['amount'=>self::money($amount),'rebateAmount'=>self::money($rebate),
                'winAmount'=>self::money($win),'orderStatus'=>$status,'resultStatus'=>$result,
                'rebateDerivedFromSnapshot'=>$derived&&$rebate!==null],$extra);
        }
        return $out;
    }

    private static function sumItems(array $items,string $key): ?int
    {
        if(!$items)return null;
        $sum=0;
        foreach($items as $item)$sum=self::add($sum,self::cents($item[$key]??null));
        return $sum;
    }

    public static function order(array $order): array
    {
        $local=self::hasLocalReceipt($order);$receipt=$local?DataCenterSettlementProjection::order($order):null;
        $items=self::items($order,$receipt);$amount=self::cents($order['totalAmount']??null);
        $itemAmount=self::sumItems($items,'amount');
        if($items&&($itemAmount===null||$amount!==$itemAmount))$amount=null;
        if(array_key_exists('items',$order)&&!is_array($order['items']))$amount=null;
        $itemRebate=self::sumItems($items,'rebateAmount');$derived=false;
        if(array_key_exists('rebateAmount',$order)){
            $rebate=self::cents($order['rebateAmount']);
            if($rebate!==null&&$itemRebate!==null&&$rebate!==$itemRebate)$rebate=null;
        }else{
            $rebate=$itemRebate;
            $derived=$rebate!==null&&(bool)array_filter($items,fn($item)=>$item['rebateDerivedFromSnapshot']??false);
        }
        if($amount!==null&&$rebate!==null&&$rebate>$amount)$rebate=null;
        $status=self::status($order['status']??null);
        $win=$status==='SETTLED'?self::cents($order['winAmount']??null):null;
        $itemWin=self::sumItems($items,'winAmount');
        if($win!==null&&$items&&($itemWin===null||$win!==$itemWin))$win=null;
        if($win!==null&&array_key_exists('resultStatus',$order)&&$order['resultStatus']!==($win>0?'WON':'LOST'))$win=null;
        $settlement=null;
        if($status==='SETTLED'&&$amount!==null&&$rebate!==null&&$win!==null){
            if(array_key_exists('settlementAmount',$order))$settlement=self::cents($order['settlementAmount'],true);
            elseif(array_key_exists('settlement',$order))$settlement=self::cents($order['settlement'],true);
            if(array_key_exists('settlementAmount',$order)&&array_key_exists('settlement',$order)&&self::cents($order['settlement'],true)!==$settlement)$settlement=null;
        }
        $extra=[];
        if($local){
            $read=self::receiptRead($receipt);$valid=$read['status']==='SETTLED';
            $win=$valid?self::cents($read['money']['payout']):null;$settlement=$valid?self::cents($read['money']['playerNet'],true):null;
            if($status==='SETTLED'){$rebate=$valid?self::cents($read['money']['rebate']):null;$derived=false;}
            $extra=['settlementRead'=>$read,'winAmount'=>self::money($win),'settlementAmount'=>self::money($settlement),
                'resultStatus'=>$valid?((bool)array_filter($receipt['items'],fn($i)=>$i['won'])?'WON':'LOST'):($status==='PENDING'?'PENDING':null)];
            if($status==='SETTLED')$extra['rebateAmount']=self::money($rebate);
        }
        return array_merge($order,['amount'=>self::money($amount),'salesperson'=>$order['salespersonName']??$order['salesperson']??'—',
            'displayStatus'=>$status,'rebate'=>self::money($rebate),'win'=>self::money($win),
            'settlement'=>self::money($settlement),'rebateDerivedFromSnapshot'=>$derived&&$rebate!==null],$extra);
    }

    /** Aggregate raw orders, never already-projected rows. Empty sets are known zero. */
    public static function summary(array $orders): array
    {
        $totals=array_fill_keys(self::FIELDS,0);
        foreach($orders as $order){
            $row=self::order($order);
            foreach(self::FIELDS as $field)$totals[$field]=self::add($totals[$field],self::cents($row[$field],$field==='settlement'));
        }
        return array_map([self::class,'money'],$totals);
    }
}
