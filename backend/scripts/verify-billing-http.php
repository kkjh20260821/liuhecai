<?php
require __DIR__ . '/bootstrap.php';

// This writes isolated demo balances. Both HTTP and SQL must identify the same local fixture.
$base = rtrim($argv[1] ?? 'http://127.0.0.1:8895', '/');
if (getenv('DB_DRIVER') !== 'mysql'
    || !str_ends_with(getenv('DB_NAME') ?: '', '_validation')
    || !in_array(getenv('DB_HOST'), ['127.0.0.1', 'localhost'], true)
    || !in_array(parse_url($base, PHP_URL_HOST), ['127.0.0.1', 'localhost'], true)) {
    throw new RuntimeException('Requires local HTTP and a dedicated local MySQL *_validation database');
}
$pdo = database_connection();
$passed = 0;
$http = curl_init();
curl_setopt_array($http, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEFILE => '', CURLOPT_TIMEOUT => 15,
    CURLOPT_USERAGENT => 'LocalMySQLHttpVerification/1']);
function assert_http(bool $condition, string $label): void
{
    global $passed;
    if (!$condition) throw new RuntimeException('FAIL ' . $label);
    ++$passed;
    echo "PASS $label\n";
}
function request_http(string $method, string $path, ?array $body = null, ?string $key = null, int $expected = 200): array
{
    global $http, $base;
    $headers = ['Content-Type: application/json', 'Accept: application/json'];
    if ($key !== null) $headers[] = 'Idempotency-Key: ' . $key;
    curl_setopt_array($http, [CURLOPT_URL => $base . $path, CURLOPT_POSTFIELDS => $body === null ? null : json_encode($body, JSON_THROW_ON_ERROR),
        CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers]);
    $raw = curl_exec($http);
    if ($raw === false) throw new RuntimeException(curl_error($http));
    $status = curl_getinfo($http, CURLINFO_RESPONSE_CODE);
    $result = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    if ($status !== $expected) throw new RuntimeException("$method $path returned $status; expected $expected; code=" . ($result['code'] ?? 'unknown'));
    return $result;
}
function state_http(): array
{
    global $pdo;
    return json_decode($pdo->query('SELECT state_json FROM app_state WHERE id=1')->fetchColumn(), true, 512, JSON_THROW_ON_ERROR);
}
function cents_http(string $amount): int
{
    [$whole, $fraction] = array_pad(explode('.', $amount), 2, '0');
    return (int)$whole * 100 + (int)str_pad($fraction, 2, '0');
}
try {
    assert_http(request_http('GET', '/health')['data']['storage'] === 'mysql', 'worker uses MySQL despite project .env JSON default');
    assert_http(request_http('GET', '/api/auth/me', null, null, 401)['code'] === 'AUTH_REQUIRED', 'anonymous session is rejected');
    $gate = request_http('POST', '/api/auth/access', ['accessCode' => getenv('DEMO_ACCESS_CODE')]);
    assert_http($gate['data']['username'] === getenv('DEMO_LOGIN'), 'process gate and account settings survive worker bootstrap');
    $login = request_http('POST', '/api/auth/login', ['username' => getenv('DEMO_LOGIN'), 'password' => getenv('DEMO_PASSWORD')]);
    $sessionKey = 'sha256:' . hash('sha256', $login['data']['token']);
    $session = state_http()['sessions'][$sessionKey] ?? null;
    assert_http($session !== null && $session['login'] === getenv('DEMO_LOGIN'), 'HTTP session persists as a hash in the selected SQL database');
    $owner = $session['accountId'];
    assert_http(request_http('GET', '/api/auth/me')['data']['id'] === $owner, 'cookie session resolves the same SQL account');
    $before = request_http('GET', '/api/account/membership')['data'];
    $planCode = getenv('BILLING_HTTP_PLAN') ?: 'HTTP_30D';
    $plans = array_values(array_filter($before['plans'], fn($plan) => $plan['code'] === $planCode));
    assert_http($before['demoMode'] === true && count($plans) === 1, 'explicit local billing mode and plan survive bootstrap');
    $price = $plans[0]['price'];
    $rewardBefore = request_http('GET', '/api/invites/rewards-ledger?page=1')['data'];
    $revisionBefore = request_http('GET', '/api/invites/rewards/events')['data']['revision'];
    $key = 'http-credit-' . bin2hex(random_bytes(8));
    $credit = request_http('POST', '/api/account/wallet/demo-credit', ['amount' => $price], $key)['data'];
    assert_http(cents_http($credit['walletAmount']) === cents_http($before['walletAmount']) + cents_http($price), 'HTTP credit increases only the expected amount');
    $balance = $pdo->prepare("SELECT w.available_balance FROM wallets w JOIN runtime_account_links l ON l.account_id=w.account_id WHERE l.public_id=? AND w.currency='CNY'");
    $balance->execute([$owner]);
    assert_http($balance->fetchColumn() === $credit['walletAmount'], 'normalized wallet independently matches HTTP credit');
    $count = (int)$pdo->query('SELECT COUNT(*) FROM ledger_transactions')->fetchColumn();
    $receiptCount = (int)$pdo->query('SELECT COUNT(*) FROM billing_receipts')->fetchColumn();
    $replay = request_http('POST', '/api/account/wallet/demo-credit', ['amount' => $price], $key)['data'];
    assert_http(($replay['replayed'] ?? false) && $replay['event']['id'] === $credit['event']['id'], 'HTTP retry returns the original receipt');
    assert_http((int)$pdo->query('SELECT COUNT(*) FROM ledger_transactions')->fetchColumn() === $count
        && (int)$pdo->query('SELECT COUNT(*) FROM billing_receipts')->fetchColumn() === $receiptCount, 'retry adds no normalized transactions or receipts');
    $changed = number_format((cents_http($price) + 1) / 100, 2, '.', '');
    assert_http(request_http('POST', '/api/account/wallet/demo-credit', ['amount' => $changed], $key, 409)['code'] === 'IDEMPOTENCY_CONFLICT', 'changed payload conflicts at the HTTP boundary');
    assert_http(request_http('GET', '/api/account/membership')['data']['walletAmount'] === $credit['walletAmount'], 'conflicting retry leaves the committed balance unchanged');
    $purchase = request_http('POST', '/api/account/subscriptions', ['planCode' => $planCode], 'http-purchase-' . bin2hex(random_bytes(8)))['data'];
    assert_http($purchase['walletAmount'] === $before['walletAmount'], 'HTTP renewal deducts precisely the configured plan price');
    $membership = request_http('GET', '/api/account/membership')['data'];
    assert_http($membership['membership']['status'] === 'PAID' && $membership['membership']['expiresAt'] === $purchase['subscription']['expiresAt'], 'membership reads back the committed subscription');
    $subscription = $pdo->prepare('SELECT COUNT(*) FROM runtime_subscription_links WHERE public_id=? AND owner_public_id=?');
    $subscription->execute([$purchase['subscription']['id'], $owner]);
    assert_http((int)$subscription->fetchColumn() === 1, 'HTTP renewal has a normalized subscription link');
    $rewards = request_http('GET', '/api/invites/rewards-ledger?page=1')['data'];
    assert_http($rewards['total'] === $rewardBefore['total'] + 2 && $rewards['walletAmount'] === $before['walletAmount'], 'reward page reads both new SQL events and final balance');
    $detail = request_http('GET', '/api/invites/rewards/' . $credit['event']['id'])['data'];
    assert_http($detail['amount'] === $price && $detail['type'] === 'DEMO_CREDIT', 'SQL-backed event detail is available over HTTP');
    assert_http(request_http('GET', '/api/invites/rewards/events')['data']['revision'] !== $revisionBefore, 'wallet changes advance the notification revision');
    assert_http((int)$pdo->query("SELECT COUNT(*) FROM ledger_transactions t WHERE (SELECT COALESCE(SUM(CASE direction WHEN 'CREDIT' THEN amount ELSE -amount END),0) FROM ledger_entries e WHERE e.transaction_id=t.id)<>0")->fetchColumn() === 0, 'all persisted ledger transactions remain balanced');
    $receipt = $pdo->prepare("SELECT COUNT(*) FROM billing_receipts r JOIN runtime_account_links l ON l.account_id=r.owner_account_id WHERE l.public_id=? AND JSON_UNQUOTE(JSON_EXTRACT(r.response_payload,'$.event.id'))=?");
    $receipt->execute([$owner, $credit['event']['id']]);
    assert_http((int)$receipt->fetchColumn() === 1, 'idempotency receipt belongs to the correct SQL owner');
    request_http('POST', '/api/auth/logout');
    assert_http(request_http('GET', '/api/auth/me', null, null, 401)['code'] === 'AUTH_REQUIRED' && !isset(state_http()['sessions'][$sessionKey]), 'logout invalidates the SQL session and subsequent HTTP requests');
    echo "PASSED $passed MySQL HTTP assertions. Database: " . getenv('DB_NAME') . "\n";
} finally {
    curl_close($http);
}
