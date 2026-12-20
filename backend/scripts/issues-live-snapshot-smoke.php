<?php
declare(strict_types=1);

require __DIR__.'/bootstrap.php';

use app\support\IssueCatalog;

$path = dirname(__DIR__).'/database/seeds/issues-source-20261126-dom.json';
$catalog = json_decode((string)file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
IssueCatalog::validate($catalog);

$expected = [
    'MACAU' => [
        'current' => '2026329', 'drawTime' => '21:34:00',
        'rows' => [
            ['2026330','2026-11-26','CLOSED',[],null,[]],
            ['2026329','2026-11-25','SETTLED',[45,6,46,33,31,40,44],['狗','牛','鸡','狗','鼠','兔','猪']],
            ['2026328','2026-11-24','CLOSED',[15,21,31,5,12,47,6],['龙','狗','鼠','虎','羊','猴','牛']],
            ['2026327','2026-11-23','SETTLED',[21,49,7,41,46,36,45],['狗','马','鼠','虎','鸡','羊','狗']],
        ],
    ],
    'HONGKONG' => [
        'current' => '2026124', 'drawTime' => '21:30:00',
        'rows' => [
            ['2026125','2026-11-28','CLOSED',[],null,[]],
            ['2026124','2026-11-24','SETTLED',[41,1,28,20,35,26,36],['虎','马','兔','猪','猴','蛇','羊']],
            ['2026123','2026-11-19','SETTLED',[49,32,18,12,47,45,41],['马','猪','牛','羊','猴','狗','虎']],
            ['2026122','2026-11-17','SETTLED',[30,42,7,4,45,18,36],['牛','牛','鼠','兔','狗','牛','羊']],
            ['2026121','2026-11-15','SETTLED',[8,35,47,43,11,2,48],['猪','猴','猴','鼠','猴','蛇','羊']],
            ['2026120','2026-11-12','SETTLED',[33,20,24,37,42,46,13],['狗','猪','羊','马','牛','鸡','马']],
            ['2026119','2026-11-10','SETTLED',[24,11,17,3,13,15,19],['羊','猴','虎','龙','马','龙','鼠']],
            ['2026118','2026-11-07','SETTLED',[29,14,21,22,11,17,40],['虎','蛇','狗','鸡','猴','虎','兔']],
        ],
    ],
];

$checks = 0;
$check = static function (bool $ok, string $label) use (&$checks): void {
    if (!$ok) throw new RuntimeException('FAIL '.$label);
    ++$checks;
};

$check(($catalog['source'] ?? null) === 'captured-readonly-browser-dom:live-issues-20261126', 'snapshot provenance is explicit');
$check(($catalog['externalWritesPerformed'] ?? true) === false, 'snapshot records read-only collection');
$check(($catalog['accountScopedFieldsOmitted'] ?? null) === ['betCount','orderCount'], 'account-scoped source counters are not stored');

foreach ($expected as $marketCode => $marketExpected) {
    $market = $catalog['markets'][$marketCode] ?? null;
    $check(is_array($market), $marketCode.' market exists');
    $check($market['current'] === $marketExpected['current'], $marketCode.' current issue matches observed marker');
    $check($market['drawTime'] === $marketExpected['drawTime'], $marketCode.' draw time matches observed page');
    $check(count($market['items']) === count($marketExpected['rows']), $marketCode.' visible row count matches observation');
    foreach ($marketExpected['rows'] as $index => [$issue,$date,$status,$numbers,$zodiacs]) {
        $row = $market['items'][$index] ?? null;
        $check(is_array($row), $marketCode.' row '.$issue.' exists in observed order');
        $actualNumbers = $row['numbers'] ?? [];
        if ($actualNumbers) $actualNumbers[] = $row['special'];
        $check($row['issueNumber'] === $issue && $row['businessDate'] === $date, $marketCode.' '.$issue.' identity/date match');
        $check($row['status'] === $status && $actualNumbers === $numbers, $marketCode.' '.$issue.' status/result match');
        $check($row['openAt'] === $date.'T17:30:00+08:00', $marketCode.' '.$issue.' opening timestamp match');
        $check(!array_key_exists('betCount',$row) && !array_key_exists('orderCount',$row), $marketCode.' '.$issue.' contains no account-specific counters');
        $actualZodiacs = array_column($row['winningNumbers'] ?? [], 'zodiac');
        $check($actualZodiacs === ($zodiacs ?? []), $marketCode.' '.$issue.' visible zodiac sequence match');
    }
}

// Exercise the actual read projection with a throwaway state and the optional seed selected.
$previousCatalogPath = getenv('DFH_ISSUE_CATALOG_PATH');
putenv('DFH_ISSUE_CATALOG_PATH='.$path);
$temporaryState = tempnam(dirname(__DIR__).'/runtime', 'verify-live-issues-');
if ($temporaryState === false) throw new RuntimeException('Could not create isolated issue snapshot state');
try {
    $store = new app\support\JsonStore($temporaryState);
    $reader = new app\support\IssueReadService($store);
    foreach (['MACAU','HONGKONG'] as $marketCode) {
        $listing = $reader->listing('live-snapshot-smoke-owner', ['lotteryCode'=>$marketCode,'page'=>1,'pageSize'=>20]);
        $check($listing['current'] === $expected[$marketCode]['current'], $marketCode.' API projection uses the observed current issue');
        $check(count($listing['items']) === count($expected[$marketCode]['rows']), $marketCode.' API projection exposes the observed history rows');
        $currentRows = array_values(array_filter($listing['items'], static fn(array $row): bool => $row['current']));
        $check(count($currentRows) === 1 && $currentRows[0]['issueNumber'] === $expected[$marketCode]['current'], $marketCode.' API projection marks exactly one observed current row');
        $check($listing['drawTime'] === $expected[$marketCode]['drawTime'], $marketCode.' API projection preserves the observed draw time');
        $check($listing['sourceBetCountScopeKnown'] === false, $marketCode.' API projection labels locally computed account counts as unknown source scope');
    }
} finally {
    if (is_file($temporaryState)) unlink($temporaryState);
    if ($previousCatalogPath === false) putenv('DFH_ISSUE_CATALOG_PATH');
    else putenv('DFH_ISSUE_CATALOG_PATH='.$previousCatalogPath);
}

echo 'PASSED '.$checks.' source snapshot checks; validated '.basename($path).PHP_EOL;
