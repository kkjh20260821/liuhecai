<?php
require __DIR__.'/bootstrap.php';require __DIR__.'/issue-deletion-fixture.php';
if(getenv('DB_DRIVER')!=='mysql'||!str_ends_with(getenv('DB_NAME')?:'','_validation')||getenv('DB_HOST')!=='127.0.0.1')throw new RuntimeException('Use a fresh owned validation database');
$pdo=database_connection();if((int)$pdo->query('SELECT COUNT(*) FROM app_state')->fetchColumn()!==0)throw new RuntimeException('Expected fresh database');
(new app\support\MySqlStore())->update(function($s){$s=issue_deletion_fixture($s);$s['issueCatalog']['markets']['MACAU']['current']='2026801';return $s;});
echo 'SEEDED isolated catalog deletion HTTP fixture'.PHP_EOL;
