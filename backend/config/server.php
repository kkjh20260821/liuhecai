<?php

return [
    'listen' => 'http://' . (getenv('APP_HOST') ?: '127.0.0.1') . ':' . (getenv('APP_PORT') ?: '8787'),
    'transport' => 'tcp',
    'context' => [],
    'name' => 'dafuhao-api',
    'count' => max(1, (int) (getenv('WEBMAN_WORKERS') ?: 2)),
    'user' => '',
    'group' => '',
    'reusePort' => false,
    'event_loop' => '',
    'pid_file' => runtime_path('dafuhao.pid'),
    'stdout_file' => runtime_path('logs/stdout.log'),
    'log_file' => runtime_path('logs/workerman.log'),
    'status_file' => runtime_path('status.log'),
    // One 20 MiB image expands to about 27 MiB as base64 JSON.
    'max_package_size' => 32 * 1024 * 1024,
];
