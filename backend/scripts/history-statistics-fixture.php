<?php
require_once __DIR__.'/export-fixture.php';
function history_statistics_fixture(): array
{
    $state=export_fixture(3);$old=$state['issueCatalog']['markets']['MACAU']['current'];
    foreach($state['orders'] as &$order){$won=$order['id']==='export_order_1';$order['status']='SETTLED';$order['winAmount']=$won?'470.00':'0.00';$order['settlementAmount']=$won?'460.40':'-9.60';$order['items'][0]['winAmount']=$order['winAmount'];if(!$won){$order['items'][0]['number']=8;$order['items'][0]['selection']=[8];}}unset($order);
    foreach($state['issueCatalog']['markets']['MACAU']['items'] as &$row)if($row['issueNumber']===$old){$row['status']='SETTLED';$row['numbers']=[1,2,3,4,5,6];$row['special']=7;}unset($row);
    $state['issueCatalog']['markets']['MACAU']['current']='2026999';
    $state['issueCatalog']['markets']['MACAU']['items'][]=['issueNumber'=>'2026999','businessDate'=>date('Y-m-d',time()+86400),'openAt'=>date('Y-m-d H:i:s',time()-3600),'drawAt'=>date('Y-m-d H:i:s',time()+86400),'status'=>'OPEN','numbers'=>[],'special'=>null];
    $foreign=$state['orders'][0];$foreign['id']='foreign-history-order';$foreign['ownerId']='outsider';$state['orders'][]=$foreign;
    return $state;
}
