<?php
/** Real MySQL, independent expected outcomes. Never resets an existing database or starts a server. */
require __DIR__.'/bootstrap.php';
require __DIR__.'/security-validation-helpers.php';

use app\support\{MySqlStore,AdminAuthService,SecurityStore,SecurityService,AccountException,AccountStore,AccountDirectory,QuickTaskService};

if (getenv('DB_DRIVER') !== 'mysql' || getenv('DB_HOST') !== '127.0.0.1' || getenv('DB_PORT') !== '33307' ||
    !preg_match('/^dafuhao_security_[A-Za-z0-9_]+_validation$/D', getenv('DB_NAME') ?: '')) {
    throw new RuntimeException('Requires dedicated localhost:33307 dafuhao_security_*_validation database');
}
const SECURITY_SQL_TOKEN = 'security-sql-super';
const SECURITY_SQL_IP = '192.0.2.44';

/** Direct root read avoids constructing MySqlStore (whose initialization is a separate concern). */
function security_sql_service(PDO $pdo, float &$now): SecurityService
{
    $rootReader = static function() use ($pdo): array {
        $raw = $pdo->query('SELECT state_json FROM app_state WHERE id=1')->fetchColumn();
        if ($raw === false) throw new RuntimeException('Missing validation root state');
        return json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    };
    return new SecurityService(new SecurityStore(null, $pdo), static function() use (&$now): float { return $now; }, $rootReader);
}

function security_sql_rule(array $overrides = []): array
{
    return array_replace(['category'=>'READ','subject'=>'IP','perMinute'=>60,'burst'=>2,'maxConcurrent'=>0,'mode'=>'ENFORCE'], $overrides);
}

function security_sql_context(string $id, string $ip = '198.51.100.10', array $overrides = []): array
{
    return array_replace(['requestId'=>$id,'ip'=>$ip,'account'=>null,'category'=>'READ','route'=>'GET /api/auth/me',
        'host'=>'validation.example.test','method'=>'GET','monitoring'=>false,'exempt'=>false], $overrides);
}

function security_sql_publish(SecurityService $service, array $rules, string $id): array
{
    $policy = $service->readPolicy(SECURITY_SQL_TOKEN);
    $draft = $service->saveDraft(SECURITY_SQL_TOKEN, ['expectedRevision'=>$policy['draftRevision'],'rules'=>$rules,'requestId'=>$id.'-draft']);
    return $service->publish(SECURITY_SQL_TOKEN, ['expectedRevision'=>$draft['draftRevision'],'requestId'=>$id.'-publish']);
}

function security_sql_reject(callable $action, int $status, string $label): void
{
    try { $action(); }
    catch (AccountException $e) { security_validation_check($e->getCode() === $status, $label); return; }
    throw new RuntimeException('Expected rejection: '.$label);
}

$mode = $argv[1] ?? '';
if ($mode === '--race-draft') {
    $pdo = database_connection(); $now = (float)$argv[5]; $service = security_sql_service($pdo, $now);
    $input = ['expectedRevision'=>(int)$argv[4], 'rules'=>[security_sql_rule(['perMinute'=>$argv[3] === 'a' ? 70 : 80])],
        'requestId'=>'sql-security-draft-race-'.$argv[3]];
    security_validation_barrier($argv[2], $argv[3]);
    try { $service->saveDraft(SECURITY_SQL_TOKEN, $input); echo 'COMMITTED'; }
    catch (AccountException $e) { if ($e->getCode() !== 409) throw $e; echo 'CONFLICT'; }
    return;
}
if ($mode === '--race-publish') {
    $pdo = database_connection(); $now = (float)$argv[5]; $service = security_sql_service($pdo, $now);
    $input = ['expectedRevision'=>(int)$argv[4], 'requestId'=>'sql-security-publish-race-'.$argv[3]];
    security_validation_barrier($argv[2], $argv[3]);
    try { $service->publish(SECURITY_SQL_TOKEN, $input); echo 'COMMITTED'; }
    catch (AccountException $e) { if ($e->getCode() !== 409) throw $e; echo 'CONFLICT'; }
    return;
}
if ($mode === '--race-token' || $mode === '--race-lease') {
    $pdo = database_connection(); $now = (float)$argv[4]; $service = security_sql_service($pdo, $now);
    security_validation_barrier($argv[2], $argv[3]);
    $id = 'sql-security-'.($mode === '--race-token' ? 'token' : 'lease').'-race-'.$argv[3];
    $decision = $service->admit(security_sql_context($id, $argv[5]));
    if ($mode === '--race-lease') security_validation_decision_barrier($argv[2], $argv[3]);
    if ($decision['allowed']) $service->finish($id, 200, 5);
    echo $decision['allowed'] ? 'ADMITTED' : 'REJECTED'; return;
}
if ($mode === '--fresh-decision') {
    $pdo = database_connection(); $now = (float)$argv[2]; $service = security_sql_service($pdo, $now);
    $decision = $service->admit(security_sql_context($argv[3], $argv[4]));
    if ($decision['allowed']) $service->finish($argv[3], 200, 5);
    echo json_encode(['allowed'=>$decision['allowed'],'version'=>$decision['version'],'retryAfter'=>$decision['retryAfter']], JSON_THROW_ON_ERROR);
    return;
}
if ($mode === '--abandon-lease') {
    $pdo = database_connection(); $now = (float)$argv[2]; $service = security_sql_service($pdo, $now);
    $decision = $service->admit(security_sql_context($argv[3], $argv[4]));
    if (!$decision['allowed']) throw new RuntimeException('Crash fixture could not acquire a lease');
    // Child exits without finish. The parent waits for a proven process exit before cleanup.
    echo 'LEASE_ABANDONED'; return;
}
if ($mode !== '') throw new RuntimeException('Unknown validation mode');

$pdo = database_connection();
if ((int)$pdo->query('SELECT COUNT(*) FROM app_state')->fetchColumn() !== 0 ||
    (int)$pdo->query('SELECT COUNT(*) FROM security_records')->fetchColumn() !== 0) {
    throw new RuntimeException('Requires newly migrated empty app_state and security_records; existing data is never reset');
}
$root = new MySqlStore();
putenv('DEMO_ADMIN_LOGIN=security-sql@example.test');
putenv('DEMO_ADMIN_PASSWORD=SecuritySql_12345');
$login = (new AdminAuthService($root))->login(['username'=>'security-sql@example.test','password'=>'SecuritySql_12345'], SECURITY_SQL_IP);
$root->update(static function(array $state) use ($login): array {
    $state['adminSessions'][SECURITY_SQL_TOKEN] = $state['adminSessions'][$login['token']];
    unset($state['adminSessions'][$login['token']]); return $state;
});
$identity = $root->read(); $credential = $identity['adminCredentials'][hash('sha256','security-sql@example.test')];
security_validation_check($identity['adminSessions'][SECURITY_SQL_TOKEN]['id'] === $credential['id'] &&
    $identity['adminSessions'][SECURITY_SQL_TOKEN]['credentialVersion'] === $credential['version'] &&
    password_verify('SecuritySql_12345', $credential['passwordHash']), 'fixture uses real login-issued identity and credential version');

// Prove actual existing order content survives policy changes and traffic, rather than checking an empty ledger only.
$owner = AccountDirectory::primary($identity)['id']; $tasks = new QuickTaskService(new AccountStore($root, $owner));
$preview = $tasks->preview(['rawText'=>'特码 01 02 各10']);
$tasks->enqueue($owner, ['rawText'=>'特码 01 02 各10','taskId'=>'sql-security-existing-order','sourceIssueNumber'=>$preview['issueNumber'],'previewCheck'=>$preview['previewCheck']]);
for ($i=0; $i<3; $i++) $tasks->tick();
security_validation_check($tasks->detail($owner, 'sql-security-existing-order')['status'] === 'SUCCESS', 'baseline has a real recorded business order');
$businessState = $root->read();
$businessTables = security_validation_tables($pdo, ['security_control','security_records']);
$now = floor(microtime(true)); $service = security_sql_service($pdo, $now);
$otherPdo = database_connection(); $observer = security_sql_service($otherPdo, $now);
$initialTables = security_validation_tables($pdo);
$initial = $service->readPolicy(SECURITY_SQL_TOKEN);
security_validation_check($initial['draftRevision'] === 1 && $initial['publishedVersion'] === 1 && count($initial['publishedRules']) === 1 && $initial['publishedRules'][0]['mode'] === 'DISABLED', 'initial published strategy is explicitly disabled');
security_validation_check(security_validation_tables($pdo) === $initialTables, 'policy GET does not mutate initialized SQL storage');
security_sql_reject(fn()=>$service->readPolicy(''), 401, 'anonymous cannot read policy');

$draftInput = ['expectedRevision'=>$initial['draftRevision'],'rules'=>[security_sql_rule()],'requestId'=>'sql-security-save-draft'];
security_validation_sql_failure($pdo, 'security_control', fn()=>$service->saveDraft(SECURITY_SQL_TOKEN, $draftInput), 'draft commit');
$draft = $service->saveDraft(SECURITY_SQL_TOKEN, $draftInput);
security_validation_check($observer->readPolicy(SECURITY_SQL_TOKEN) == $draft && $draft['publishedRules'] == $initial['publishedRules'], 'separate connection sees saved draft while publication remains unchanged');
$committed = security_validation_tables($pdo);
security_validation_check($observer->saveDraft(SECURITY_SQL_TOKEN, $draftInput) == $draft && security_validation_tables($pdo) === $committed, 'lost draft response replays without second revision or audit');
$reorderedInput = ['requestId'=>$draftInput['requestId'], 'rules'=>[array_reverse($draftInput['rules'][0], true)], 'expectedRevision'=>$draftInput['expectedRevision']];
security_validation_check($observer->saveDraft(SECURITY_SQL_TOKEN, $reorderedInput) == $draft && security_validation_tables($pdo) === $committed,
    'JSON object field order does not change the identity of an otherwise identical draft retry');
$changedInput = $draftInput; $changedInput['rules'][0]['burst'] = 3;
security_sql_reject(fn()=>$observer->saveDraft(SECURITY_SQL_TOKEN, $changedInput), 409, 'same request ID with changed draft is rejected');
for ($i=0; $i<3; $i++) {
    $id = 'sql-security-unpublished-'.$i; $result = $service->admit(security_sql_context($id));
    security_validation_check($result['allowed'], 'unpublished strict draft leaves request '.($i+1).' allowed'); $service->finish($id, 200, 5);
}
$publishInput = ['expectedRevision'=>$draft['draftRevision'],'requestId'=>'sql-security-publish'];
security_validation_sql_failure($pdo, 'security_control', fn()=>$service->publish(SECURITY_SQL_TOKEN, $publishInput), 'publication commit');
$published = $service->publish(SECURITY_SQL_TOKEN, $publishInput);
security_validation_check($published['publishedVersion'] === $initial['publishedVersion'] + 1, 'publication increments version exactly once');
$committed = security_validation_tables($pdo);
security_validation_check($observer->publish(SECURITY_SQL_TOKEN, $publishInput) == $published && security_validation_tables($pdo) === $committed, 'publication retry preserves immutable version history');

$one = $service->admit(security_sql_context('sql-security-burst-one', '198.51.100.11'));
$two = $observer->admit(security_sql_context('sql-security-burst-two', '198.51.100.11'));
$three = $service->admit(security_sql_context('sql-security-burst-three', '198.51.100.11'));
security_validation_check($one['allowed'] && $two['allowed'] && !$three['allowed'] && $three['version'] === $published['publishedVersion'], 'shared SQL token bucket admits capacity two and rejects the third at the same timestamp');
security_validation_check(is_int($three['retryAfter']) && $three['retryAfter'] >= 1, 'rejected bucket produces positive integer Retry-After seconds');
security_validation_check($service->finish('sql-security-burst-one', 200, 10) && !$service->finish('sql-security-burst-one', 200, 10), 'completion releases an admitted lease only once');
$service->finish('sql-security-burst-two', 200, 20);
$now += 1.0;
$refill = $observer->admit(security_sql_context('sql-security-after-refill', '198.51.100.11'));
security_validation_check($refill['allowed'], 'one second supplies one token at sixty per minute'); $observer->finish('sql-security-after-refill', 200, 5);

$admissionContext = security_sql_context('sql-security-admission-failure', '198.51.100.12');
security_validation_sql_failure($pdo, 'security_control', fn()=>$service->admit($admissionContext), 'admission counter and lease commit');
$retried = $service->admit($admissionContext);
security_validation_check($retried['allowed'], 'admission can retry after SQL rollback without losing a token');
security_validation_sql_failure($pdo, 'security_control', fn()=>$service->finish($admissionContext['requestId'], 200, 12), 'request completion commit');
security_validation_check($observer->finish($admissionContext['requestId'], 200, 12), 'failed completion retains the lease for one later successful release');
security_validation_check(!$service->finish($admissionContext['requestId'], 200, 12), 'completion retry after success is a no-op');

$revision = $service->readPolicy(SECURITY_SQL_TOKEN)['draftRevision'];
$race = security_validation_parallel(__FILE__, '--race-draft', [(string)$revision,(string)$now]); sort($race);
security_validation_check($race === ['COMMITTED','CONFLICT'] && $service->readPolicy(SECURITY_SQL_TOKEN)['draftRevision'] === $revision + 1,
    'two synchronized PHP processes submit one draft revision and only one wins');
$beforePublishRace = $service->readPolicy(SECURITY_SQL_TOKEN);
$race = security_validation_parallel(__FILE__, '--race-publish', [(string)$beforePublishRace['draftRevision'],(string)$now]); sort($race);
$afterPublishRace = $service->readPolicy(SECURITY_SQL_TOKEN);
security_validation_check($race === ['COMMITTED','CONFLICT'] && $afterPublishRace['publishedVersion'] === $beforePublishRace['publishedVersion'] + 1 &&
    $afterPublishRace['draftRevision'] === $beforePublishRace['draftRevision'] + 1,
    'two synchronized processes publish one revision and create exactly one immutable version');

$limited = security_sql_publish($service, [security_sql_rule(['perMinute'=>1,'burst'=>1])], 'sql-security-one-token');
$historicalVersions = (new SecurityStore(null, $pdo))->rows('versions');
$race = security_validation_parallel(__FILE__, '--race-token', [(string)$now,'198.51.100.20']); sort($race);
security_validation_check($race === ['ADMITTED','REJECTED'], 'two synchronized processes contend on one token; exactly one admission commits');
$fresh = json_decode(security_validation_finish(security_validation_child(__FILE__, ['--fresh-decision',(string)$now,'sql-security-fresh-read','198.51.100.20'])), true, 512, JSON_THROW_ON_ERROR);
security_validation_check(!$fresh['allowed'] && $fresh['version'] === $limited['publishedVersion'], 'fresh process reads both published version and spent token');
$republished = security_sql_publish($service, [security_sql_rule(['perMinute'=>1,'burst'=>1])], 'sql-security-same-policy');
$afterRepublish = $service->admit(security_sql_context('sql-security-after-republish','198.51.100.20'));
security_validation_check(!$afterRepublish['allowed'] && $afterRepublish['version'] === $republished['publishedVersion'], 'republishing identical rules does not reset spent tokens');
$rollbackInput = ['targetVersion'=>$limited['publishedVersion'],'expectedRevision'=>$republished['draftRevision'],'requestId'=>'sql-security-rollback'];
security_validation_sql_failure($pdo, 'security_control', fn()=>$service->rollback(SECURITY_SQL_TOKEN, $rollbackInput), 'rollback publication commit');
$rolled = $service->rollback(SECURITY_SQL_TOKEN, $rollbackInput);
security_validation_check($rolled['publishedVersion'] === $republished['publishedVersion'] + 1 && $rolled['publishedRules'] == $limited['publishedRules'], 'rollback publishes historical rules as a fresh monotonic version');
$committed = security_validation_tables($pdo);
security_validation_check($observer->rollback(SECURITY_SQL_TOKEN, $rollbackInput) == $rolled && security_validation_tables($pdo) === $committed, 'rollback response replay does not create another version or receipt');
$afterRollback = $observer->admit(security_sql_context('sql-security-after-rollback','198.51.100.20'));
security_validation_check(!$afterRollback['allowed'], 'rollback does not refill an exhausted unchanged bucket');

security_sql_publish($service, [security_sql_rule(['perMinute'=>1000,'burst'=>100,'maxConcurrent'=>1])], 'sql-security-one-lease');
$race = security_validation_parallel(__FILE__, '--race-lease', [(string)$now,'198.51.100.25']); sort($race);
security_validation_check($race === ['ADMITTED','REJECTED'], 'two live synchronized processes contend on one concurrent permit; exactly one admission commits');

$concurrent = security_sql_publish($service, [security_sql_rule(['perMinute'=>1000,'burst'=>100,'maxConcurrent'=>2])], 'sql-security-concurrent');
$heldOne = $service->admit(security_sql_context('sql-security-held-one','198.51.100.30'));
$heldTwo = $observer->admit(security_sql_context('sql-security-held-two','198.51.100.30'));
security_validation_check($heldOne['allowed'] && $heldTwo['allowed'], 'two independent connections hold two concurrent leases');
$now += 3601.0; $service->tick();
$afterLongHold = $observer->admit(security_sql_context('sql-security-long-live-hold','198.51.100.30'));
security_validation_check(!$afterLongHold['allowed'], 'live owner leases remain occupied after an hour instead of silently expiring by TTL');
$strict = security_sql_publish($service, [security_sql_rule(['perMinute'=>1000,'burst'=>100,'maxConcurrent'=>1])], 'sql-security-strict-concurrent');
$blocked = json_decode(security_validation_finish(security_validation_child(__FILE__, ['--fresh-decision',(string)$now,'sql-security-held-blocked','198.51.100.30'])), true, 512, JSON_THROW_ON_ERROR);
security_validation_check(!$blocked['allowed'] && $blocked['version'] === $strict['publishedVersion'], 'new process respects old leases across publication of a stricter concurrent limit');
$service->finish('sql-security-held-one',200,20);
$stillBlocked = $observer->admit(security_sql_context('sql-security-one-still-held','198.51.100.30'));
security_validation_check(!$stillBlocked['allowed'], 'releasing one of two leases still meets the new maximum');
$observer->finish('sql-security-held-two',200,25);
$released = $service->admit(security_sql_context('sql-security-after-release','198.51.100.30'));
security_validation_check($released['allowed'], 'last release permits the next request'); $service->finish('sql-security-after-release',200,5);

$observe = security_sql_publish($service, [security_sql_rule(['perMinute'=>1,'burst'=>1,'mode'=>'OBSERVE'])], 'sql-security-observe');
$observedOne = $service->admit(security_sql_context('sql-security-observe-one','198.51.100.40'));
$observedTwo = $service->admit(security_sql_context('sql-security-observe-two','198.51.100.40'));
security_validation_check($observedOne['allowed'] && $observedTwo['allowed'], 'observe mode records exhausted quota while admitting both requests');
$service->finish('sql-security-observe-one',200,5); $service->finish('sql-security-observe-two',200,5);
$monitor = $service->monitor(SECURITY_SQL_TOKEN);
security_validation_check($monitor['observed'] >= 1 && count(array_filter($monitor['recent'], static fn($event)=>$event['action'] === 'OBSERVED' && $event['subject'] === '198.51.100.40')) >= 1,
    'actual observation hit is readable from the independent security event store');

// Authenticated identity is middleware input; username/password/body must never be accepted here as a substitute.
security_sql_publish($service, [security_sql_rule(['subject'=>'ACCOUNT','perMinute'=>1,'burst'=>1])], 'sql-security-account');
$accountOne = $service->admit(security_sql_context('sql-security-account-one','198.51.100.50',['account'=>'business:sql-one']));
$accountTwo = $service->admit(security_sql_context('sql-security-account-two','198.51.100.51',['account'=>'business:sql-one']));
$otherIdentity = $service->admit(security_sql_context('sql-security-other-account','198.51.100.50',['account'=>'admin:sql-one']));
$anonymous = $service->admit(security_sql_context('sql-security-account-anon','198.51.100.50'));
security_validation_check($accountOne['allowed'] && !$accountTwo['allowed'] && $otherIdentity['allowed'] && $anonymous['allowed'], 'account subject shares quota across IPs, separates namespaces and ignores anonymous identity');
foreach (['sql-security-account-one','sql-security-other-account','sql-security-account-anon'] as $id) $service->finish($id,200,5);

security_sql_publish($service, [security_sql_rule(['perMinute'=>1000,'burst'=>100,'maxConcurrent'=>1])], 'sql-security-dead-owner');
$abandoned = security_validation_finish(security_validation_child(__FILE__, ['--abandon-lease',(string)$now,'sql-security-abandoned','198.51.100.60']));
security_validation_check($abandoned === 'LEASE_ABANDONED', 'short-lived real process exits with an unfinished lease');
$now += 6.0;
$service->tick();
$recovered = $service->admit(security_sql_context('sql-security-after-owner-exit','198.51.100.60'));
security_validation_check($recovered['allowed'], 'proven dead process lease is reclaimed rather than permanently locking the subject');
$service->finish('sql-security-after-owner-exit',200,5);

$current = $service->readPolicy(SECURITY_SQL_TOKEN);
$versionsAfter = (new SecurityStore(null, $pdo))->rows('versions');
security_validation_check($current['publishedVersion'] > $initial['publishedVersion'] && $current['historyVersions'] === range(1, $current['publishedVersion']), 'all published history identities stay contiguous, unique and monotonic');
security_validation_check(array_intersect_key($versionsAfter, $historicalVersions) == $historicalVersions, 'later publication and rollback preserve every previously published version snapshot');
security_validation_check($root->read() == $businessState, 'all business root data, credentials and sessions remain unchanged by security operations');
security_validation_check(security_validation_tables($pdo, ['security_control','security_records']) === $businessTables, 'security reads, writes and traffic never modify app_state or any normalized business table');
security_validation_check((int)$pdo->query("SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema=DATABASE() AND trigger_name='security_test_reject'")->fetchColumn() === 0,
    'all security SQL failure triggers are removed');
echo 'PASSED '.($GLOBALS['securityValidationCount'] ?? 0)." administrator security MySQL assertions\n";
