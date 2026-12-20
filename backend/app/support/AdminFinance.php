<?php
namespace app\support;

/** Local ledger behavior. Source-site payment provider and settlement rules remain unverified. */
final class AdminFinance
{
    public function __construct(private JsonStore $store) {}

    public static function cents(mixed $value): int
    {
        if (!is_scalar($value) || is_bool($value)) throw new \InvalidArgumentException('金额格式无效');
        $text=(string)$value;
        if (!preg_match('/^(?:0|[1-9]\d{0,9})(?:\.\d{1,2})?$/D',$text)) throw new \InvalidArgumentException('金额须为非负数，最多两位小数');
        [$whole,$fraction]=array_pad(explode('.',$text,2),2,'');
        return (int)$whole*100+(int)str_pad($fraction,2,'0');
    }

    public static function money(int $cents): string
    {
        return ($cents<0?'-':'').intdiv(abs($cents),100).'.'.str_pad((string)(abs($cents)%100),2,'0',STR_PAD_LEFT);
    }

    private static function text(array $q,string $key,string $default=''): string
    {
        $v=$q[$key]??$default;
        if (!is_string($v)&&!is_int($v)) throw new \InvalidArgumentException($key.' 参数无效');
        if (mb_strlen((string)$v)>200) throw new \InvalidArgumentException($key.' 过长');
        return trim((string)$v);
    }

    private static function option(array $q,string $key,array $options,string $default=''): string
    {
        $v=self::text($q,$key,$default);
        if (!in_array($v,$options,true)) throw new \InvalidArgumentException($key.' 参数无效');
        return $v;
    }

    private static function pagination(array $items,array $q): array
    {
        $page=self::text($q,'page','1');$size=self::text($q,'pageSize','20');
        if (!preg_match('/^[1-9]\d{0,6}$/D',$page)||!preg_match('/^[1-9]\d{0,2}$/D',$size)||(int)$size>100) throw new \InvalidArgumentException('分页参数无效，每页最多 100 条');
        return ['items'=>array_slice($items,((int)$page-1)*(int)$size,(int)$size),'total'=>count($items),'page'=>(int)$page,'pageSize'=>(int)$size];
    }

    private static function contains(string $haystack,string $needle): bool { return $needle===''||mb_stripos($haystack,$needle)!==false; }

    public function members(array $q): array
    {
        $keyword=self::text($q,'keyword');$status=self::option($q,'status',['','ACTIVE','SUSPENDED']);
        $items=array_values(array_filter($this->store->read()['members']??[],fn($m)=>
            self::contains(($m['login']??'').' '.($m['displayName']??'').' '.($m['parentName']??''),$keyword)&&($status===''||$m['status']===$status)));
        usort($items,fn($a,$b)=>strcmp($b['createdAt']??'',$a['createdAt']??'')?:strcmp($a['id'],$b['id']));
        return self::pagination($items,$q);
    }

    private static function totals(array $items): array
    {
        $credit=0;$debit=0;
        foreach($items as $p) if (($p['status']??'')==='POSTED') {
            if ($p['transactionType']==='RECHARGE') $credit+=(int)$p['amountCents'];
            elseif ($p['transactionType']==='DEBIT') $debit+=(int)$p['amountCents'];
        }
        return ['grossAmount'=>self::money($credit),'debitAmount'=>self::money($debit),'netAmount'=>self::money($credit-$debit)];
    }

    public function dashboard(): array
    {
        $s=$this->store->read();
        return ['memberCount'=>count($s['members']??[]),'paymentCount'=>count($s['payments']??[])]+self::totals($s['payments']??[]);
    }

    public function payments(array $q): array
    {
        $status=self::option($q,'status',['','POSTED','PENDING','FAILED','REFUNDED']);
        $type=self::option($q,'transactionType',['','RECHARGE','DEBIT']);
        $channel=self::option($q,'channel',['','REWARD_WALLET','MANUAL','WECHAT','ALIPAY','BANK']);
        $sort=self::option($q,'sortBy',['createdAt','amount','orderNo','status'],'createdAt');
        $direction=self::option($q,'sortDirection',['asc','desc','ASC','DESC'],'desc');
        $start=self::text($q,'startDate');$end=self::text($q,'endDate');
        foreach([$start,$end] as $date) if ($date!=='' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$date)||!checkdate((int)substr($date,5,2),(int)substr($date,8,2),(int)substr($date,0,4)))) throw new \InvalidArgumentException('日期格式无效');
        if ($start!==''&&$end!==''&&$start>$end) throw new \InvalidArgumentException('开始日期不能晚于结束日期');
        $min=self::text($q,'minAmount');$max=self::text($q,'maxAmount');
        $min=$min===''?null:self::cents($min);$max=$max===''?null:self::cents($max);
        if ($min!==null&&$max!==null&&$min>$max) throw new \InvalidArgumentException('最小金额不能大于最大金额');
        $terms=[];foreach(['keyword','orderNo','memberKeyword','parentKeyword','payerKeyword','planCode'] as $key)$terms[$key]=self::text($q,$key);
        $items=array_values(array_filter($this->store->read()['payments']??[],function($p)use($status,$type,$channel,$start,$end,$min,$max,$terms){
            $date=substr($p['createdAt'],0,10);$amount=(int)$p['amountCents'];
            $fields=['orderNo'=>$p['orderNo']??'','memberKeyword'=>($p['memberLogin']??'').' '.($p['memberName']??''),'parentKeyword'=>$p['parentName']??'','payerKeyword'=>$p['payerName']??'','planCode'=>$p['planCode']??''];
            $fields['keyword']=implode(' ',$fields).' '.($p['remark']??'');
            foreach($terms as $key=>$needle) if (!self::contains($fields[$key],$needle)) return false;
            return ($status===''||$p['status']===$status)&&($type===''||$p['transactionType']===$type)&&($channel===''||$p['channel']===$channel)&&
                ($start===''||$date>=$start)&&($end===''||$date<=$end)&&($min===null||$amount>=$min)&&($max===null||$amount<=$max);
        }));
        usort($items,function($a,$b)use($sort,$direction){
            $cmp=$sort==='amount'?($a['amountCents']<=>$b['amountCents']):strcmp($a[$sort]??'',$b[$sort]??'');
            $cmp=$cmp?:strcmp($a['id'],$b['id']);return strtolower($direction)==='asc'?$cmp:-$cmp;
        });
        return self::pagination($items,$q)+self::totals($items);
    }

    public function wallet(string $memberId,string $action,array $data,string $actor,string $requestKey): array
    {
        if(!in_array($action,['recharge','debit'],true))throw new \InvalidArgumentException('钱包操作类型无效');
        $amount=self::cents($data['amount']??null);$remark=self::text($data,'remark');
        if($amount<1||$amount>100000000000)throw new \InvalidArgumentException('金额须为 0.01 至 1,000,000,000.00');
        if(!preg_match('/^[A-Za-z0-9_-]{8,100}$/D',$requestKey))throw new \InvalidArgumentException('缺少或无效的 Idempotency-Key');
        $key=hash('sha256',$actor.'|'.$requestKey);$hash=hash('sha256',json_encode([$memberId,$action,$amount,$remark],JSON_THROW_ON_ERROR));
        $result=[];
        $this->store->update(function(array $s)use($memberId,$action,$amount,$remark,$actor,$key,$hash,&$result){
            if(isset($s['walletReceipts'][$key])){
                if(!hash_equals($s['walletReceipts'][$key]['hash'],$hash))throw new \DomainException('相同请求编号的内容不同',409);
                $result=array_merge($s['walletReceipts'][$key]['data'], ['replayed'=>true]);return $s;
            }
            $index=null;foreach($s['members'] as $i=>$m)if((string)$m['id']===$memberId){$index=$i;break;}
            if($index===null)throw new \DomainException('会员不存在',404);
            $member=&$s['members'][$index];
            if(($member['status']??'ACTIVE')!=='ACTIVE')throw new \DomainException('会员当前状态不可操作',409);
            $before=self::cents($member['balance']);
            if($action==='debit'&&$before<$amount)throw new \DomainException('余额不足',409);
            $next=$action==='recharge'?$before+$amount:$before-$amount;
            if($next>999999999999)throw new \DomainException('余额已达到上限',409);
            $member['balance']=self::money($next);$member['updatedAt']=date('Y-m-d H:i:s');
            $row=['id'=>'pay_'.bin2hex(random_bytes(16)),'orderNo'=>'MANUAL-'.strtoupper(bin2hex(random_bytes(8))),
                'memberId'=>$memberId,'memberLogin'=>$member['login'],'memberName'=>$member['displayName'],'parentName'=>$member['parentName']??'',
                'planCode'=>$member['planCode']??'','transactionType'=>$action==='recharge'?'RECHARGE':'DEBIT','status'=>'POSTED','channel'=>'MANUAL',
                'amountCents'=>$amount,'amount'=>self::money($amount),'balanceBefore'=>self::money($before),'balanceAfter'=>self::money($next),
                'remark'=>$remark,'payerName'=>$actor,'createdAt'=>date('Y-m-d H:i:s')];
            $s['payments'][]=$row;
            $s['adminAudit'][]=['id'=>'audit_'.bin2hex(random_bytes(12)),'actor'=>$actor,'action'=>'WALLET_'.$row['transactionType'],'entityId'=>$row['id'],'memberId'=>$memberId,'amount'=>$row['amount'],'createdAt'=>$row['createdAt']];
            $result=['member'=>$member,'payment'=>$row];$s['walletReceipts'][$key]=['hash'=>$hash,'data'=>$result];
            unset($member);return $s;
        });
        return $result;
    }
}
