<?php
require_once __DIR__.'/issue-settlement-fixture.php';
function sidebar_settlement_fixture(array $s):array
{
    $s=issue_settlement_fixture($s);$owner=app\support\AccountDirectory::primary($s)['id'];
    $person=$s['salespersons'][0];$person['id']='settlement-person';$person['name']='结算业务员';$person['shortName']='结算';$person['email']='settlement-person@example.test';$person['accountType']='NORMAL';$s['salespersons'][]=$person;
    $s['orders'][1]['salespersonId']='settlement-person';$s['orders'][1]['salespersonName']='结算业务员';
    $s['issueCatalog']['markets']['MACAU']['current']='2026801';$s['issueCatalog']['markets']['HONGKONG']['current']='2026801';
    $s['orders'][]=array_merge($s['orders'][1],['id'=>'settlement-hk','lotteryCode'=>'HONGKONG','items'=>[['id'=>'hk-item','selection'=>[7],'number'=>7,'amount'=>'10.00','cents'=>1000]]]);
    return $s;
}
