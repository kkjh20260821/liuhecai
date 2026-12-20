<?php
/** Independent database invariants for the regression workbench; never resets an existing database. */
require __DIR__.'/bootstrap.php';

use app\support\{MySqlStore,AdminAuthService,AdminRegressionService,AccountException,AccountStore,AccountDirectory,QuickTaskService};

if (getenv('DB_DRIVER') !== 'mysql' || getenv('DB_HOST') !== '127.0.0.1' || getenv('DB_PORT') !== '33307' ||
    !preg_match('/^dafuhao_regression_[A-Za-z0-9_]+_validation$/D', getenv('DB_NAME') ?: '')) {
    throw new RuntimeException('Requires dedicated localhost:33307 dafuhao_regression_*_validation database');
}

const RS_TOKEN = 'regression-sql-super';
const RS_IP = '192.0.2.42';
$count = 0;

function rscheck(bool $condition, string $label): void
{
    global $count;
    if (!$condition) throw new RuntimeException('FAIL '.$label);
    $count++;
    echo 'PASS '.$label."\n";
}

/** This answer is hand-specified for the fixture, never copied from parser output. */
function rsexpected(bool $wrong = false): array
{
    $selection = $wrong ? '01、02、03' : '01、02';
    $bets = $wrong ? 3 : 2;
    return ['statuses'=>['CONFIRMED'], 'amountComplete'=>true, 'totalAmount'=>$bets * 10,
        'recognizedAmount'=>$bets * 10, 'betCount'=>$bets, 'clauses'=>[
            ['region'=>'MACAU', 'play'=>'TE_MA', 'selection'=>$selection, 'expandedNumbers'=>$selection,
                'amountScope'=>'EACH_NUMBER', 'unitAmount'=>10, 'betCount'=>$bets, 'totalAmount'=>$bets * 10]
        ], 'unresolvedTexts'=>[]];
}

function rscall(AdminRegressionService $service, string $method, string $path = '', array $body = [], array $query = []): array
{
    return $service->handle(RS_TOKEN, $method, $path, $body, $query, RS_IP);
}

function rscreate(AdminRegressionService $service, string $issue, string $requestId, string $raw = '特码 01 02 各10'): array
{
    $revision = rscall($service, 'GET')['revision'];
    return rscall($service, 'POST', '', ['rawText'=>$raw, 'lotteryCode'=>'MACAU', 'issueNumber'=>$issue,
        'sourceAccount'=>'SQL独立验证', 'category'=>'SQL验证', 'reviewNote'=>'',
        'expectedRevision'=>$revision, 'requestId'=>$requestId]);
}

function rsaudit(array $case, array $context, string $requestId, bool $wrong = false, string $category = 'SQL验证'): array
{
    return ['revision'=>$case['revision'], 'decision'=>'INCORRECT', 'category'=>$category,
        'note'=>'人工逐项核对号码与金额，用于数据库隔离验收', 'expectedNote'=>'两个号码，每号十元，共二十元',
        'context'=>['referenceYear'=>$context['referenceYear'], 'yearZodiac'=>$context['yearZodiac']],
        'expected'=>rsexpected($wrong), 'runId'=>null, 'requestId'=>$requestId];
}

function rsinspect(AdminRegressionService $service, string $id, array $context, string $requestId): array
{
    return rscall($service, 'POST', $id.'/inspect', ['referenceYear'=>$context['referenceYear'],
        'yearZodiac'=>$context['yearZodiac'], 'requestId'=>$requestId]);
}

/** All normalized tables must remain unchanged by this workbench. Do not print their contents. */
function rstables(PDO $pdo): array
{
    $tables = $pdo->query('SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE() AND table_type=\'BASE TABLE\' ORDER BY table_name')->fetchAll(PDO::FETCH_COLUMN);
    $fingerprints = [];
    foreach ($tables as $table) {
        if (in_array($table, ['app_state','schema_migrations'], true)) continue;
        if (!preg_match('/^[a-z0-9_]+$/D', $table)) throw new RuntimeException('Unexpected table identifier');
        $rows = $pdo->query('SELECT * FROM `'.$table.'`')->fetchAll();
        $encoded = array_map(static function(array $row): string { ksort($row); return json_encode($row, JSON_THROW_ON_ERROR); }, $rows);
        sort($encoded, SORT_STRING);
        $fingerprints[$table] = ['count'=>count($rows), 'hash'=>hash('sha256', json_encode($encoded, JSON_THROW_ON_ERROR))];
    }
    return $fingerprints;
}

/** Capture normalized rows only for private comparison; diagnostics print no row values. */
function rsrows(PDO $pdo): array
{
    $tables = $pdo->query('SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE() AND table_type=\'BASE TABLE\' ORDER BY table_name')->fetchAll(PDO::FETCH_COLUMN);
    $snapshots = [];
    foreach ($tables as $table) {
        if (in_array($table, ['app_state','schema_migrations'], true)) continue;
        if (!preg_match('/^[a-z0-9_]+$/D', $table)) throw new RuntimeException('Unexpected table identifier');
        $keysQuery = $pdo->prepare('SELECT column_name FROM information_schema.key_column_usage WHERE table_schema=DATABASE() AND table_name=? AND constraint_name=\'PRIMARY\' ORDER BY ordinal_position');
        $keysQuery->execute([$table]); $keys = $keysQuery->fetchAll(PDO::FETCH_COLUMN);
        $rows = $pdo->query('SELECT * FROM `'.$table.'`')->fetchAll(); $indexed = [];
        foreach ($rows as $row) {
            $key = $keys ? json_encode(array_map(fn($column)=>$row[$column], $keys), JSON_THROW_ON_ERROR) : hash('sha256', json_encode($row, JSON_THROW_ON_ERROR));
            $indexed[$key] = $row;
        }
        $snapshots[$table] = $indexed;
    }
    return $snapshots;
}

function rsfailure(PDO $pdo, MySqlStore $observer, callable $action, string $label): void
{
    $before = $observer->read(); $tables = rstables($pdo);
    $pdo->exec("CREATE TRIGGER regression_test_reject BEFORE UPDATE ON app_state FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='regression-test-rejection'");
    try {
        try { $action(); throw new RuntimeException('Expected actual SQL failure: '.$label); }
        catch (PDOException $e) { rscheck(str_contains($e->getMessage(), 'regression-test-rejection'), $label.' reaches actual SQL failure'); }
        rscheck($observer->read() == $before, $label.' rolls back full state, revision, history, runs and receipts');
        rscheck(rstables($pdo) === $tables, $label.' preserves normalized tables');
    } finally {
        $pdo->exec('DROP TRIGGER regression_test_reject');
    }
}

function rsstart(array $arguments): array
{
    $process = proc_open(array_merge([PHP_BINARY, __FILE__], $arguments), [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']], $pipes, dirname(__DIR__));
    if (!is_resource($process)) throw new RuntimeException('Cannot start isolated PHP process');
    fclose($pipes[0]);
    return [$process, $pipes];
}

function rsfinish(array $child): string
{
    [$process, $pipes] = $child;
    $out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    $code = proc_close($process);
    if ($code !== 0 || $err !== '') throw new RuntimeException('Isolated PHP process failed: '.$out.$err);
    return $out;
}

function rsbarrier(string $gate, string $tag): void
{
    $runtime = realpath(dirname(__DIR__).'/runtime');
    if (realpath(dirname($gate)) !== $runtime || !preg_match('/^regression-sql-barrier-[a-f0-9]{16}$/D', basename($gate))) throw new RuntimeException('Invalid validation barrier');
    file_put_contents($gate.'.'.$tag.'.ready', 'ready');
    $deadline = microtime(true) + 20;
    while (!is_file($gate.'.go')) {
        if (microtime(true) > $deadline) throw new RuntimeException('Timed out waiting for validation barrier');
        usleep(10000); clearstatcache(true, $gate.'.go');
    }
}

function rsparallel(string $mode, array $args): array
{
    $gate = dirname(__DIR__).'/runtime/regression-sql-barrier-'.bin2hex(random_bytes(8));
    $children = [];
    try {
        foreach (['a','b'] as $tag) $children[] = rsstart(array_merge([$mode,$gate,$tag], $args));
        $deadline = microtime(true) + 20;
        while (!is_file($gate.'.a.ready') || !is_file($gate.'.b.ready')) {
            if (microtime(true) > $deadline) throw new RuntimeException('Two validation workers did not reach the barrier');
            usleep(10000); clearstatcache();
        }
        file_put_contents($gate.'.go', 'go');
        $results = [];
        foreach ($children as $child) $results[] = rsfinish($child);
        $children = [];
        return $results;
    } finally {
        foreach ($children as [$process,$pipes]) {
            if (is_resource($process)) proc_terminate($process);
            foreach ($pipes as $pipe) if (is_resource($pipe)) fclose($pipe);
            if (is_resource($process)) proc_close($process);
        }
        foreach (['.a.ready','.b.ready','.go'] as $suffix) if (is_file($gate.$suffix)) unlink($gate.$suffix);
    }
}

$mode = $argv[1] ?? '';
if ($mode === '--fresh-tick') {
    $service = new AdminRegressionService(new MySqlStore());
    $before = rscall($service, 'GET', 'progress/'.$argv[2]);
    $service->tick();
    $after = rscall($service, 'GET', 'progress/'.$argv[2]);
    if ($after['completed'] !== $before['completed'] + 1) throw new RuntimeException('New process did not resume exactly one persisted job item');
    echo 'FRESH_JOB_OK'; return;
}
if ($mode === '--race-audit') {
    $service = new AdminRegressionService(new MySqlStore());
    $context = rscall($service, 'GET', 'context');
    $case = rscall($service, 'GET', $argv[4]);
    $case['revision'] = (int)$argv[5];
    $body = rsaudit($case, $context, 'sql-regression-race-'.$argv[3], false, '并发审核'.$argv[3]);
    rsbarrier($argv[2], $argv[3]);
    try { rscall($service, 'POST', $case['id'].'/audit', $body); echo 'COMMITTED'; }
    catch (AccountException $e) { if ($e->getCode() !== 409) throw $e; echo 'CONFLICT'; }
    return;
}
if ($mode === '--race-tick') {
    $service = new AdminRegressionService(new MySqlStore());
    rsbarrier($argv[2], $argv[3]);
    $service->tick(); echo 'TICKED'; return;
}
if ($mode !== '') throw new RuntimeException('Unknown validation mode');

$pdo = database_connection();
if ((int)$pdo->query('SELECT COUNT(*) FROM app_state')->fetchColumn() !== 0) throw new RuntimeException('Newly migrated empty database required; existing data is never reset');
$store = new MySqlStore();
putenv('DEMO_ADMIN_LOGIN=regression-sql@example.test');
putenv('DEMO_ADMIN_PASSWORD=RegressionSql_12345');
$login = (new AdminAuthService($store))->login(['username'=>'regression-sql@example.test', 'password'=>'RegressionSql_12345'], RS_IP);
// Use the actual login-issued identity and version. A fixed alias lets fresh child processes share it.
$store->update(static function(array $state) use ($login): array {
    $state['adminSessions'][RS_TOKEN] = $state['adminSessions'][$login['token']];
    unset($state['adminSessions'][$login['token']]);
    return $state;
});
$identityState = $store->read();
$credential = $identityState['adminCredentials'][hash('sha256', 'regression-sql@example.test')];
rscheck($identityState['adminSessions'][RS_TOKEN]['id'] === $credential['id'] &&
    $identityState['adminSessions'][RS_TOKEN]['credentialVersion'] === $credential['version'] &&
    password_verify('RegressionSql_12345', $credential['passwordHash']), 'normal administrator login persists the credential identity used by jobs');
$service = new AdminRegressionService($store);
$observer = new MySqlStore();
$otherService = new AdminRegressionService($observer);
$context = rscall($service, 'GET', 'context');
$issue = $context['issues']['MACAU'];

// Keep a real existing order throughout all regression operations.
$owner = AccountDirectory::primary($store->read())['id'];
$business = new AccountStore($store, $owner);
$tasks = new QuickTaskService($business);
$preview = $tasks->preview(['rawText'=>'特码 01 02 各10']);
$tasks->enqueue($owner, ['rawText'=>'特码 01 02 各10', 'taskId'=>'sql-regression-existing-order',
    'sourceIssueNumber'=>$preview['issueNumber'], 'previewCheck'=>$preview['previewCheck']]);
for ($i=0; $i<3; $i++) $tasks->tick();
rscheck($tasks->detail($owner, 'sql-regression-existing-order')['status'] === 'SUCCESS', 'baseline includes an actually recorded business order');
$businessBefore = $store->read(); $tablesBefore = rstables($pdo); $rowsBefore = rsrows($pdo);
$initial = $store->read();
rscall($service, 'GET'); rscall($service, 'GET', 'options'); rscall($service, 'GET', 'context');
rscall($service, 'GET', 'import-preview', [], ['issue'=>$issue]);
rscheck($store->read() == $initial && !isset($initial['regressionState']), 'initial read endpoints do not initialize persistent regression state');

$create = ['rawText'=>'特码 01 02 各10', 'lotteryCode'=>'MACAU', 'issueNumber'=>$issue,
    'sourceAccount'=>'SQL独立验证', 'category'=>'SQL验证', 'reviewNote'=>'', 'expectedRevision'=>0,
    'requestId'=>'sql-regression-create-one'];
rsfailure($pdo, $observer, fn()=>rscall($service, 'POST', '', $create), 'case creation');
$case = rscall($service, 'POST', '', $create);
$id = $case['id']; $committed = $store->read();
rscheck(rscall($otherService, 'GET', $id) == array_diff_key($case, ['stateRevision'=>true]), 'separate SQL connection sees committed case');
rscheck(rscall($otherService, 'POST', '', $create) == $case && $store->read() == $committed, 'create response loss retry returns original receipt without a second case');
$run = rsinspect($service, $id, $context, 'sql-regression-inspect-one');
rscheck($run['outcome'] === 'UNREVIEWED' && $run['actual']['betCount'] === 2 && $run['actual']['totalAmount'] == 20, 'persisted unreviewed run contains real parser totals');
$originalRun = array_diff_key($run, ['stateRevision'=>true]);
$case = rscall($service, 'GET', $id);
$audit = rsaudit($case, $context, 'sql-regression-wrong-expectation', true);
rsfailure($pdo, $observer, fn()=>rscall($service, 'POST', $id.'/audit', $audit), 'human review');
$case = rscall($service, 'POST', $id.'/audit', $audit);
$afterAudit = $store->read();
rscheck(rscall($otherService, 'POST', $id.'/audit', $audit) == $case && $store->read() == $afterAudit, 'review retry preserves one revision and one audit event');
$failed = rsinspect($service, $id, $context, 'sql-regression-inspect-wrong');
rscheck($failed['outcome'] === 'FAILED' && count($failed['differences']) > 0, 'manually wrong expected selection and money fail after SQL reload');
$case = rscall($service, 'GET', $id);
$case = rscall($service, 'POST', $id.'/actions', ['revision'=>$case['revision'], 'action'=>'ADD_GOLD', 'runId'=>null, 'requestId'=>'sql-regression-gold']);
rscheck($case['gold'] === true && $case['workflowState'] === 'INCORRECT', 'failed but manually reviewed expectation can be retained as regression gold');
$case = rscall($service, 'POST', $id.'/audit', rsaudit($case, $context, 'sql-regression-correct-expectation'));
$passed = rsinspect($service, $id, $context, 'sql-regression-inspect-correct');
$case = rscall($service, 'GET', $id);
rscheck($passed['outcome'] === 'PASSED' && $case['workflowState'] === 'VERIFY', 'matched hand-specified expectation reaches pending acceptance');
$case = rscall($service, 'POST', $id.'/actions', ['revision'=>$case['revision'], 'action'=>'ACCEPT', 'runId'=>$passed['id'], 'requestId'=>'sql-regression-accept']);
rscheck($case['workflowState'] === 'FIXED', 'explicit acceptance survives database write and read');

$raceRevision = $case['revision'];
$race = rsparallel('--race-audit', [$id,(string)$raceRevision]); sort($race);
$case = rscall($service, 'GET', $id);
rscheck($race === ['COMMITTED','CONFLICT'] && $case['revision'] === $raceRevision + 1, 'two synchronized processes compete on one case revision; exactly one review commits');

// Four active cases make partial progress and two concurrent worker commits independently observable.
for ($i=2; $i<=4; $i++) rscreate($service, $issue, 'sql-regression-create-'.$i, '特码 0'.$i.' 各10');
$jobId = '38c2f8ba-0d66-4f6a-b438-4a2e7fa68b01';
$jobBody = ['issueNumber'=>$issue, 'expectedRevision'=>rscall($service, 'GET')['revision'], 'requestId'=>'sql-regression-period'];
$job = rscall($service, 'POST', 'run-period', $jobBody, ['progressId'=>$jobId]);
$progress = rscall($service, 'GET', 'progress/'.$jobId);
rscheck($progress['state'] === 'RUNNING' && $progress['total'] === 4 && $progress['completed'] === 0, 'period submission persists a four-case job without invented progress');
$queued = $store->read();
rscheck(rscall($otherService, 'POST', 'run-period', $jobBody, ['progressId'=>$jobId]) == $job && $store->read() == $queued, 'period response retry does not duplicate job');
rscall($otherService, 'GET', 'progress/'.$jobId);
rscheck($store->read() == $queued, 'progress GET is read-only and does not execute cases');
$service->tick();
$progress = rscall($otherService, 'GET', 'progress/'.$jobId);
rscheck($progress['completed'] === 1 && count($progress['items']) === 1, 'one worker tick commits one real result and count');
rsfailure($pdo, $observer, fn()=>$service->tick(), 'job item commit');
rscheck(rsfinish(rsstart(['--fresh-tick',$jobId])) === 'FRESH_JOB_OK', 'fresh PHP process resumes persisted unfinished job once');
$progress = rscall($service, 'GET', 'progress/'.$jobId);
rscheck($progress['completed'] === 2 && $progress['state'] === 'RUNNING', 'restart continuation leaves remaining work visible');
$workers = rsparallel('--race-tick', []); sort($workers);
$progress = rscall($otherService, 'GET', 'progress/'.$jobId);
$runIds = array_column($progress['items'], 'id');
$caseIds = array_column($progress['items'], 'caseId');
rscheck($workers === ['TICKED','TICKED'] && $progress['state'] === 'COMPLETED' && $progress['completed'] === 4,
    'two synchronized workers finish remaining items under the database row lock');
rscheck(count(array_unique($runIds)) === 4 && count(array_unique($caseIds)) === 4, 'concurrent job has exactly one durable run per selected case');
$finished = $store->read(); $service->tick();
rscheck($store->read() == $finished, 'tick after completion does not append runs or revise state');

$detail = rscall($otherService, 'GET', $id);
$oldRuns = array_values(array_filter($detail['runs'], fn($row)=>$row['id'] === $originalRun['id']));
rscheck(count($oldRuns) === 1 && $oldRuns[0] == $originalRun, 'later audits, acceptance and jobs preserve the original run snapshot');
$delete = ['revision'=>$detail['revision'], 'action'=>'DELETE', 'runId'=>null, 'requestId'=>'sql-regression-delete'];
rsfailure($pdo, $observer, fn()=>rscall($service, 'POST', $id.'/actions', $delete), 'recycle-bin transition');
$deleted = rscall($service, 'POST', $id.'/actions', $delete);
rscheck($deleted['deletedAt'] !== null && $deleted['gold'] === false && count($deleted['runs']) === count($detail['runs']), 'soft delete removes gold while retaining runs and original text');
$restored = rscall($service, 'POST', $id.'/actions', ['revision'=>$deleted['revision'], 'action'=>'RESTORE', 'runId'=>null, 'requestId'=>'sql-regression-restore']);
rscheck($restored['deletedAt'] === null && $restored['rawText'] === $detail['rawText'] && count($restored['runs']) === count($detail['runs']), 'restore retains immutable source and run evidence');

$end = $store->read();
rscheck(array_diff_key($end, ['regressionState'=>true,'adminAudit'=>true]) == array_diff_key($businessBefore, ['regressionState'=>true,'adminAudit'=>true]),
    'entire non-regression root state including existing business orders remains unchanged');
rscheck($end['adminCredentials'] == $businessBefore['adminCredentials'] && $end['adminSessions'] == $businessBefore['adminSessions'],
    'administrator credentials, identity versions and sessions remain unchanged');
$tablesAfter = rstables($pdo);
rscheck($tablesAfter === $tablesBefore, 'all normalized business and accounting tables remain unchanged');
rscheck((int)$pdo->query("SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema=DATABASE() AND trigger_name='regression_test_reject'")->fetchColumn() === 0,
    'all SQL fault injection triggers removed');
echo 'PASSED '.$count." administrator regression MySQL assertions\n";
