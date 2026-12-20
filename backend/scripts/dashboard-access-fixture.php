<?php
/** Real restricted entitlement for isolated browser validation, never ordinary boot. */
function dashboard_access_fixture(array $state): array
{
    require_once __DIR__.'/order-view-limit-fixture.php';
    $state=view_limit_bind($state,'demo-account',10000,'dashboard-access');
    $id='view-snapshot-demo-account-dashboard-access';
    $snapshot=&$state['membershipPlanSnapshots'][$id];
    $snapshot['permissions']=array_values(array_diff($snapshot['permissions'],['SALESPERSON_VIEW']));
    $canonical=[];
    foreach(['planCode','planName','price','durationDays','active','sortOrder','rankingLimit','permissions','catalogVersion','planRevision','sourceMode','observedAt'] as $key)$canonical[$key]=$snapshot[$key];
    $snapshot['contentHash']=hash('sha256',json_encode($canonical,JSON_UNESCAPED_UNICODE|JSON_PRESERVE_ZERO_FRACTION|JSON_THROW_ON_ERROR));
    unset($snapshot);
    return $state;
}
