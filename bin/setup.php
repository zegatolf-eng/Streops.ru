<?php
declare(strict_types=1);
require_once __DIR__.'/../app/bootstrap.php';
if (PHP_SAPI!=='cli') exit(1);
if (($argv[1]??'')==='key') { echo base64_encode(random_bytes(32)).PHP_EOL; exit; }
keyBytes();
foreach (glob(ROOT.'/db/*.sql') as $file) {
    foreach (explode(';',file_get_contents($file)) as $statement) if (trim($statement)!=='') db()->exec($statement);
}
if (!row("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tracks' AND COLUMN_NAME='requester_id'")) {
    db()->exec('ALTER TABLE tracks ADD requester_id VARCHAR(32) NULL');
}
if (!row("SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tracks' AND INDEX_NAME='tracks_requester'")) {
    db()->exec('CREATE INDEX tracks_requester ON tracks(channel_id,requester_id,status,created)');
}
echo "Database schema installed.\n";
