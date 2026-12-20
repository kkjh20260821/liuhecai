<?php
require_once __DIR__.'/issue-settlement-fixture.php';
function current_document_fixture(array $s):array
{
    $s=issue_settlement_fixture($s);$owner=app\support\AccountDirectory::primary($s)['id'];$base=$s['orders'][0];$s['orders']=[];
    $make=function($id,$raw,$market='MACAU')use($base){return array_replace($base,['id'=>$id,'requestId'=>'document-request-'.$id,'issueNumber'=>'2026802','lotteryCode'=>$market,'rawText'=>$raw,'sourceBatchId'=>'source-'.$id]);};
    $s['orders'][]=$make('doc-normal','特码07各10');$split=$make('doc-split','特码07各10');$split['sourceBatchId']='source-doc-normal';$s['orders'][]=$split;
    $s['orders'][]=$make('doc-duplicate','特码07各10');$s['orders'][]=$make('doc-unknown','天气很好');$s['orders'][]=$make('doc-review','特码07各10 合计20');$s['orders'][]=$make('doc-hk','特码08各10','HONGKONG');$manual=$make('doc-manual','');$s['orders'][]=$manual;
    $old=$make('doc-old','旧期原文不纳入');$old['issueNumber']='2026801';$s['orders'][]=$old;
    $child=$make('doc-child','特码07各10');$child['ownerId']='settlement-child';$s['accountBusiness']['settlement-child']['orders']=[$child];
    $s['quickTasks']=['failed-document'=>['taskId'=>'failed-document','ownerId'=>$owner,'salespersonId'=>'manager','rawText'=>'没识别的聊天','status'=>'FAILED','createdAt'=>'2026-11-28T11:00:00+08:00','input'=>['sourceLotteryCode'=>'MACAU','sourceIssueNumber'=>'2026802']]];
    $s['adminSessions']['child-scope']=['login'=>'child-statistics@example.test','roles'=>['ADMIN'],'permissions'=>['ORDER_STATISTICS'],'businessAccountId'=>'settlement-child','expiresAt'=>time()+3600];
    unset($s['currentDocumentRuns'],$s['currentDocumentSlots'],$s['currentDocumentCache']);return $s;
}
