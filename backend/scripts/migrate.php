<?php
require __DIR__.'/bootstrap.php';

$pdo=database_connection();
if((int)$pdo->query("SELECT GET_LOCK('dafuhao_schema_migration',10)")->fetchColumn()!==1)throw new RuntimeException('Another migration is running');
try {
    $pdo->exec('CREATE TABLE IF NOT EXISTS schema_migrations (name VARCHAR(191) PRIMARY KEY, checksum CHAR(64) NOT NULL, applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB');
    $done=$pdo->query('SELECT name,checksum FROM schema_migrations')->fetchAll(PDO::FETCH_KEY_PAIR);
    foreach(glob(__DIR__.'/../database/migrations/*.sql') as $file){
        $name=basename($file);$hash=hash_file('sha256',$file);
        if(isset($done[$name])){
            if($done[$name]!==$hash)throw new RuntimeException("Applied migration changed: $name");
            echo "SKIP $name\n";continue;
        }
        // MySQL DDL commits implicitly. All statements are idempotent for interrupted reruns.
        $pdo->exec(file_get_contents($file));
        $stmt=$pdo->prepare('INSERT INTO schema_migrations (name,checksum) VALUES (?,?)');$stmt->execute([$name,$hash]);
        echo "APPLIED $name\n";
    }
} finally {$pdo->query("SELECT RELEASE_LOCK('dafuhao_schema_migration')");}
