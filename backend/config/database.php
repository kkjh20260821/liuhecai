<?php

return [
    'driver' => getenv('DB_DRIVER') ?: 'json',
    'host' => getenv('DB_HOST') ?: '127.0.0.1',
    'port' => (int) (getenv('DB_PORT') ?: 3306),
    'database' => getenv('DB_NAME') ?: 'dafuhao_rebuild',
    'username' => getenv('DB_USER') ?: 'dafuhao_app',
    'password' => getenv('DB_PASSWORD') ?: '',
    'charset' => getenv('DB_CHARSET') ?: 'utf8mb4',
];
