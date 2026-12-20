<?php
// Dedicated local integration launcher. Set DB_* and APP_PORT in the parent
// process; never point this script at a shared or production database.
if (getenv('DB_DRIVER') !== 'mysql'
    || !str_ends_with((string)getenv('DB_NAME'), '_validation')
    || !in_array(getenv('DB_HOST'), ['127.0.0.1', 'localhost'], true)
    || getenv('APP_HOST') !== '127.0.0.1') {
    throw new RuntimeException('mysql-http-server requires a dedicated *_validation database');
}
chdir(dirname(__DIR__));
require __DIR__ . '/../vendor/autoload.php';
$argv = $_SERVER['argv'] = [__FILE__, 'start'];
support\App::run();
