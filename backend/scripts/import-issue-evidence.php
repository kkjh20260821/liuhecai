<?php
declare(strict_types=1);

/**
 * Convert a captured, read-only /api/issues trace into the local issue-catalog
 * shape.  This never fetches the source site and never mutates app_state; the
 * generated file is an explicitly dated fixture with provenance.
 *
 * Usage:
 *   php scripts/import-issue-evidence.php
 *   php scripts/import-issue-evidence.php path/to/trace.json path/to/output.json
 */

require dirname(__DIR__).'/vendor/autoload.php';

use app\support\IssueCatalog;

$root = dirname(__DIR__, 2);
$input = $argv[1] ?? $root.'/docs/evidence/issues-runtime-20261124.json';
$output = $argv[2] ?? dirname(__DIR__).'/database/seeds/issues-source-20261124.json';

if (!is_file($input)) {
    fwrite(STDERR, "evidence file not found: {$input}\n");
    exit(2);
}
$evidence = json_decode((string)file_get_contents($input), true, 512, JSON_THROW_ON_ERROR);
if (!is_array($evidence) || !is_array($evidence['observations'] ?? null)) {
    throw new RuntimeException('invalid evidence envelope');
}

$find = static function (array $observations, string $needle): ?array {
    foreach ($observations as $observation) {
        if (is_array($observation) && str_starts_with((string)($observation['path'] ?? ''), $needle)) {
            return $observation;
        }
    }
    return null;
};
$observations = $evidence['observations'];
$markets = [];

foreach (['MACAU' => 'MACAU', 'HONG_KONG' => 'HONGKONG'] as $sourceCode => $code) {
    $listing = $find($observations, '/api/issues?lotteryCode='.$sourceCode);
    $status = $find($observations, '/api/issues/status?lotteryCode='.$sourceCode);
    $settings = $find($observations, '/api/issue-settings/'.$sourceCode);
    $items = $listing['result']['data']['items'] ?? null;
    $statusItems = $status['result']['data'] ?? [];
    if (!is_array($items) || !is_array($statusItems)) {
        throw new RuntimeException("missing {$sourceCode} issue observations");
    }
    $statusByIssue = [];
    foreach ($statusItems as $statusItem) {
        if (is_array($statusItem) && isset($statusItem['issueNumber'])) {
            $statusByIssue[(string)$statusItem['issueNumber']] = $statusItem;
        }
    }
    $rows = [];
    foreach ($items as $item) {
        if (!is_array($item)) continue;
        $issue = (string)($item['issueNumber'] ?? '');
        if ($issue === '') continue;
        $statusItem = $statusByIssue[$issue] ?? [];
        $meta = [];
        foreach (($statusItem['winningNumbers'] ?? []) as $raw) {
            if (is_array($raw)) {
                $meta[] = $raw;
                continue;
            }
            if (!is_string($raw) || !preg_match('/number=([^;]+);\s*zodiac=([^;]*);\s*element=([^;]*);\s*color=([^}]+)/u', $raw, $m)) continue;
            $meta[] = ['number' => trim($m[1]), 'zodiac' => trim($m[2]), 'element' => trim($m[3]), 'color' => trim($m[4])];
        }
        $numbers = [];
        $special = null;
        if (count($meta) === 7) {
            foreach (array_slice($meta, 0, 6) as $number) $numbers[] = (int)$number['number'];
            $special = (int)$meta[6]['number'];
        }
        $openAt = (string)($item['openAt'] ?? '');
        $drawAt = (string)($item['drawAt'] ?? '');
        $rows[] = [
            'issueNumber' => $issue,
            'businessDate' => substr($openAt, 0, 10),
            'openAt' => $openAt,
            'drawAt' => $drawAt,
            'status' => (string)($item['status'] ?? 'CLOSED'),
            'numbers' => $numbers,
            'special' => $special,
            'winningNumbers' => $meta,
        ];
    }
    $setting = $settings['result']['data'] ?? [];
    $markets[$code] = [
        'name' => $code === 'MACAU' ? '澳门' : '香港',
        'current' => (string)($items[0]['issueNumber'] ?? ''),
        'drawTime' => (string)($setting['drawTime'] ?? ($code === 'MACAU' ? '21:34:00' : '21:30:00')),
        'items' => $rows,
    ];
}

$catalog = [
    'source' => 'captured-readonly-evidence:'.basename($input),
    'capturedAt' => $evidence['observations'][0]['observedAt'] ?? null,
    'origin' => $evidence['origin'] ?? null,
    'markets' => $markets,
];
IssueCatalog::validate($catalog);
if (!is_dir(dirname($output))) mkdir(dirname($output), 0700, true);
file_put_contents($output, json_encode($catalog, JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n");
fwrite(STDOUT, "wrote {$output} (".count($markets['MACAU']['items'])." Macau, ".count($markets['HONGKONG']['items'])." Hong Kong issues)\n");
