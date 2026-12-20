<?php
require_once __DIR__.'/issue-settlement-fixture.php';
function settlement_review_fixture(array $s):array
{
    $s=issue_settlement_fixture($s);$s['orders'][1]['status']='ERROR';$s['orders'][1]['rawText']='特码08各10';unset($s['orders'][1]['configSnapshot']['shareRate']);
    $s['accountBusiness']['settlement-child']['orders'][0]['status']='ERROR';$s['accountBusiness']['settlement-child']['orders'][0]['rawText']='无效原文';
    return $s;
}
