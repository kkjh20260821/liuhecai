<?php
/** Test-only SQL/process helpers. Does not open a database or mutate state when included. */

function security_validation_check(bool $condition, string $label): void
{
    $GLOBALS['securityValidationCount'] = $GLOBALS['securityValidationCount'] ?? 0;
    if (!$condition) throw new RuntimeException('FAIL '.$label);
    $GLOBALS['securityValidationCount']++;
    echo 'PASS '.$label."\n";
}

/** Independent table fingerprints: retain values for comparison, never print table data. */
function security_validation_tables(PDO $pdo, array $exclude = []): array
{
    $names = $pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE() AND table_type='BASE TABLE' ORDER BY table_name")->fetchAll(PDO::FETCH_COLUMN);
    $fingerprints = [];
    foreach ($names as $name) {
        if (in_array($name, $exclude, true)) continue;
        if (!preg_match('/^[a-z0-9_]+$/D', $name)) throw new RuntimeException('Unexpected validation table identifier');
        $rows = $pdo->query('SELECT * FROM `'.$name.'`')->fetchAll();
        $encoded = array_map(static function(array $row): string {
            ksort($row); return json_encode($row, JSON_THROW_ON_ERROR);
        }, $rows);
        sort($encoded, SORT_STRING);
        $fingerprints[$name] = ['count'=>count($rows), 'hash'=>hash('sha256', json_encode($encoded, JSON_THROW_ON_ERROR))];
    }
    return $fingerprints;
}

/** Reject the real SQL write. Throwable from mutator logic is not accepted as a database failure. */
function security_validation_sql_failure(PDO $pdo, string $table, callable $action, string $label, string $event = 'UPDATE'): void
{
    if (!preg_match('/^security_[a-z0-9_]+$/D', $table) || !in_array($event, ['INSERT','UPDATE','DELETE'], true)) {
        throw new RuntimeException('Fault injection must target a dedicated security table');
    }
    $before = security_validation_tables($pdo);
    $pdo->exec("CREATE TRIGGER security_test_reject BEFORE $event ON `$table` FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='security-test-rejection'");
    try {
        try { $action(); throw new RuntimeException('Expected actual SQL failure: '.$label); }
        catch (PDOException $e) {
            security_validation_check(str_contains($e->getMessage(), 'security-test-rejection'), $label.' reaches actual SQL failure');
        }
        security_validation_check(security_validation_tables($pdo) === $before, $label.' rolls back every table, policy, receipt and runtime counter');
    } finally {
        $pdo->exec('DROP TRIGGER security_test_reject');
    }
}

function security_validation_child(string $script, array $arguments): array
{
    $process = proc_open(array_merge([PHP_BINARY, $script], $arguments), [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']], $pipes, dirname(__DIR__));
    if (!is_resource($process)) throw new RuntimeException('Cannot start validation child');
    fclose($pipes[0]);
    return [$process, $pipes];
}

function security_validation_finish(array $child): string
{
    [$process, $pipes] = $child;
    $out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    $exit = proc_close($process);
    if ($exit !== 0 || $err !== '') throw new RuntimeException('Validation child failed: '.$out.$err);
    return $out;
}

function security_validation_barrier(string $path, string $tag): void
{
    if (realpath(dirname($path)) !== realpath(dirname(__DIR__).'/runtime') ||
        !preg_match('/^security-sql-barrier-[a-f0-9]{16}$/D', basename($path)) || !in_array($tag, ['a','b'], true)) {
        throw new RuntimeException('Invalid validation barrier');
    }
    file_put_contents($path.'.'.$tag.'.ready', 'ready');
    $deadline = microtime(true) + 20;
    while (!is_file($path.'.go')) {
        if (microtime(true) >= $deadline) throw new RuntimeException('Validation start barrier timed out');
        usleep(10000); clearstatcache(true, $path.'.go');
    }
}

/** Keep an admitted child's owner alive until the sibling has made its decision. */
function security_validation_decision_barrier(string $path, string $tag): void
{
    if (realpath(dirname($path)) !== realpath(dirname(__DIR__).'/runtime') ||
        !preg_match('/^security-sql-barrier-[a-f0-9]{16}$/D', basename($path)) || !in_array($tag, ['a','b'], true)) {
        throw new RuntimeException('Invalid validation decision barrier');
    }
    file_put_contents($path.'.'.$tag.'.done', 'done');
    $deadline = microtime(true) + 20;
    while (!is_file($path.'.a.done') || !is_file($path.'.b.done')) {
        if (microtime(true) >= $deadline) throw new RuntimeException('Validation decision barrier timed out');
        usleep(10000); clearstatcache();
    }
}

/** Children initialize first; the parent releases both only after both are verifiably waiting. */
function security_validation_parallel(string $script, string $mode, array $arguments, ?callable $beforeRelease = null): array
{
    $path = dirname(__DIR__).'/runtime/security-sql-barrier-'.bin2hex(random_bytes(8));
    $children = [];
    try {
        foreach (['a','b'] as $tag) $children[] = security_validation_child($script, array_merge([$mode,$path,$tag], $arguments));
        $deadline = microtime(true) + 20;
        while (!is_file($path.'.a.ready') || !is_file($path.'.b.ready')) {
            if (microtime(true) >= $deadline) throw new RuntimeException('Both validation workers did not reach start barrier');
            usleep(10000); clearstatcache();
        }
        if ($beforeRelease) $beforeRelease();
        file_put_contents($path.'.go', 'go');
        $outputs = [];
        foreach ($children as $i=>$child) { $outputs[] = security_validation_finish($child); unset($children[$i]); }
        return $outputs;
    } finally {
        foreach ($children as [$process,$pipes]) {
            if (is_resource($process)) proc_terminate($process);
            foreach ($pipes as $pipe) if (is_resource($pipe)) fclose($pipe);
            if (is_resource($process)) proc_close($process);
        }
        foreach (['.a.ready','.b.ready','.a.done','.b.done','.go'] as $suffix) if (is_file($path.$suffix)) unlink($path.$suffix);
    }
}
