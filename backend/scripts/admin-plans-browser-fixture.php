<?php
require_once __DIR__.'/membership-renewal-fixture.php';

/** Independent catalog browser state, never applied to daily preview data. */
function admin_plans_browser_fixture(array $state): array
{
    $state=membership_renewal_fixture($state);
    $trial=app\support\AccountDirectory::find($state,'renewal-child');
    $trial['membershipStatus']='TRIAL';$trial['expiresAt']=gmdate(DATE_ATOM,time()-86400);
    app\support\AccountDirectory::save($state,$trial);
    $state['adminSessions']['ap-plans-admin']=['login'=>'plans@example.test','roles'=>['ADMIN'],'permissions'=>['ADMIN_PLANS'],'expiresAt'=>time()+3600];
    $state['adminSessions']['ap-other-admin']=['login'=>'other@example.test','roles'=>['ADMIN'],'permissions'=>['ADMIN_MEMBERS'],'managedAccountIds'=>['demo-account'],'expiresAt'=>time()+3600];
    return $state;
}
