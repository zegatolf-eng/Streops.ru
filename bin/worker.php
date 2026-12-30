<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit(1);
ini_set('display_errors','0');
ini_set('zend.exception_ignore_args','1');
umask(0077);
if (($argv[1]??'')==='--check') {
    require __DIR__.'/worker-check.php';
    exit;
}
if (count($argv)!==1) { fwrite(STDERR,"Usage: php bin/worker.php [--check]\n"); exit(2); }
require __DIR__.'/../app/bootstrap.php';
require ROOT.'/app/auth_v1.php';
require ROOT.'/app/twitch.php';
require ROOT.'/app/panel.php';
require ROOT.'/app/emotes.php';
require ROOT.'/app/access.php';
require ROOT.'/app/jobs.php';
require ROOT.'/app/rules.php';
$lock=@fopen(ROOT.'/var/worker.lock','c');
if (!$lock) { error_log('STREOPS: worker lock unavailable'); exit(1); }
if (!flock($lock,LOCK_EX|LOCK_NB)) exit;
$deadline=microtime(true)+43;
if (mailReady()) {
    foreach (sql('SELECT * FROM mail_queue WHERE attempts<6 AND next_attempt<=UTC_TIMESTAMP() ORDER BY id LIMIT 10')->fetchAll() as $mail) {
        if (microtime(true)>$deadline-12) break;
        try { sendMail($mail); sql('DELETE FROM mail_queue WHERE id=?',[$mail['id']]); }
        catch (Throwable $e) {
            sql('UPDATE mail_queue SET attempts=attempts+1,next_attempt=? WHERE id=?',[future(60*(2**$mail['attempts'])),$mail['id']]);
            error_log('STREOPS: SMTP queue attempt failed');
        }
    }
}
try { daWorker(min($deadline,microtime(true)+12)); }catch(Throwable){error_log('DonationAlerts sync failed');}
// Handle viewer requests and moderation before optional catalog/AI work.
workProviderJobs($deadline);
try { if (microtime(true)<$deadline-16) telegramPoll(min($deadline-8,microtime(true)+12)); }
catch(Throwable) { error_log('STREOPS: Telegram polling unavailable'); }

if(twitchReady()){
    try{refreshBadgeCatalog('');}catch(Throwable){error_log('STREOPS: global badges unavailable');}
    $badgeCursor=ROOT.'/var/badge-cursor';
    $after=is_file($badgeCursor)?(int)file_get_contents($badgeCursor):0;
    $ids=sql('SELECT id,twitch_id FROM channels WHERE twitch_id IS NOT NULL AND id>? ORDER BY id LIMIT 15',[$after])->fetchAll();
    if(!$ids)file_put_contents($badgeCursor,'0',LOCK_EX);
    foreach($ids as $entry){
        if(microtime(true)>$deadline-12)break;
        try{refreshBadgeCatalog((string)$entry['twitch_id']);}catch(Throwable){error_log('STREOPS: channel badges unavailable');}
        file_put_contents($badgeCursor,(string)$entry['id'],LOCK_EX);
    }
}
try {
    if (microtime(true)<$deadline-7) refreshGlobalEmotes();
} catch (Throwable $e) {
    error_log('STREOPS: 7TV global cache unavailable');
}
$file=ROOT.'/var/twitch-cursor';
$cursor=is_file($file)?(int)file_get_contents($file):0;
$channel=row('SELECT * FROM channels WHERE twitch_id IS NOT NULL AND id>? ORDER BY id LIMIT 1',[$cursor]);
if (!$channel) $channel=row('SELECT * FROM channels WHERE twitch_id IS NOT NULL ORDER BY id LIMIT 1');
if ($channel && microtime(true)<$deadline-16) {
    try {
        if (twitchReady()) subscribe($channel,$deadline);
    } catch (Throwable $e) {
        error_log('STREOPS: EventSub synchronization failed');
    }
    try {
        if (microtime(true)<$deadline-7) refreshEmotes($channel);
    } catch (Throwable $e) {
        error_log('STREOPS: 7TV channel cache unavailable');
    }
    file_put_contents($file,(string)$channel['id'],LOCK_EX);
}
try { if (microtime(true)<$deadline-20) mixFeedbackWorker($deadline); }
catch (Throwable) { error_log('STREOPS: automatic music feedback unavailable'); }
mixWorker($deadline);
try { waveRefreshReleases($deadline); }
catch (Throwable) { error_log('STREOPS: music releases unavailable'); }
try { refreshArtistCharts($deadline); }
catch (Throwable $e) { error_log('STREOPS: artist chart unavailable'); }
refreshProviderSets(null,$deadline);
if ($channel) refreshProviderSets($channel,$deadline);
if (twitchReady()) {
    foreach (sql('SELECT * FROM channels WHERE twitch_id IS NOT NULL ORDER BY stream_checked LIMIT 50')->fetchAll() as $channel) {
        if (microtime(true)>$deadline-7) break;
        try { refreshStream($channel); } catch (Throwable $e) { error_log('STREOPS: Twitch stream status unavailable'); }
    }
}
foreach ([
    'DELETE FROM rate_limits WHERE expires_at<UTC_TIMESTAMP() LIMIT 500',
    'DELETE FROM auth_tokens WHERE expires_at<UTC_TIMESTAMP() LIMIT 500',
    'DELETE FROM telegram_link_requests WHERE expires_at<UTC_TIMESTAMP() LIMIT 500',
    'DELETE FROM mail_queue WHERE attempts>=6 AND next_attempt<UTC_TIMESTAMP()-INTERVAL 7 DAY LIMIT 500',
    'DELETE FROM sessions WHERE last_seen<UTC_TIMESTAMP()-INTERVAL 30 DAY LIMIT 500',
    'DELETE FROM webhooks WHERE received<UTC_TIMESTAMP()-INTERVAL 14 DAY LIMIT 500',
    "DELETE FROM provider_jobs WHERE status<>'pending' AND created<UTC_TIMESTAMP()-INTERVAL 14 DAY LIMIT 500",
    'DELETE FROM events WHERE created<UTC_TIMESTAMP()-INTERVAL 100 DAY LIMIT 500',
] as $query) {
    if (microtime(true)>$deadline-2) break;
    sql($query);
}

touch(ROOT.'/var/worker-complete');
