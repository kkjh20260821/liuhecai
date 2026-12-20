<?php
namespace app\support;

/** Current-issue item projections. Raw stake never stands in for unknown share or settlement. */
final class DataCenterService
{
    public const GROUPS=['TEMA'=>'特码','PINGMA'=>'平码','PINGTEWEI'=>'平特尾','PINGTEXIAO'=>'平特肖','LIANMA'=>'连码','BUZHONG'=>'不中','XIAOLIAN'=>'生肖连','WEILIAN'=>'尾数连'];
    public function __construct(private JsonStore $store) {}
    private static function money(int $cents): string { return number_format($cents/100,2,'.',''); }
    private static function group(string $play): string
    {
        $rule=PlayRules::definitions()[$play];
        if($rule['size']===1)return array_search($play,self::GROUPS,true);
        return $rule['single']?'BUZHONG':($rule['kind']==='号码'?'LIANMA':($rule['kind']==='生肖'?'XIAOLIAN':'WEILIAN'));
    }
    private static function groupCode(array $query): string
    {
        $code=OrderQuery::text($query,'playCode','TEMA');
        if(in_array($code,self::GROUPS,true))$code=array_search($code,self::GROUPS,true);
        if(!isset(self::GROUPS[$code]))throw new \InvalidArgumentException('数据中心玩法分类无效');
        return $code;
    }
    private function context(string $owner,array $query): array
    {
        $state=$this->store->read();$lottery=OrderQuery::text($query,'lotteryCode','MACAU');
        if($lottery==='HONG_KONG')$lottery='HONGKONG';
        $current=IssueCatalog::current($state,$lottery);
        $issue=OrderQuery::text($query,'issueNumber',$current['issueNumber']);
        if($issue!==$current['issueNumber'])throw new QuickParseException('当前期已变化，请刷新数据中心','ISSUE_CHANGED',409);
        $person=OrderQuery::text($query,'salespersonId');
        $all=OrderQuery::text($query,'allSalespeople','true');
        if(!in_array($all,['true','false','1','0'],true))throw new \InvalidArgumentException('业务员范围无效');
        if($person===''&&in_array($all,['false','0'],true))$person='manager';
        if($person!=='')MembershipEntitlements::assertSnapshotFeature($state,'SALESPERSON_VIEW');
        if($person!==''&&!array_filter($state['salespersons'],fn($p)=>(string)$p['id']===$person))throw new QuickParseException('业务员不存在','SALESPERSON_NOT_FOUND',404);
        $view=OrderQuery::text($query,'view','amount');if(!in_array($view,['amount','frequency'],true))throw new \InvalidArgumentException('数据中心视图无效');
        if($view==='frequency')MembershipEntitlements::assertSnapshotFeature($state,'FREQUENCY_RANK');
        $orders=array_values(array_filter(OrderLedger::visible($state,$owner),fn($o)=>($o['lotteryCode']??'MACAU')===$lottery&&$o['issueNumber']===$issue&&($person===''||(string)$o['salespersonId']===$person)));
        $zodiac=ZodiacConfig::forIssue($state,$issue);
        $entitlement=MembershipEntitlements::fromBusinessSnapshot($state);
        $revision=self::revisionForState($state,$owner,$lottery,$issue,$person,$view,$zodiac,$entitlement['entitlementRevision']??null);
        $expected=OrderQuery::text($query,'viewRevision');
        if($expected!==''&&!hash_equals($revision,$expected))throw new QuickParseException('数据中心内容已变化，请刷新后重新查看来源','DATA_CENTER_CHANGED',409);
        return [$state,$orders,['lotteryCode'=>$lottery,'issueNumber'=>$issue,'businessDate'=>$current['businessDate'],'issueStatus'=>$current['status'],'salespersonId'=>$person,'view'=>$view,'viewRevision'=>$revision,'zodiacConfig'=>$zodiac,'entitlementRevision'=>$entitlement['entitlementRevision']??null]];
    }
    /** Stable content revision shared with write services that must lock a read snapshot. */
    public static function revisionForState(array $state,string $owner,string $lottery,string $issue,string $person,string $view,array $zodiac,?string $entitlementRevision): string
    {
        $current=IssueCatalog::current($state,$lottery);
        $orders=array_values(array_filter(OrderLedger::visible($state,$owner),fn($order)=>($order['lotteryCode']??'MACAU')===$lottery
            &&($order['issueNumber']??null)===$issue&&($person===''||(string)($order['salespersonId']??'')===$person)));
        $replenishments=array_values(array_filter($state['temaReplenishments']??[],fn($row)=>is_array($row)
            &&($row['ownerId']??null)===$owner&&($row['lotteryCode']??null)===$lottery&&($row['issueNumber']??null)===$issue));
        return hash('sha256',json_encode([$lottery,$current,$person,$view,$zodiac,$entitlementRevision,$orders,$replenishments],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
    }
    private static function zodiac(int $number,string $issue,?string $yearZodiac=null): string
    {
        return ZodiacConfig::number($number,$yearZodiac??ZodiacConfig::defaultZodiac((int)substr($issue,0,4)));
    }
    private static function selection(array $item,string $play): string
    {
        $kind=PlayRules::definitions()[$play]['kind'];
        $values=PlayRules::selection($item['selection']??[$item['number']??''],$kind);
        return implode(',',array_map(fn($n)=>$kind==='尾数'?$n.'尾':(string)$n,$values));
    }
    private static function records(array $orders): array
    {
        $records=[];
        foreach($orders as $order){
            if(!isset(PlayRules::definitions()[$order['playName']??'']))continue;
            $settlement=DataCenterSettlementProjection::order($order);
            foreach(OrderLedger::items($order) as $item){
                $cents=PlayRules::cents($item['amount']);
                $records[]=['itemId'=>$item['id'],'orderId'=>$order['id'],'issueNumber'=>$order['issueNumber'],
                    'createdAt'=>$order['createdAt'],'salesperson'=>$order['salespersonName']??'—','salespersonId'=>$order['salespersonId'],
                    'playCode'=>PlayRules::codes()[$order['playName']],'groupCode'=>self::group($order['playName']),'groupName'=>$order['playName'],
                    'selection'=>self::selection($item,$order['playName']),'betNumber'=>$item['betNumber'],
                    'odds'=>$item['odds'],'amount'=>self::money($cents),'amountCents'=>$cents,
                    'shareRate'=>$order['configSnapshot']['shareRate']??null,'shareAmount'=>null,
                    'rebateRate'=>$item['rebateRate'],'rawText'=>$order['rawText']??$order['selectionText']??'',
                    'status'=>$order['status'],'settlement'=>$settlement['items'][$item['id']]??['status'=>$settlement['status']]];
            }
        }
        return $records;
    }
    private static function emptyRow(string $code,string $selection,?int $number,string $issue,string $groupName,?string $playCode=null,?string $yearZodiac=null): array
    {
        return ['key'=>($playCode??$code).':'.$selection,'playCode'=>$playCode,'groupName'=>$groupName,'number'=>$number,'selection'=>$selection,
            'zodiac'=>$number===null?null:self::zodiac($number,$issue,$yearZodiac),'amount'=>'0.00','betCount'=>0,'averageOdds'=>null,
            'profitLoss'=>null,'projectedProfitLoss'=>null,'replenishmentAmount'=>null,'won'=>null,
            '_cents'=>0,'_weighted'=>0.0,'_knownOdds'=>true];
    }
    public function snapshot(string $owner,array $query=[]): array
    {
        [$state,$orders,$context]=$this->context($owner,$query);$code=self::groupCode($query);$records=self::records($orders);$rows=[];$groups=[];$groupRecords=[];$selectionRecords=[];
        // A raw-store invocation is kept for isolated legacy service fixtures;
        // live requests always receive the resolved AccountStore projection.
        if(is_array($state['_entitlements']??null))$frequencyAvailable=($state['_entitlements']['active']??false)&&in_array('FREQUENCY_RANK',$state['_entitlements']['features']??[],true);
        else { $rawOwner=(string)($state['_account']['id']??$state['identity']['id']??AccountDirectory::primary($state)['id']);$frequencyAvailable=MembershipEntitlements::has($state,$rawOwner,'FREQUENCY_RANK'); }
        foreach(self::GROUPS as $key=>$name)$groups[$key]=['code'=>$key,'name'=>$name,'recordedAmount'=>'0.00','itemCount'=>0,'grossAmount'=>null,'replenishmentAmount'=>null,'netAmount'=>null,'playerWinlose'=>null,'hedgeWinlose'=>null,'winlose'=>null,'_cents'=>0];
        $layout=in_array($code,['TEMA','PINGMA'],true)?'NUMBER':(in_array($code,['PINGTEWEI','PINGTEXIAO'],true)?'SELECTION':'COMBINATION');
        if($layout==='NUMBER')foreach(range(1,49) as $n)$rows[(string)$n]=self::emptyRow($code,(string)$n,$n,$context['issueNumber'],self::GROUPS[$code],yearZodiac:$context['zodiacConfig']['yearZodiac']);
        elseif($code==='PINGTEWEI')foreach(range(0,9) as $n)$rows[$n.'尾']=self::emptyRow($code,$n.'尾',null,$context['issueNumber'],self::GROUPS[$code]);
        elseif($code==='PINGTEXIAO')foreach(range(1,12) as $n){$z=self::zodiac($n,$context['issueNumber'],$context['zodiacConfig']['yearZodiac']);$rows[$z]=self::emptyRow($code,$z,null,$context['issueNumber'],self::GROUPS[$code]);}
        foreach($records as $record){
            $groupRecords[$record['groupCode']][]=$record;
            $groups[$record['groupCode']]['_cents']+=$record['amountCents'];$groups[$record['groupCode']]['itemCount']++;
            if($record['groupCode']!==$code)continue;
            $key=$layout==='COMBINATION'?$record['playCode'].':'.$record['selection']:$record['selection'];
            $selectionRecords[$key][]=$record;
            $rows[$key]??=self::emptyRow($code,$record['selection'],null,$context['issueNumber'],$record['groupName'],$record['playCode']);
            $rows[$key]['_cents']+=$record['amountCents'];$rows[$key]['betCount']++;
            if($record['odds']===null||!is_numeric($record['odds'])||!is_finite((float)$record['odds']))$rows[$key]['_knownOdds']=false;
            else $rows[$key]['_weighted']+=$record['amountCents']*(float)$record['odds'];
        }
        $settledIssue=$context['issueStatus']==='SETTLED';$settlement=DataCenterSettlementProjection::aggregate($records,$settledIssue);
        if(count(array_unique(array_column($records,'orderId')))!==count($orders)){$settlement['status']='INCOMPLETE';$settlement['money']=array_fill_keys(DataCenterSettlementProjection::FIELDS,null);}
        foreach($groups as &$group)$group['settlement']=DataCenterSettlementProjection::aggregate($groupRecords[$group['code']]??[],$settledIssue);unset($group);
        foreach($rows as $key=>&$row){$rowRecords=$selectionRecords[$key]??[];$row['settlement']=DataCenterSettlementProjection::aggregate($rowRecords,$settledIssue);
            if($row['settlement']['status']==='SETTLED'){$row['profitLoss']=$row['settlement']['money']['operatorNet'];$row['won']=(bool)array_filter($rowRecords,fn($r)=>$r['settlement']['won']);}
        }unset($row);
        $replenishmentByNumber=[];$replenishmentCents=0;
        if($code==='TEMA')foreach($state['temaReplenishments']??[] as $operation){
            if(!is_array($operation)||($operation['ownerId']??null)!==($state['_account']['id']??$owner)
                ||($operation['lotteryCode']??null)!==$context['lotteryCode']||($operation['issueNumber']??null)!==$context['issueNumber'])continue;
            foreach($operation['items']??[] as $item){
                $number=(int)($item['number']??0);$amount=PlayRules::cents($item['amount']??null);
                if($number<1||$number>49)continue;
                $replenishmentByNumber[$number]=($replenishmentByNumber[$number]??0)+$amount;$replenishmentCents+=$amount;
            }
        }
        if($code==='TEMA'){
            foreach($rows as &$row){$number=(int)($row['number']??0);$row['replenishmentAmount']=self::money($replenishmentByNumber[$number]??0);}unset($row);
            $groups['TEMA']['replenishmentAmount']=self::money($replenishmentCents);
        }
        foreach($groups as &$group){$group['recordedAmount']=self::money($group['_cents']);unset($group['_cents']);}unset($group);
        foreach($rows as &$row){$row['amount']=self::money($row['_cents']);$row['averageOdds']=$row['_cents']&&$row['_knownOdds']?round($row['_weighted']/$row['_cents'],4):null;$row['hasSource']=$row['betCount']>0;unset($row['_cents'],$row['_weighted'],$row['_knownOdds']);if(!$frequencyAvailable)unset($row['betCount']);}unset($row);
        if(!$frequencyAvailable)foreach($groups as &$group)unset($group['itemCount']);unset($group);
        $manager=current(array_filter($state['salespersons'],fn($p)=>$p['id']==='manager'))?:[];
        $odds=PlayConfig::context($manager,'TE_MA')['oddsA'];
        $owner=(string)($state['_account']['id']??AccountDirectory::primary($state)['id']);
        $entitlement=MembershipEntitlements::fromBusinessSnapshot($state)??MembershipEntitlements::resolve($state,$owner);
        $windowEnd=self::windowTimestamp($context['lotteryCode'],$state);
        $storageAvailable=!($this->store instanceof AccountStore)||!($this->store->rootStore() instanceof MySqlStore)||$this->store->rootStore()->normalizedReplenishmentReady();
        $replenishmentAvailable=$storageAvailable&&$code==='TEMA'&&($entitlement['active']??false)&&in_array('ADMIN_REPLENISHMENT',$entitlement['features']??[],true)
            &&$context['issueStatus']!=='SETTLED'&&($windowEnd===null||$windowEnd>time());
        return $context+['code'=>$code,'name'=>self::GROUPS[$code],'layout'=>$layout,'rows'=>array_values($rows),'groups'=>array_values($groups),'frequencyAvailable'=>$frequencyAvailable,
            'replenishmentOdds'=>$odds,'amountBasis'=>'RECORDED','riskAvailable'=>false,'replenishmentAvailable'=>$replenishmentAvailable,'replenishmentStorageAvailable'=>$storageAvailable,'settlement'=>$settlement,
            'calculationBasis'=>'LOCAL_RECORDED_ESTIMATE','notes'=>[$settlement['settledRowCount']?'输赢读取已保存的本地参考结算回执，为收单方净额；风险预估与补货日志不参与结算。':'本地补货试算仅以已录金额估算；占成、预计输赢和结算口径仍未核实。']];
    }

    /** Published HomeView detail DTO, projected only from the local account read model. */
    public function details(string $owner,array $query=[]): array
    {
        $snapshot=$this->snapshot($owner,$query);
        $rows=array_map(static fn(array $row): array=>[
            'playCode'=>$row['playCode']??null,'groupName'=>$row['groupName']??null,
            'number'=>$row['number']??null,'selection'=>$row['selection'],
            'zodiac'=>$row['zodiac']??null,'amount'=>(float)$row['amount'],
            'profitLoss'=>$row['profitLoss']??null,'betCount'=>$row['betCount']??null,
            'averageOdds'=>$row['averageOdds'],'replenishmentAmount'=>$row['replenishmentAmount']??null,
            'won'=>$row['won']??null,
            'settlement'=>$row['settlement'],
        ],$snapshot['rows']);
        return ['code'=>$snapshot['code'],'name'=>$snapshot['name'],'layout'=>$snapshot['layout'],'rows'=>$rows,
            'settlement'=>$snapshot['settlement'],'scope'=>['source'=>'LOCAL_ACCOUNT_ORDERS','readOnly'=>true,'settlementVerified'=>false,'localSettlementBasis'=>DataCenterSettlementProjection::BASIS]];
    }

    /** The source number endpoint has extra risk fields which remain unknown locally. */
    public function temaNumbers(string $owner,array $query=[]): array
    {
        $query['playCode']='TEMA';
        $snapshot=$this->snapshot($owner,$query);
        return array_map(static fn(array $row): array=>[
            'number'=>$row['number'],'zodiac'=>$row['zodiac'],'amount'=>(float)$row['amount'],
            'profitLoss'=>$row['profitLoss'],'betCount'=>$row['betCount']??null,
            'averageOdds'=>$row['averageOdds'],'replenishmentAmount'=>$row['replenishmentAmount']??null,
            'remainingPayout'=>null,'projectedProfitLoss'=>$row['projectedProfitLoss'],
            'settlement'=>$row['settlement'],
        ],$snapshot['rows']);
    }

    private static function windowTimestamp(string $lottery,array $state): ?int
    {
        try{$row=IssueCatalog::current($state,$lottery);}catch(\Throwable){return null;}
        $end=$row['endsAt']??null;if(!is_string($end)||$end==='')return null;
        try{$date=new \DateTimeImmutable($end,new \DateTimeZone('Asia/Shanghai'));$errors=\DateTimeImmutable::getLastErrors();
            if($errors&&($errors['warning_count']||$errors['error_count']))return null;return $date->getTimestamp();}
        catch(\Throwable){return null;}
    }
    public function sources(string $owner,array $query): array
    {
        [, $orders,$context]=$this->context($owner,$query);
        $play=PlayRules::name(OrderQuery::text($query,'playCode'));
        $selection=OrderQuery::text($query,'selection');
        if(mb_strlen($selection)>200||$selection==='')throw new \InvalidArgumentException('下注内容无效');
        $rule=PlayRules::definitions()[$play];
        $values=explode(',',$selection);$values=PlayRules::selection($values,$rule['kind']);
        if(count($values)!==$rule['size'])throw new \InvalidArgumentException('下注内容与玩法不匹配');
        $selection=self::selection(['selection'=>$values],$play);
        $page=OrderQuery::text($query,'page','1');$size=OrderQuery::text($query,'pageSize','10');
        if(!preg_match('/^[1-9]\d{0,5}$/D',$page)||!in_array($size,['10','20','50'],true))throw new \InvalidArgumentException('来源分页参数无效');
        $code=PlayRules::codes()[$play];$rows=array_values(array_filter(self::records($orders),fn($r)=>$r['playCode']===$code&&$r['selection']===$selection));
        usort($rows,fn($a,$b)=>strcmp($b['createdAt'],$a['createdAt'])?:strcmp($b['itemId'],$a['itemId']));
        $total=count($rows);$cents=array_sum(array_column($rows,'amountCents'));$rows=array_slice($rows,((int)$page-1)*(int)$size,(int)$size);
        foreach($rows as &$row)unset($row['amountCents']);unset($row);
        return $context+['items'=>$rows,'total'=>$total,'page'=>(int)$page,'pageSize'=>(int)$size,'hasMore'=>(int)$page*(int)$size<$total,'totalAmount'=>self::money($cents),'playCode'=>$code,'playName'=>$play,'selection'=>$selection];
    }
}
