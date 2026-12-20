<?php
/** Test-only purchased entitlement; never included by ordinary application boot. */
function view_limit_bind(array $state,string $owner,int $limit,string $version='one'): array
{
    $identity=app\support\AccountDirectory::find($state,$owner);
    if(!$identity)throw new RuntimeException('Missing fixture account');
    $id='view-binding-'.$owner.'-'.$version;$snapshotId='view-snapshot-'.$owner.'-'.$version;$now=date(DATE_ATOM,time()-30);
    $canonical=['planCode'=>'LIMIT_TEST','planName'=>'查看上限验收','price'=>'10.00','durationDays'=>31,'active'=>true,'sortOrder'=>10,
        'rankingLimit'=>$limit,'permissions'=>app\support\MembershipCatalog::FEATURES,'catalogVersion'=>'view-limit-fixture',
        'planRevision'=>1,'sourceMode'=>'LOCAL_CONFIGURED','observedAt'=>$now];
    $snapshot=$canonical+['snapshotId'=>$snapshotId,'createdAt'=>$now];
    $snapshot['contentHash']=hash('sha256',json_encode($canonical,JSON_UNESCAPED_UNICODE|JSON_PRESERVE_ZERO_FRACTION|JSON_THROW_ON_ERROR));
    $state['membershipPlanSnapshots'][$snapshotId]=$snapshot;
    $state['membershipBindings'][$id]=['bindingId'=>$id,'accountId'=>$owner,'sourceType'=>'USER_PURCHASE','sourceId'=>'view-purchase-'.$version,
        'planSnapshotId'=>$snapshotId,'quotedAt'=>$now,'effectiveAt'=>$now,'expiryAtAtCommit'=>date(DATE_ATOM,time()+86400),
        'membershipRevision'=>1,'createdAt'=>$now];
    $identity['activeMembershipBindingId']=$id;$identity['membershipRevision']=1;$identity['expiresAt']=date(DATE_ATOM,time()+86400);
    app\support\AccountDirectory::save($state,$identity);
    return $state;
}

function view_limit_fixture(array $state): array
{
    require_once __DIR__.'/export-fixture.php';
    $state=export_fixture(6);
    foreach($state['orders'] as $index=>&$order){$order['status']='RECORDED';unset($order['winAmount']);$order['items'][0]['winAmount']=null;
        $order['salespersonId']=$index%2===0?'1':'2';$order['salespersonName']=$index%2===0?'示例业务员一':'示例业务员二';$order['rawText']='窗口样本 '.($index+1);}
    unset($order);
    return view_limit_bind($state,'demo-account',3);
}
