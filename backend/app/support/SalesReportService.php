<?php
namespace app\support;

/** Local calendar-day reporting; source-site accounting boundaries remain unverified. */
final class SalesReportService
{
    public function __construct(private JsonStore $store) {}

    private static function date(array $query): string
    {
        if(array_diff(array_keys($query),['date']))throw new \InvalidArgumentException('业绩统计仅接受 date 参数');
        $date=$query['date']??null;
        if(!is_string($date)||!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$date)||!checkdate((int)substr($date,5,2),(int)substr($date,8,2),(int)substr($date,0,4)))throw new \InvalidArgumentException('日期须为有效的 YYYY-MM-DD');
        return $date;
    }

    private static function createdDay(mixed $value): ?string
    {
        if(!is_string($value)||!preg_match('/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2}):(\d{2})(?:\.\d{1,6})?(?:Z|[+-](?:0\d|1[0-4]):[0-5]\d)?$/D',$value,$m))return null;
        if(!checkdate((int)$m[2],(int)$m[3],(int)$m[1])||(int)$m[4]>23||(int)$m[5]>59||(int)$m[6]>59||preg_match('/[+-]14:(?!00)/',$value))return null;
        try{
            $zone=new \DateTimeZone('Asia/Shanghai');$date=new \DateTimeImmutable($value,$zone);
            $errors=\DateTimeImmutable::getLastErrors();
            if($errors&&($errors['warning_count']||$errors['error_count']))return null;
            return $date->setTimezone($zone)->format('Y-m-d');
        }catch(\Exception){return null;}
    }

    public function report(string $owner,array $query): array
    {
        $date=self::date($query);$state=$this->store->read();$people=$state['salespersons']??null;$ledger=$state['orders']??null;
        if(!is_array($people)||!is_array($ledger))throw new QuickParseException('业绩统计数据不完整','SALES_REPORT_DATA_INCOMPLETE',409);
        $rows=[];$groups=[];$known=[];$orders=[];$invalidDates=0;
        foreach($people as $person){
            if(!is_array($person)||(!is_string($person['id']??null)&&!is_int($person['id']??null))||(string)$person['id']==='')throw new QuickParseException('业务员目录不完整','SALES_REPORT_DATA_INCOMPLETE',409);
            $id=(string)$person['id'];
            if(isset($known[$id]))throw new QuickParseException('业务员目录重复','SALES_REPORT_DATA_INCOMPLETE',409);
            $known[$id]=$person;
            if($id==='manager'||($person['status']??'ACTIVE')==='DELETED')continue;
            $rows[$id]=['salespersonId'=>$id,'salesperson'=>$person['name']??'—'];$groups[$id]=[];
        }
        $seen=[];
        foreach($ledger as $order){
            if(!is_array($order))throw new QuickParseException('订单记录不完整','SALES_REPORT_DATA_INCOMPLETE',409);
            if(!OrderLedger::owned($order,$owner)||!OrderLedger::active($order))continue;
            $personId=$order['salespersonId']??'manager';
            if((!is_string($personId)&&!is_int($personId))||(string)$personId==='')throw new QuickParseException('订单业务员归属不完整','SALES_REPORT_DATA_INCOMPLETE',409);
            $id=(string)$personId;if($id==='manager')continue;
            $day=self::createdDay($order['createdAt']??null);
            if($day===null){$invalidDates++;continue;}
            if($day!==$date)continue;
            $orderId=$order['id']??null;
            if(!is_string($orderId)||$orderId===''||isset($seen[$orderId]))throw new QuickParseException('订单标识不完整或重复','SALES_REPORT_DATA_INCOMPLETE',409);
            $seen[$orderId]=true;
            if(!isset($rows[$id])){
                $rows[$id]=['salespersonId'=>$id,'salesperson'=>$order['salespersonName']??'—'];$groups[$id]=[];
            }
            $groups[$id][]=$order;$orders[]=$order;
        }
        foreach($rows as $id=>&$row)$row+=OrderDisplayProjection::summary($groups[$id]);unset($row);
        return ['date'=>$date,'rows'=>array_values($rows),'summary'=>OrderDisplayProjection::summary($orders),
            'scope'=>['basis'=>'LOCAL_CREATED_AT_CALENDAR_DAY','timeZone'=>'Asia/Shanghai','legacyTimeZone'=>'Asia/Shanghai',
                'startsAt'=>$date.'T00:00:00+08:00','endsAt'=>(new \DateTimeImmutable($date,new \DateTimeZone('Asia/Shanghai')))->modify('+1 day')->format('Y-m-d\T00:00:00P'),
                'allMarkets'=>true,'allIssues'=>true,'managerIncluded'=>false,'deletedOrdersIncluded'=>false,'deletedSalespeopleWithOrdersIncluded'=>true,
                'sourceScopeKnown'=>false,'excludedInvalidDateCount'=>$invalidDates],
            'viewRevision'=>hash('sha256',json_encode([$owner,$date,$people,$orders,$invalidDates],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR))];
    }
}
