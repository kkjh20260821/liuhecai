<?php
if($argc!==2)exit(2);
$db=new SQLite3($argv[1],SQLITE3_OPEN_READONLY);
echo 'bodies='.$db->querySingle('SELECT COUNT(*) FROM wechat_message_bodies').PHP_EOL;
echo 'integrity='.$db->querySingle('PRAGMA integrity_check').PHP_EOL;
