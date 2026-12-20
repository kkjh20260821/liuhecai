<?php
require_once __DIR__.'/issue-settlement-fixture.php';
function issue_deletion_fixture(array $s):array
{
    $s=issue_settlement_fixture($s);$s['orders'][0]['requestId']='original-request-0001';$cancelled=$s['orders'][1];$cancelled['id']='deletion-cancelled';$cancelled['status']='DELETED';$s['orders'][]=$cancelled;
    $s['walletBalances']=['demo-account'=>50000,'settlement-child'=>7000];
    $s['lastRequestIds']['original-receipt']=['hash'=>str_repeat('a',64),'response'=>['order'=>$s['orders'][0]]];
    $outside=$s['orders'][0];$outside['id']='deletion-outside';$outside['requestId']='outside-request-0001';$outside['lotteryCode']='HONGKONG';$outside['items'][0]['id']='outside-item';$s['orders'][]=$outside;
    $later=$outside;$later['id']='deletion-next';$later['lotteryCode']='MACAU';$later['issueNumber']='2026802';$later['requestId']='later-request-0001';$later['items'][0]['id']='later-item';$s['orders'][]=$later;
    $s['issueSettings']['macau']='10:00';$s['accountBusiness']['settlement-child']['issueSettings']=['macau'=>'09:00'];
    $s['lotteryManagement']['MACAU']=['revision'=>1,'autoMode'=>false,'openTime'=>'10:00:00','drawTime'=>'20:00:00','managedIssues'=>[]];foreach(['2026801','2026802'] as $issue)$s['lotteryManagement']['MACAU']['managedIssues'][$issue]=['revision'=>1,'accountOpening'=>true];
    $task=fn($id,$at)=>['taskId'=>$id,'ownerId'=>'demo-account','status'=>'FAILED','createdAt'=>$at,'updatedAt'=>$at,'orderIds'=>[],'rawText'=>'留存测试原文','input'=>['sourceLotteryCode'=>'MACAU','sourceIssueNumber'=>'2026801']];
    $s['quickTasks']=['before'=>$task('work-before','2026-11-27T09:59:59+08:00'),'start'=>$task('work-start','2026-11-27T10:00:00+08:00'),'end'=>$task('work-end','2026-11-28T10:00:00+08:00')];
    $s['accountBusiness']['settlement-child']['quickTasks']=['personal'=>$task('child-work-personal','2026-11-27T09:30:00+08:00')];$s['accountBusiness']['settlement-child']['quickTasks']['personal']['ownerId']='settlement-child';
    $s['quickImageCases']=['deletion-image'=>['id'=>'deletion-image','ownerId'=>'demo-account','sourceKey'=>'image-source-deletion','status'=>'RECEIVED','createdAt'=>'2026-11-27T13:00:00+08:00','orderId'=>null,'filePath'=>'private-fixture-image-not-created']];$s['quickImageCaseReceipts']=['image-receipt'=>['caseId'=>'deletion-image']];
    $s['orderActions']=[['id'=>'delete-associated','orderIds'=>['settlement-win'],'createdAt'=>'2026-11-27T13:00:00+08:00'],['id'=>'keep-associated','orderIds'=>['deletion-outside']]];
    $s['orderReviewReceipts']=['associated'=>['response'=>['orderIds'=>['settlement-win']]]];$s['orderRevisions']=[['id'=>'revision-for-target','before'=>[$s['orders'][0]],'after'=>[]]];
    $s['exportedOrders'][hash('sha256','demo-account:MACAU:2026801')]=['settlement-win'=>true];$s['exportedOrders']['other-period']=['deletion-outside'=>true];
    unset($s['issueDeletionJobs'],$s['issueDeletionSlots'],$s['issueDeletionFences']);return $s;
}
