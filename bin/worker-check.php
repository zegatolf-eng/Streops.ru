<?php
declare(strict_types=1);
// Read-only deployment preflight. No external API calls, mail, locks or queue updates.
if (PHP_SAPI!=='cli') exit(1);
ini_set('display_errors','0');
ini_set('zend.exception_ignore_args','1');
$failed=false;
$check=static function(string $name,bool $ok) use (&$failed): void {
    echo ($ok?'OK  ':'FAIL').' '.$name.PHP_EOL;
    if (!$ok) $failed=true;
};
$check('PHP >= 8.3',PHP_VERSION_ID>=80300);
foreach (['pdo_mysql','curl','mbstring','sodium','openssl','session','ctype'] as $ext) $check($ext,extension_loaded($ext));
if ($failed) exit(2);
require __DIR__.'/../app/bootstrap.php';
$env=ROOT.'/.env';
$check('Private configuration',is_file($env) && (fileperms($env)&0077)===0);
$check('Writable private var directory',is_dir(ROOT.'/var') && is_writable(ROOT.'/var') && (fileperms(ROOT.'/var')&0077)===0);
try { keyBytes(); $check('Application key',true); }
catch (Throwable) { $check('Application key',false); }
try {
    foreach (['users','channels','preferences','provider_jobs','mail_queue','rate_limits','auth_tokens','sessions','webhooks','subscriptions','events','notices','tracks','twitch_accounts'] as $table) {
        sql('SELECT 1 FROM `'.$table.'` LIMIT 0');
    }
    $check('Required MySQL tables',true);
    $queue=row("SELECT COUNT(*) AS n, COALESCE(SUM(kind='rule' AND status='pending' AND created<UTC_TIMESTAMP()-INTERVAL 5 MINUTE),0) AS stale, COALESCE(SUM(kind='rule' AND status='dispatching'),0) AS uncertain FROM provider_jobs WHERE status IN ('pending','dispatching')");
    echo 'Outstanding jobs: '.(int)$queue['n'].'; stale moderation: '.(int)$queue['stale'].'; moderation requiring manual review: '.(int)$queue['uncertain'].PHP_EOL;
    $check('No unresolved moderation dispatches',(int)$queue['uncertain']===0);
} catch (Throwable) { $check('MySQL schema and queue inspection',false); }
try {
    $check('HTTPS application URL',str_starts_with(appUrl(),'https://'));
    $id=cfg('TWITCH_CLIENT_ID'); $secret=cfg('TWITCH_CLIENT_SECRET'); $event=cfg('TWITCH_EVENTSUB_SECRET');
    $check('Twitch webhook configuration present',$id!=='' && $secret!=='' && strlen($event)>=10 && strlen($event)<=100);
} catch (Throwable) { $check('Twitch configuration',false); }
echo $failed?"Preflight failed. Worker was not started.\n":"Preflight passed. No provider or worker actions were performed.\n";
exit($failed?2:0);
