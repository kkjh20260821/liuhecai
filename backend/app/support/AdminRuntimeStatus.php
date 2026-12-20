<?php
namespace app\support;

/** Read-only runtime information for this local rebuild. */
final class AdminRuntimeStatus
{
    public function __construct(private JsonStore $store) {}

    public function read(): array
    {
        $state = $this->store->read();
        $path = getenv('DFH_STATE_PATH') ?: dirname(__DIR__, 2).'/storage/state.json';
        $driver = strtolower(getenv('DB_DRIVER') ?: 'json');
        $isJson = $driver === 'json';
        $exists = $isJson && is_file($path);
        $bytes = $exists ? filesize($path) : false;
        $modified = $exists ? filemtime($path) : false;
        $migrations = glob(dirname(__DIR__, 2).'/database/migrations/*.sql') ?: [];
        $counts = [];
        foreach (['accounts','members','salespersons','orders','feedback','payments','adminAudit','announcements','quickTasks'] as $key) {
            $value = $state[$key] ?? [];
            $counts[$key] = is_array($value) ? count($value) : null;
        }
        return [
            'service' => 'dafuhao-rebuild-api',
            'storage' => $driver,
            'stateFile' => $isJson ? basename($path) : 'MySQL app_state',
            'stateBytes' => $bytes === false ? null : $bytes,
            'stateUpdatedAt' => $modified ? date(DATE_ATOM, $modified) : null,
            'phpVersion' => PHP_VERSION,
            'migrations' => count($migrations),
            'counts' => $counts,
            'workers' => null,
            'queue' => ['status' => 'UNINSTRUMENTED', 'label' => '未接入队列监控'],
            'telemetry' => ['cpu' => null, 'memory' => null, 'disk' => null, 'databaseConnections' => null],
            'notes' => ['这是本地重建运行状态，不代表源站后台监控结果。', '“—”表示当前部署未采集该指标，不等于资源占用为零。'],
            'readOnly' => true,
            'checkedAt' => date(DATE_ATOM),
        ];
    }
}
