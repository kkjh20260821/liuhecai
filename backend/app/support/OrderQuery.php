<?php
namespace app\support;

use InvalidArgumentException;

/** Reads the local current-issue order ledger without inventing settlement values. */
final class OrderQuery
{
    public static function text(array $query, string $key, string $default=''): string
    {
        $value=$query[$key]??$default;
        if(!is_string($value)&&!is_int($value))throw new InvalidArgumentException($key.' 参数格式错误');
        return trim((string)$value);
    }

    private static function positive(array $query, string $key, int $default, int $max): int
    {
        $value=self::text($query,$key,(string)$default);
        if(!preg_match('/^[1-9]\d*$/D',$value)||strlen($value)>9||(int)$value>$max)throw new InvalidArgumentException($key.' 超出允许范围');
        return (int)$value;
    }

    public static function page(array $orders, array $query, string $lottery, string $issue, ?int $viewLimit=null): array
    {
        $page=self::positive($query,'page',1,1000000);
        $size=self::positive($query,'pageSize',50,200);
        $person=self::text($query,'salespersonId');
        $all=self::text($query,'allSalespeople','true');
        if(!in_array($all,['true','false','1','0'],true))throw new InvalidArgumentException('业务员范围无效');
        if($person===''&&in_array($all,['false','0'],true))$person='manager';
        $keyword=self::text($query,'keyword');
        if(mb_strlen($keyword)>500)throw new InvalidArgumentException('搜索内容不能超过 500 字');
        $tokens=preg_split('/\s+/u',mb_strtolower($keyword),-1,PREG_SPLIT_NO_EMPTY);
        $status=self::text($query,'status');
        if(!in_array($status,['','RECORDED','PENDING','SETTLED','ERROR'],true))throw new InvalidArgumentException('订单状态无效');
        $matches=static function(array $order)use($lottery,$issue,$person,$tokens,$status): bool {
            if(!OrderLedger::active($order))return false;
            if(($order['lotteryCode']??'MACAU')!==$lottery||$order['issueNumber']!==$issue)return false;
            if($person!==''&&($order['salespersonId']??'manager')!==$person)return false;
            if($status!==''&&($order['status']??'')!==$status)return false;
            // Parsed orders search their source; manual entries have selection text only.
            $text=mb_strtolower((string)($order['rawText']??$order['selectionText']??''));
            foreach($tokens as $token)if(!str_contains($text,$token))return false;
            return true;
        };
        $items=array_reverse(array_values(array_filter($orders,$matches)));
        $current=OrderViewPolicy::window($orders,$lottery,$issue,null);
        $window=$viewLimit===null?$current:array_slice($current,0,$viewLimit);
        $visible=array_values(array_filter($window,$matches));
        $total=count($items);
        $rows=array_slice($visible,($page-1)*$size,$size);
        // All pages from the same filtered content share a revision, including same-count edits.
        $revision=hash('sha256',json_encode([$lottery,$issue,$person,$tokens,$status,$items],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
        if($viewLimit!==null)$revision=hash('sha256',json_encode([$revision,$viewLimit,$current],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
        return ['items'=>$rows,'rows'=>$rows,'total'=>$total,'visibleTotal'=>count($visible),
            'viewLimit'=>$viewLimit,'viewLimited'=>count($visible)<$total,
            'page'=>$page,'pageSize'=>$size,'hasMore'=>$page*$size<count($visible),'viewRevision'=>$revision,
            'lotteryCode'=>$lottery,'issueNumber'=>$issue,
            'summary'=>OrderDisplayProjection::summary($items)];
    }
}
