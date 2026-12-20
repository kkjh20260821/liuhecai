<?php
namespace app\support;

/** Sidebar read model over persisted settlement fields; never calculates an award. */
final class SalesSettlementReadService
{
    public function __construct(private JsonStore $store) {}
    public function listing(string $owner,array $query):array
    {
        if(array_diff(array_keys($query),['lotteryCode','issueNumber']))throw new \InvalidArgumentException('侧栏结算只接受彩种与期号');
        $market=$query['lotteryCode']??null;if(!is_string($market)||!in_array($market,['MACAU','HONGKONG','HONG_KONG'],true))throw new \InvalidArgumentException('彩种参数无效');if($market==='HONG_KONG')$market='HONGKONG';
        $issue=$query['issueNumber']??null;if(!is_string($issue)||!preg_match('/^20\d{5}$/D',$issue))throw new \InvalidArgumentException('期号参数无效');
        $s=$this->store->read();if(IssueCatalog::current($s,$market)['issueNumber']!==$issue)throw new QuickParseException('当前期已变化，请刷新侧栏','ISSUE_CHANGED',409);
        $limit=OrderViewPolicy::limit($s,$owner);$people=[];
        foreach($s['salespersons']??[] as $p){if(($p['status']??'ACTIVE')==='DELETED')continue;$id=$p['id']??null;
            if((!is_string($id)&&!is_int($id))||(string)$id===''||isset($people[(string)$id]))throw new QuickParseException('业务员目录不完整或重复','SETTLEMENT_DATA_INCOMPLETE',409);$people[(string)$id]=$p;
        }
        $people=['manager'=>$people['manager']??['id'=>'manager','name'=>'管理员/补货']]+$people;
        $identity=$s['_account']??AccountDirectory::find($s,$owner);if(!$identity||($identity['id']??null)!==$owner)throw new AccountException('ACCOUNT_NOT_FOUND','账号范围不匹配',404);
        $visible=OrderLedger::visible($s,$owner);$whole=OrderViewPolicy::window($visible,$market,$issue,null);$limited=$limit!==null&&count($whole)>$limit;
        $orders=$limit===null?$whole:array_slice($whole,0,$limit);$groups=[];$seen=[];
        foreach($orders as $o){$id=(string)($o['salespersonId']??'manager');if(!isset($people[$id]))continue;
            if(!is_string($o['id']??null)||$o['id']===''||isset($seen[$o['id']]))throw new QuickParseException('订单标识不完整或重复','SETTLEMENT_DATA_INCOMPLETE',409);$seen[$o['id']]=true;$groups[$id][]=$o;
        }
        $rows=[];foreach($people as $id=>$p){$group=$groups[$id]??[];$pending=count(array_filter($group,fn($o)=>($o['status']??null)!=='SETTLED'));
            $amount=$pending?null:OrderDisplayProjection::summary($group)['settlement'];
            $email=$id==='manager'?$identity['login']:($p['email']??$p['account']??'salesperson:'.$id);
            if(!is_string($email)||trim($email)==='')$email='salesperson:'.$id;
            $rows[]=['salespersonId'=>(string)$id,'email'=>$email,'settlement'=>$amount,'lotteryCode'=>$market,'issueNumber'=>$issue,
                'status'=>$pending?'PENDING':($amount===null?'INCOMPLETE':($group?'SETTLED':'EMPTY')),'orderCount'=>count($group),'pendingOrderCount'=>$pending,
                'scope'=>['basis'=>'LOCAL_PERSISTED_PLAYER_NET','orderViewLimit'=>$limit,'viewLimited'=>$limited,'includesRemoteWechat'=>false,'sourceFormulaProven'=>false]];
        }return $rows;
    }
}
