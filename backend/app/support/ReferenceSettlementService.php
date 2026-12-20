<?php
namespace app\support;

/** Owner-scoped read-only bridge from actual order snapshots to the reference model. */
final class ReferenceSettlementService
{
    public function __construct(private JsonStore $store){}
    private function snapshot(string $owner,string $id):array
    {
        $state=$this->store->read();$order=OrderLedger::find($state,$owner,$id);OrderViewPolicy::assertOrder($state,$owner,$order);
        $order['items']=array_values(array_filter($order['items'],fn($item)=>empty($item['deletedAt'])&&($item['status']??'')!=='DELETED'));
        $saved=null;
        foreach(IssueCatalog::market($state,$order['lotteryCode'])['items'] as $row)if($row['issueNumber']===$order['issueNumber']&&count($row['numbers']??[])===6&&isset($row['special'])){
            $saved=['numbers'=>[...$row['numbers'],$row['special']],'status'=>$row['status'],'source'=>$state['issueCatalog']['source']??null,'drawAt'=>$row['drawAt']??null];break;
        }
        return [$order,$saved];
    }
    public function context(string $owner,string $id):array
    {
        [$order,$saved]=$this->snapshot($owner,$id);$config=$order['configSnapshot']??[];
        return ['orderId'=>$id,'orderRevision'=>$order['revision'],'lotteryCode'=>$order['lotteryCode'],'issueNumber'=>$order['issueNumber'],'playCode'=>$order['playCode'],'playName'=>$order['playName'],
            'salespersonName'=>$order['salespersonName']??null,'totalAmount'=>$order['totalAmount'],'itemIds'=>array_column($order['items'],'id'),
            'modelVersion'=>ReferenceSettlementCalculator::VERSION,'configSnapshotHash'=>ParserRuleConfig::digest($config),
            'terms'=>array_intersect_key($config,array_flip(['oddsA','oddsB','rebateEnabled','rebateRate','rebateRateB','shareRate','zodiacConfig'])),'savedDraw'=>$saved,
            'drawCheck'=>$saved?ParserRuleConfig::digest([$saved['numbers'],$saved['source'],$saved['drawAt']]):null];
    }
    public function preview(string $owner,string $id,array $input):array
    {
        [$order,$saved]=$this->snapshot($owner,$id);
        if(array_diff(array_keys($input),['expectedRevision','modelVersion','oddsMode','drawMode','numbers','expectedDrawCheck']))throw new \InvalidArgumentException('试算不能提交赔率、返水、占成或其他未知字段');
        if(!is_int($input['expectedRevision']??null)||$input['expectedRevision']!==$order['revision'])throw new QuickParseException('原单已变化，请重新读取核对','ORDER_CHANGED',409);
        if(($input['modelVersion']??null)!==ReferenceSettlementCalculator::VERSION)throw new QuickParseException('试算规则已变化，请重新读取核对','SETTLEMENT_MODEL_CHANGED',409);
        if(!in_array($input['drawMode']??null,['SAVED','MANUAL'],true))throw new \InvalidArgumentException('请选择已保存或手动七球');
        if($input['drawMode']==='SAVED'){
            if(array_key_exists('numbers',$input))throw new \InvalidArgumentException('已保存模式不能附带手动号码');
            if(!$saved)throw new QuickParseException('该期尚无已保存七球，可手动输入用于试算','DRAW_NOT_AVAILABLE',409);
            $check=ParserRuleConfig::digest([$saved['numbers'],$saved['source'],$saved['drawAt']]);
            if(!is_string($input['expectedDrawCheck']??null)||!hash_equals($check,$input['expectedDrawCheck']))throw new QuickParseException('已保存的开奖结果已变化，请重新读取核对','DRAW_CHANGED',409);
            $numbers=$saved['numbers'];
        }else{
            if(array_key_exists('expectedDrawCheck',$input))throw new \InvalidArgumentException('手动试算不能附带已保存结果核对值');
            $numbers=$input['numbers']??null;
            if(!is_array($numbers)||!array_is_list($numbers)||count($numbers)!==7)throw new \InvalidArgumentException('手动试算须填写六个正码和一个特码');
        }
        $draw=['lotteryCode'=>$order['lotteryCode'],'issueNumber'=>$order['issueNumber'],'numbers'=>array_slice($numbers,0,6),'special'=>$numbers[6]];
        $policy=['version'=>ReferenceSettlementCalculator::VERSION,'oddsMode'=>$input['oddsMode']??null,'rebateBasis'=>'ALL_STAKES','shareBasis'=>'OPERATOR_NET'];
        try{$out=ReferenceSettlementCalculator::calculate($order,$draw,$policy);}catch(\OverflowException $e){throw new QuickParseException($e->getMessage(),'SETTLEMENT_AMOUNT_OUT_OF_RANGE',422);}
        $out['orderRevision']=$order['revision'];$out['drawSource']=$input['drawMode']==='SAVED'?['kind'=>'CATALOG','source'=>$saved['source'],'drawAt'=>$saved['drawAt']]:['kind'=>'MANUAL','source'=>null,'drawAt'=>null];
        $labels=array_column($order['items'],'label','id');
        foreach($out['items'] as &$item){$item['label']=$labels[$item['itemId']];foreach($item as $key=>$value)if(str_ends_with($key,'Cents'))$item[$key]=(string)$value;}unset($item);
        $out['totals']=array_map(fn($v)=>(string)$v,$out['totals']);$out['resultCheck']=ParserRuleConfig::digest([$order,$draw,$policy,$out]);
        return $out;
    }
}
