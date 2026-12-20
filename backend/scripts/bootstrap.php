<?php

chdir(dirname(__DIR__));
require_once __DIR__.'/../vendor/autoload.php';
Dotenv\Dotenv::createUnsafeImmutable(dirname(__DIR__))->safeLoad();
date_default_timezone_set(getenv('APP_TIMEZONE') ?: 'Asia/Shanghai');

function database_connection(): PDO
{
    return new PDO('mysql:host='.(getenv('DB_HOST')?:'127.0.0.1').';port='.(getenv('DB_PORT')?:'3306').';dbname='.(getenv('DB_NAME')?:'dafuhao_rebuild').';charset=utf8mb4',getenv('DB_USER')?:'dafuhao_app',getenv('DB_PASSWORD')?:'',[
        PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES=>false,
    ]);
}
