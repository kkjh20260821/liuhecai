<?php

return [
    'env' => getenv('APP_ENV') ?: 'local',
    'debug' => filter_var(getenv('APP_DEBUG') ?: 'false', FILTER_VALIDATE_BOOL),
    'key' => getenv('APP_KEY') ?: '',
    'origin' => getenv('APP_ORIGIN') ?: '',
    'default_timezone' => getenv('APP_TIMEZONE') ?: 'Asia/Shanghai',
    'session_ttl' => max(900, (int) (getenv('SESSION_TTL_SECONDS') ?: 43200)),
    'controller_reuse' => false,
    'public_path' => base_path('public'),
    'runtime_path' => base_path('runtime'),
    'request_class' => support\Request::class,
    'error_reporting' => E_ALL,
];
