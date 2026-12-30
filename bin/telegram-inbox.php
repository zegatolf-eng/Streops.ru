<?php
declare(strict_types=1);
// A dedicated, bounded long-poll receiver for shared hosting. No public endpoint.
if(PHP_SAPI!=='cli')exit(1);
ini_set('display_errors','0');ini_set('zend.exception_ignore_args','1');umask(0077);
require __DIR__.'/../app/bootstrap.php';
require ROOT.'/app/control_v1.php';
require ROOT.'/app/auth_v1.php';
require ROOT.'/app/twitch.php';
require ROOT.'/app/panel.php';
require ROOT.'/app/access.php';
require ROOT.'/app/jobs.php';
require ROOT.'/app/telegram_bot.php';
function inboxFetch(int $offset,int $timeout): array {
    $token=providerCredential('telegram');
    if(telegramBotId()==='')throw new RuntimeException('unconfigured');
    $curl=curl_init('https://api.telegram.org/bot'.$token.'/getUpdates');
    $params=['timeout'=>$timeout,'limit'=>10,'allowed_updates'=>['message']];
    if($offset>0)$params['offset']=$offset;
    curl_setopt_array($curl,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>j($params),CURLOPT_HTTPHEADER=>['Content-Type: application/json'],CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT_MS=>2500,CURLOPT_TIMEOUT_MS=>($timeout+3)*1000,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS]);
    $raw=curl_exec($curl);$status=(int)curl_getinfo($curl,CURLINFO_RESPONSE_CODE);
    if($status===409)throw new RuntimeException('delivery_conflict',409);
    if($raw===false||$status!==200)throw new RuntimeException('network_or_api', $status);
    $res=json_decode($raw,true);
    if(!is_array($res)||empty($res['ok'])||!is_array($res['result']??null))throw new RuntimeException('invalid_response');
    return $res['result'];
}
function inboxHealth(string $state,int $count,int $lag,int $errors):void {
    $path=ROOT.'/var/telegram-inbox-health.json';
    $tmp=tempnam(ROOT.'/var','inbox-health-');
    if($tmp===false)return;
    if(file_put_contents($tmp,j(['at'=>gmdate('c'),'state'=>$state,'processed'=>$count,'max_delivery_lag_s'=>$lag,'errors'=>$errors]))!==false)rename($tmp,$path);
    else @unlink($tmp);
}
if(($argv[1]??'')==='--check'){
    if(!extension_loaded('curl')||!telegramBotId()||!db())exit(1);
    $w=telegramCall('getWebhookInfo');
    echo 'INBOX_CHECK_OK; delivery='.(empty($w['url'])?'polling':'webhook').'; pending='.(int)($w['pending_update_count']??0).PHP_EOL;
    exit;
}
if(count($argv)!==1||!is_file(ROOT.'/var/telegram-inbox.enabled'))exit;
$lock=fopen(ROOT.'/var/telegram-inbox.lock','c');
if(!$lock)exit(1);
// If a slow command overlaps the next cron tick, wait briefly rather
// than silently losing a whole minute of command reception.
$waitUntil=microtime(true)+55;
while(!flock($lock,LOCK_EX|LOCK_NB)){
    if(!is_file(ROOT.'/var/telegram-inbox.enabled')||microtime(true)>$waitUntil)exit;
    usleep(250000);
}
// Align the receiver's end to the next cron tick, even after manual startup.
$deadline=(floor(microtime(true)/60)+1)*60-0.8;
$offset=0;$count=0;$lag=0;$errors=0;
inboxHealth('running',$count,$lag,$errors);
while(is_file(ROOT.'/var/telegram-inbox.enabled')&&($remaining=$deadline-microtime(true))>3){
    try{
        $start=microtime(true);
        $updates=inboxFetch($offset,max(0,min(12,(int)floor($remaining-3))));
        foreach($updates as $update){
            if(!is_array($update)||!is_int($id=$update['update_id']??null)||$id<0)continue;
            // Do not advance beyond work we haven't begun. Telegram retains it.
            if(microtime(true)>$deadline-2)break;
            if(telegramClaimUpdate($update)){
                $sentAt=$update['message']['date']??null;
                if(is_int($sentAt))$lag=max($lag,max(0,time()-$sentAt));
                try{telegramBotUpdate($update);$count++;}
                catch(Throwable){$errors++;error_log('STREOPS: Telegram inbox command failed');}
            }
            $offset=max($offset,$id+1);
        }
        // Confirm completed IDs immediately on the next long poll. If the
        // process ends, the next run sees them and dedup prevents double replies.
        inboxHealth('running',$count,$lag,$errors);
        if(!$updates&&microtime(true)-$start<0.25)usleep(250000);
    }catch(Throwable $e){
        $errors++;
        inboxHealth($e->getCode()===409?'delivery_conflict':'retrying',$count,$lag,$errors);
        if($e->getCode()===409)exit(1); // webhook or another receiver active
        usleep(1000000);
    }
}
inboxHealth('idle',$count,$lag,$errors);
