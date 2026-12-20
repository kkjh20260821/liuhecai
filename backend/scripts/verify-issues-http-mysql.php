<?php
require __DIR__ . '/bootstrap.php';

// Exercise issue reads through the real local Webman HTTP boundary against a
// disposable *_validation MySQL database. This intentionally makes SQL differ
// from app_state so a compatibility-snapshot-only read cannot pass.
$base = rtrim($argv[1] ?? 'http://127.0.0.1:8897', '/');
if (getenv('DB_DRIVER') !== 'mysql'
    || !str_ends_with(getenv('DB_NAME') ?: '', '_validation')
    || !in_array(getenv('DB_HOST'), ['127.0.0.1', 'localhost'], true)
    || !in_array(parse_url($base, PHP_URL_HOST), ['127.0.0.1', 'localhost'], true)) {
    throw new RuntimeException('Requires local HTTP and a dedicated local MySQL *_validation database');
}

$pdo = database_connection();
$http = curl_init();
$passed = 0;
curl_setopt_array($http, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEFILE => '', CURLOPT_COOKIEJAR => '',
    CURLOPT_TIMEOUT => 15, CURLOPT_USERAGENT => 'LocalIssueMySqlHttpVerification/1']);

function issues_http_assert(bool $ok, string $label): void
{
    global $passed;
    if (!$ok) throw new RuntimeException('FAIL ' . $label);
    ++$passed;
    echo "PASS $label\n";
}

function issues_http_request(string $method, string $path, ?array $body = null, int $expected = 200): array
{
    global $http, $base;
    curl_setopt_array($http, [CURLOPT_URL => $base . $path,
        CURLOPT_POSTFIELDS => $body === null ? null : json_encode($body, JSON_THROW_ON_ERROR),
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json']]);
    $raw = curl_exec($http);
    if ($raw === false) throw new RuntimeException('HTTP transport failed: ' . curl_error($http));
    $status = curl_getinfo($http, CURLINFO_RESPONSE_CODE);
    $result = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    if ($status !== $expected) throw new RuntimeException("$method $path returned $status; expected $expected; code=" . ($result['code'] ?? 'unknown'));
    return $result;
}

try {
    issues_http_assert(issues_http_request('GET', '/health')['data']['storage'] === 'mysql',
        'Webman HTTP worker is bound to the isolated MySQL database');
    issues_http_assert(issues_http_request('GET', '/api/auth/me', null, 401)['code'] === 'AUTH_REQUIRED',
        'issue endpoints reject anonymous sessions');
    $gate = issues_http_request('POST', '/api/auth/access', ['accessCode' => getenv('DEMO_ACCESS_CODE')]);
    issues_http_assert(($gate['data']['username'] ?? null) === getenv('DEMO_LOGIN'), 'test gate accepted');
    $login = issues_http_request('POST', '/api/auth/login', ['username' => getenv('DEMO_LOGIN'), 'password' => getenv('DEMO_PASSWORD')]);
    issues_http_assert(($login['data']['account']['roles'][0] ?? null) === 'BOSS', 'test account login carries issue-read authority');
    $me = issues_http_request('GET', '/api/auth/me')['data'];
    issues_http_assert(($me['login'] ?? null) === getenv('DEMO_LOGIN') && !isset($me['account']), 'auth/me returns the account DTO directly before relational divergence');

    $issueContext = issues_http_request('GET', '/api/current-issue?lotteryCode=MACAU')['data'];
    $issueNumber = $issueContext['current'];
    issues_http_request('POST', '/api/bets/tema', ['requestId'=>'issue-http-bet-'.bin2hex(random_bytes(6)),
        'salespersonId'=>'manager','lotteryCode'=>'MACAU','issueNumber'=>$issueNumber,'items'=>[['number'=>1,'amount'=>'13.00']]],201);
    $planSnapshot = issues_http_request('GET', '/api/data-center/snapshot?lotteryCode=MACAU&issueNumber='.$issueNumber.'&playCode=TEMA')['data'];
    issues_http_assert($planSnapshot['replenishmentStorageAvailable']===true&&$planSnapshot['replenishmentAvailable']===true
        &&$planSnapshot['rows'][0]['amount']==='13.00','replenishment storage and local calculation basis are present in the MySQL-backed data center');
    $plan = ['requestId'=>'00000000-0000-4000-8000-000000000101','salespersonId'=>null,'lotteryCode'=>'MACAU','issueNumber'=>$issueNumber,
        'odds'=>'47','replenishmentMode'=>'AVERAGE','replenishmentValue'=>'5.00','items'=>[['number'=>1,'amount'=>'8.00']],
        'viewSalespersonId'=>'','viewRevision'=>$planSnapshot['viewRevision']];
    $created = issues_http_request('POST','/api/data-center/tema-replenishment',$plan,201)['data'];
    issues_http_assert($created['replayed']===false&&$created['totalAmount']==='8.00'&&$created['affectsWallet']===false
        &&$created['settlementStatus']==='UNVERIFIED','HTTP submit creates an operation log only, not a wallet or settlement mutation');
    $sqlRecords=(int)$pdo->query('SELECT COUNT(*) FROM tema_replenishments')->fetchColumn();
    $sqlItems=(int)$pdo->query('SELECT COUNT(*) FROM tema_replenishment_items')->fetchColumn();
    issues_http_assert($sqlRecords===1&&$sqlItems===1,'normalized SQL stores one operation parent and one number row');
    $replayed=issues_http_request('POST','/api/data-center/tema-replenishment',$plan)['data'];
    issues_http_assert($replayed['replayed']===true&&$replayed['id']===$created['id']
        &&(int)$pdo->query('SELECT COUNT(*) FROM tema_replenishments')->fetchColumn()===1,'HTTP idempotent retry returns the original normalized receipt without duplicate rows');
    $changedPlan=$plan;$changedPlan['items'][0]['amount']='7.00';
    issues_http_assert(issues_http_request('POST','/api/data-center/tema-replenishment',$changedPlan,409)['code']==='IDEMPOTENCY_CONFLICT',
        'same request ID with changed plan is rejected');
    $records=issues_http_request('GET','/api/data-center/tema-replenishment-records?lotteryCode=MACAU&issueNumber='.$issueNumber)['data'];
    issues_http_assert(is_array($records)&&count($records)===1&&$records[0]['items']===[['number'=>1,'amount'=>'8.00']],
        'HTTP readback uses the published bare replenishment-record array');
    $afterPlan=issues_http_request('GET','/api/data-center/snapshot?lotteryCode=MACAU&issueNumber='.$issueNumber.'&playCode=TEMA')['data'];
    issues_http_assert($afterPlan['rows'][0]['replenishmentAmount']==='8.00'&&$afterPlan['groups'][0]['replenishmentAmount']==='8.00'
        &&$afterPlan['viewRevision']!==$planSnapshot['viewRevision'],'snapshot reflects authoritative replenishment rows and changes its revision');

    $secondSnapshot=issues_http_request('GET','/api/data-center/snapshot?lotteryCode=MACAU&issueNumber='.$issueNumber.'&playCode=TEMA')['data'];
    $secondPlan=['requestId'=>'00000000-0000-4000-8000-000000000102','salespersonId'=>null,'lotteryCode'=>'MACAU','issueNumber'=>$issueNumber,
        'odds'=>'47','replenishmentMode'=>'AVERAGE','replenishmentValue'=>'2.00','items'=>[['number'=>1,'amount'=>'3.00']],
        'viewSalespersonId'=>'','viewRevision'=>$secondSnapshot['viewRevision']];
    $triggerName='validation_fail_replenishment_'.bin2hex(random_bytes(4));
    $pdo->exec("CREATE TRIGGER `$triggerName` BEFORE INSERT ON tema_replenishment_items FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='isolated replenishment rollback injection'");
    try {
        issues_http_request('POST','/api/data-center/tema-replenishment',$secondPlan,500);
        issues_http_assert((int)$pdo->query('SELECT COUNT(*) FROM tema_replenishments')->fetchColumn()===1
            &&(int)$pdo->query('SELECT COUNT(*) FROM tema_replenishment_items')->fetchColumn()===1
            &&(int)$pdo->query("SELECT JSON_LENGTH(JSON_EXTRACT(state_json,'$.temaReplenishments')) FROM app_state WHERE id=1")->fetchColumn()===1,
            'SQL failure rolls back operation, number item, idempotency receipt and app_state together');
    } finally { $pdo->exec("DROP TRIGGER IF EXISTS `$triggerName`"); }
    $secondCreated=issues_http_request('POST','/api/data-center/tema-replenishment',$secondPlan,201)['data'];
    issues_http_assert($secondCreated['replayed']===false&&(int)$pdo->query('SELECT COUNT(*) FROM tema_replenishments')->fetchColumn()===2
        &&(int)$pdo->query("SELECT JSON_LENGTH(JSON_EXTRACT(state_json,'$.temaReplenishments')) FROM app_state WHERE id=1")->fetchColumn()===2,
        'same request ID can succeed once after failed transaction left no receipt');
    $allReplenishments=issues_http_request('GET','/api/data-center/tema-replenishment-records?lotteryCode=MACAU&issueNumber='.$issueNumber)['data'];
    issues_http_assert(is_array($allReplenishments)&&count($allReplenishments)===2,'normalized replenishment history survives a fresh Webman repository construction');
    $projectionState=json_decode((string)$pdo->query('SELECT state_json FROM app_state WHERE id=1')->fetchColumn(),true,512,JSON_THROW_ON_ERROR);
    $projectionMarker=(string)$pdo->query('SELECT content_hash FROM business_projection_state WHERE id=1')->fetchColumn();
    issues_http_assert(hash_equals($projectionMarker,\app\support\NormalizedBusinessRepository::contentHash($projectionState)),
        'serialized app_state and normalized projection marker remain consistent after committed writes');

    $state = json_decode((string)$pdo->query('SELECT state_json FROM app_state WHERE id=1')->fetchColumn(), true, 512, JSON_THROW_ON_ERROR);
    $snapshotCurrent = (string)$state['issueCatalog']['markets']['MACAU']['current'];
    $oldMarket = $pdo->query("SELECT current_issue_number FROM runtime_issue_catalog_state WHERE lottery_code='MACAU'")->fetchColumn();
    $pick = $pdo->prepare("SELECT issue_number FROM runtime_issue_catalog_entries WHERE lottery_code='MACAU' AND issue_number<>? ORDER BY source_ordinal LIMIT 1");
    $pick->execute([$oldMarket]);
    $sqlCurrent = $pick->fetchColumn();
    if ($sqlCurrent === false) throw new RuntimeException('Fixture needs one historical Macau catalog member');
    $resultQuery = $pdo->prepare('SELECT i.id,i.result_version FROM issues i WHERE i.lottery_code=? AND i.issue_number=?');
    $resultQuery->execute(['MACAU', $sqlCurrent]);
    $issue = $resultQuery->fetch();
    if (!$issue || (int)$issue['result_version'] < 1) throw new RuntimeException('Fixture needs a drawn historical Macau issue');

    // Make relational state authoritative and intentionally inconsistent with app_state.
    $pdo->prepare("UPDATE runtime_issue_catalog_state SET current_issue_number=?,draw_time='18:42:11',source_ref='http-issue-readthrough-validation',origin='relational-fixture',captured_at='2026-11-26 12:34:56.000000' WHERE lottery_code='MACAU'")->execute([$sqlCurrent]);
    $pdo->exec("UPDATE runtime_issue_catalog_state SET source_ref='http-issue-readthrough-validation',origin='relational-fixture',captured_at='2026-11-26 12:34:56.000000' WHERE lottery_code='HONGKONG'");
    $pdo->prepare("DELETE FROM runtime_issue_catalog_entries WHERE lottery_code='MACAU' AND issue_number=?")->execute([$oldMarket]);
    $pdo->prepare("UPDATE issues SET status='SETTLED',open_at='2026-11-22 19:22:35' WHERE lottery_code='MACAU' AND issue_number=?")->execute([$sqlCurrent]);
    $numbers = json_encode([1, 2, 3, 4, 5, 6], JSON_THROW_ON_ERROR);
    $metadata = [];
    for ($number = 1; $number <= 7; ++$number) $metadata[] = ['number' => str_pad((string)$number, 2, '0', STR_PAD_LEFT), 'zodiac' => '虎', 'element' => '木', 'color' => 'red'];
    $results = $pdo->prepare('UPDATE draw_results SET regular_numbers=CAST(? AS JSON),special_number=7,winning_metadata=CAST(? AS JSON) WHERE issue_id=? AND version=?');
    $results->execute([$numbers, json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $issue['id'], $issue['result_version']]);
    if ($results->rowCount() !== 1) throw new RuntimeException('Could not mutate the isolated historical SQL result');
    $pdo->exec("UPDATE account_issue_settings SET daily_open_time='06:07:08',version=99");

    $listing = issues_http_request('GET', '/api/issues?lotteryCode=MACAU&pageSize=100')['data'];
    issues_http_assert($listing['current'] === $sqlCurrent && $listing['current'] !== $snapshotCurrent,
        'HTTP issue listing reads its current pointer from normalized SQL');
    issues_http_assert($listing['total'] === 1 && count($listing['items']) === 1 && $listing['items'][0]['issueNumber'] === $sqlCurrent,
        'HTTP issue history membership comes from normalized catalog entries');
    issues_http_assert($listing['drawTime'] === '18:42:11' && $listing['items'][0]['current'] === true,
        'HTTP issue schedule and current flag follow the relational catalog');
    issues_http_assert($listing['items'][0]['status'] === 'SETTLED' && $listing['items'][0]['numbers'] === [1, 2, 3, 4, 5, 6]
        && $listing['items'][0]['special'] === 7 && $listing['items'][0]['winningNumbers'][0]['number'] === '01',
        'HTTP published result numbers and source metadata follow normalized SQL');

    $settings = issues_http_request('GET', '/api/issue-settings/MACAU')['data'];
    issues_http_assert($settings['openTime'] === '06:07:08' && $settings['revision'] === 99,
        'HTTP account issue preference reads from normalized SQL');
    issues_http_assert($settings['currentOpenTime'] === '19:22:35', 'HTTP settings resolve current issue schedule from normalized SQL');
    $hk = issues_http_request('GET', '/api/issues?lotteryCode=HONGKONG&pageSize=100')['data'];
    issues_http_assert($hk['total'] === count($state['issueCatalog']['markets']['HONGKONG']['items'])
        && $hk['lotteryCode'] === 'HONGKONG', 'the other market remains isolated while the Macau SQL projection diverges');
    issues_http_assert((string)$pdo->query('SELECT JSON_UNQUOTE(JSON_EXTRACT(state_json,"$.issueCatalog.markets.MACAU.current")) FROM app_state WHERE id=1')->fetchColumn() === $snapshotCurrent,
        'compatibility JSON snapshot remained unchanged during the SQL read-through proof');

    issues_http_request('POST', '/api/auth/logout');
    issues_http_assert(issues_http_request('GET', '/api/auth/me', null, 401)['code'] === 'AUTH_REQUIRED', 'HTTP logout revokes the test session');
    echo "PASSED $passed MySQL issue HTTP assertions. Database: " . getenv('DB_NAME') . "\n";
} finally {
    curl_close($http);
}
