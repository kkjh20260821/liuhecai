<?php
namespace app\support;

/** Read-only direct-invite statistics. The local counting policy is explicit, not a source-server claim. */
final class InvitationOrderService
{
    public function __construct(private JsonStore $store) {}

    private static function incomplete(): never
    {
        throw new AccountException('INVITE_ORDER_DATA_INCOMPLETE','订单统计数据不完整，请稍后重试',409);
    }

    private static function timestamp(mixed $value,\DateTimeZone $zone,\DateTimeZone $legacyZone): \DateTimeImmutable
    {
        if(!is_string($value)||!preg_match('/^\d{4}-\d{2}-\d{2}(?: \d{2}:\d{2}:\d{2}|T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-](?:0\d|1[0-4]):[0-5]\d))$/D',$value))self::incomplete();
        try {
            $date=new \DateTimeImmutable($value,$legacyZone);
            $errors=\DateTimeImmutable::getLastErrors();
            if($errors&&($errors['warning_count']||$errors['error_count']))self::incomplete();
            return $date->setTimezone($zone);
        } catch(\Exception $error) {
            if($error instanceof AccountException)throw $error;
            self::incomplete();
        }
    }

    public function history(string $owner,string $id,?\DateTimeImmutable $clock=null): array
    {
        // Authorization and records must come from the same store revision.
        $state=$this->store->read();$parent=AccountDirectory::find($state,$owner);
        if(!$parent||($parent['status']??'ACTIVE')!=='ACTIVE')throw new AccountException('AUTH_REQUIRED','请先登录',401);
        $child=AccountDirectory::find($state,$id);
        if(!$child||$id===$owner||($child['parentId']??null)!==$owner||($child['status']??'ACTIVE')==='DELETED')throw new AccountException('INVITE_NOT_FOUND','邀请账号不存在',404);

        $zone=new \DateTimeZone('Asia/Shanghai');$legacyZone=new \DateTimeZone(getenv('APP_TIMEZONE')?:'Asia/Shanghai');$now=($clock??new \DateTimeImmutable('now'))->setTimezone($zone);
        $anchor=$now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d');
        $end=new \DateTimeImmutable($anchor.' 17:00:00',$zone);$start=$end->modify('-30 days');
        $items=[];$indices=[];
        for($i=0;$i<30;$i++){
            $until=$end->modify('-'.$i.' days');$from=$until->modify('-1 day');$date=$until->format('Y-m-d');$indices[$date]=$i;
            $items[]=['businessDate'=>$date,'startsAt'=>$from->format(DATE_ATOM),'endsAt'=>$until->format(DATE_ATOM),'orderCount'=>0];
        }
        // Missing partitions belong to new accounts; explicitly malformed stored values are not empty history.
        if(array_key_exists('accountBusiness',$state)&&!is_array($state['accountBusiness']))self::incomplete();
        $partitions=$state['accountBusiness']??[];
        if(array_key_exists($id,$partitions)&&!is_array($partitions[$id]))self::incomplete();
        $partition=$partitions[$id]??[];
        if(array_key_exists('orders',$partition)&&!is_array($partition['orders']))self::incomplete();
        $business=AccountStore::snapshot($state,$id);$orders=$business['orders'];$seen=[];
        if(!is_array($orders))self::incomplete();
        foreach($orders as $order){
            if(!is_array($order))self::incomplete();
            if(!OrderLedger::active($order))continue;
            if(!is_string($order['ownerId']??null)||$order['ownerId']==='')self::incomplete();
            if(!OrderLedger::owned($order,$id))continue;
            $orderId=$order['id']??null;
            if(!is_string($orderId)||$orderId===''||isset($seen[$orderId]))self::incomplete();
            $seen[$orderId]=true;
            $created=self::timestamp($order['createdAt']??null,$zone,$legacyZone);
            if($created<$start||$created>=$end||$created>$now)continue;
            $date=($created->format('H:i:s')>='17:00:00'?$created->modify('+1 day'):$created)->format('Y-m-d');
            if(isset($indices[$date]))$items[$indices[$date]]['orderCount']++;
        }
        return [
            'account'=>array_intersect_key($child,array_flip(['id','login','displayName'])),
            'asOf'=>$now->format(DATE_ATOM),
            'scope'=>['timeZone'=>'Asia/Shanghai','legacyTimeZone'=>$legacyZone->getName(),'anchorDate'=>$anchor,'anchorTimeZone'=>'UTC','days'=>30,'dayEnd'=>'17:00','counted'=>'ACTIVE_ORDER_RECORDS','sourceCountVerified'=>false],
            'items'=>$items,'totalCount'=>array_sum(array_column($items,'orderCount')),
        ];
    }
}
