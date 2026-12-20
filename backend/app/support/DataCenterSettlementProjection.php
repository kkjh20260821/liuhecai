<?php
namespace app\support;

/** Validate persisted local receipts, never recompute a wager or consult current odds. */
final class DataCenterSettlementProjection
{
    public const BASIS='LOCAL_PERSISTED_REFERENCE_RECEIPTS';
    public const FIELDS=['stake','payout','rebate','playerNet','operatorNet','allocatedShare','retained'];
    private static function add(int $a,int $b):int
    {if($b>0&&$a>PHP_INT_MAX-$b||$b<0&&$a<PHP_INT_MIN-$b)throw new \OverflowException('结算回读汇总超限');return $a+$b;}
    private static function check(bool $ok):void{if(!$ok)throw new \UnexpectedValueException('结算回执不完整或矛盾');}
    private static function amounts(array $row):array
    {
        $out=[];foreach(self::FIELDS as $f){$n=$row[$f.'Cents']??null;self::check(is_int($n)&&$n!==PHP_INT_MIN);$out[$f]=$n;}
        self::check($out['stake']>0&&$out['payout']>=0&&$out['rebate']>=0&&$out['rebate']<=$out['stake']);
        self::check($out['playerNet']===self::add(self::add($out['payout'],$out['rebate']),-$out['stake'])&&$out['operatorNet']===-$out['playerNet']&&self::add($out['allocatedShare'],$out['retained'])===$out['operatorNet']);return $out;
    }
    public static function order(array $order):array
    {
        if(($order['status']??null)!=='SETTLED')return ['status'=>'PENDING','items'=>[]];
        try{
            $p=$order['settlementResult']??null;self::check(is_array($p)&&($p['modelVersion']??null)===ReferenceSettlementCalculator::VERSION&&($p['sourceSettlementProven']??null)===false);
            self::check(is_array($p['policy']??null)&&($p['policy']['version']??null)===ReferenceSettlementCalculator::VERSION&&in_array($p['policy']['oddsMode']??null,['GROSS','NET'],true)&&($p['policy']['rebateBasis']??null)==='ALL_STAKES'&&($p['policy']['shareBasis']??null)==='OPERATOR_NET'&&ParserRuleConfig::digest($p['policy'])===ParserRuleConfig::digest($order['settlementModel']??null));
            foreach(['orderId'=>'id','lotteryCode'=>'lotteryCode','issueNumber'=>'issueNumber','playCode'=>'playCode'] as $a=>$b)self::check(($p[$a]??null)===($order[$b]??null));
            self::check(is_string($order['settlementOperationId']??null)&&$order['settlementOperationId']!==''&&is_string($order['settledAt']??null)&&$order['settledAt']!==''&&($p['configSnapshotHash']??null)===ParserRuleConfig::digest($order['configSnapshot']??[]));
            self::check(is_array($p['items']??null)&&array_is_list($p['items'])&&count($p['items'])===count($order['items']??[])&&count($p['items'])>0);
            $by=[];foreach($order['items'] as $item){self::check(is_string($item['id']??null)&&!isset($by[$item['id']]));$by[$item['id']]=$item;}
            $totals=array_fill_keys(self::FIELDS,0);$items=[];$wins=0;$kind=PlayRules::definitions()[$order['playName']]['kind']??null;self::check($kind!==null);
            foreach($p['items'] as $row){$id=$row['itemId']??null;self::check(is_string($id)&&isset($by[$id])&&!isset($items[$id]));$item=$by[$id];$money=self::amounts($row);
                self::check(PlayRules::selection($item['selection']??[],$kind)===($row['selection']??null)&&in_array($row['outcome']??null,['WIN','LOSE'],true)&&in_array($row['variantCode']??null,['A','B'],true));
                self::check(($item['orderStatus']??null)==='SETTLED'&&($item['resultStatus']??null)===($row['outcome']==='WIN'?'WON':'LOST')&&($item['settlementVariantCode']??null)===$row['variantCode']);
                foreach(['amount'=>'stake','winAmount'=>'payout','rebateAmount'=>'rebate','settlementAmount'=>'playerNet'] as $field=>$amount)self::check(OrderDisplayProjection::cents($item[$field]??null,$amount==='playerNet')===$money[$amount]);
                self::check((!array_key_exists('cents',$item)||$item['cents']===$money['stake'])&&($row['outcome']==='WIN'||$money['payout']===0));
                self::check((string)($item['settlementOdds']??'')===(string)($order['configSnapshot'][$row['variantCode']==='B'?'oddsB':'oddsA']??''));
                if($row['outcome']==='WIN')$wins++;foreach($money as $f=>$n)$totals[$f]=self::add($totals[$f],$n);
                $items[$id]=['status'=>'SETTLED','receiptId'=>$order['settlementOperationId'],'won'=>$row['outcome']==='WIN','money'=>array_map([OrderDisplayProjection::class,'money'],$money)];
            }
            foreach(self::FIELDS as $f)self::check(($p['totals'][$f.'Cents']??null)===$totals[$f]&&($p['money'][$f]??null)===OrderDisplayProjection::money($totals[$f]));
            foreach(['totalAmount'=>'stake','payoutAmount'=>'payout','winAmount'=>'payout','rebateAmount'=>'rebate','settlementAmount'=>'playerNet'] as $field=>$f)self::check(OrderDisplayProjection::cents($order[$field]??null,$f==='playerNet')===$totals[$f]);
            self::check(($p['betCount']??null)===count($items)&&($p['winCount']??null)===$wins);
            return ['status'=>'SETTLED','items'=>$items];
        }catch(\Throwable){return ['status'=>'INCOMPLETE','items'=>[]];}
    }
    public static function aggregate(array $records,bool $issueSettled):array
    {
        $pending=0;$invalid=0;$settled=0;$totals=array_fill_keys(self::FIELDS,0);
        try{foreach($records as $r){$s=$r['settlement']??['status'=>'INCOMPLETE'];if($s['status']==='PENDING'){$pending++;continue;}if($s['status']!=='SETTLED'){$invalid++;continue;}$settled++;foreach(self::FIELDS as $f){$n=OrderDisplayProjection::cents($s['money'][$f]??null,true);self::check($n!==null);$totals[$f]=self::add($totals[$f],$n);}}}catch(\Throwable){$invalid++;}
        $status=$invalid?'INCOMPLETE':($pending?'PENDING':($records?'SETTLED':($issueSettled?'EMPTY':'PENDING')));$known=in_array($status,['SETTLED','EMPTY'],true);
        return ['status'=>$status,'basis'=>self::BASIS,'sourceFormulaProven'=>false,'rowCount'=>count($records),'settledRowCount'=>$settled,'pendingRowCount'=>$pending,'invalidRowCount'=>$invalid,'money'=>$known?array_map([OrderDisplayProjection::class,'money'],$totals):array_fill_keys(self::FIELDS,null)];
    }
}
