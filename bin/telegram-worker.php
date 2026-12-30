<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(1);
ini_set('display_errors','0');ini_set('zend.exception_ignore_args','1');umask(0077);
require __DIR__.'/../app/bootstrap.php';
require ROOT.'/app/auth_v1.php';
require ROOT.'/app/twitch.php';
require ROOT.'/app/panel.php';
require ROOT.'/app/access.php';
require ROOT.'/app/jobs.php';
if(!telegramBotId()||!twitchReady()){echo "Telegram or Twitch not configured\n";exit(0);}
if(($argv[1]??'')==='--check'){echo "Telegram worker configuration OK\n";exit(0);}
if(count($argv)!==1)exit(2);
$lock=fopen(ROOT.'/var/worker.lock','c');
if(!$lock||!flock($lock,LOCK_EX|LOCK_NB))exit(0);
$deadline=microtime(true)+45;
try{
    // One bounded batch of linked channels. Also works when EventSub is delayed.
    $cursorFile=ROOT.'/var/telegram-cursor';$cursor=is_file($cursorFile)?(int)file_get_contents($cursorFile):0;
    $channels=sql("SELECT c.* FROM channels c JOIN preferences p ON p.channel_id=c.id AND p.name='telegram' WHERE c.twitch_id IS NOT NULL AND c.id>? AND JSON_UNQUOTE(JSON_EXTRACT(p.value,'$.bot'))=? ORDER BY c.id LIMIT 8",[$cursor,telegramBotId()])->fetchAll();
    if(!$channels)file_put_contents($cursorFile,'0',LOCK_EX);
    foreach($channels as $ch){
        if(microtime(true)>$deadline-22)break;
        try{
            $active=pref($ch,'telegram');
            if(telegramLinked($ch,$active)&&empty(pref($ch,'telegram-pause')['paused'])&&plan($ch)!=='start'){
                [$status,$body]=helix('streams',appToken(),'GET',['user_id'=>$ch['twitch_id']]);
                if($status===200){
                    $stream=$body['data'][0]??[];$id=(string)($stream['id']??'');
                    if(preg_match('/^\d{1,32}$/D',$id))queueProviderJob($ch,'telegram','stream:'.$id,['target'=>$active['target'],'stream'=>$id,'binding'=>$active['binding']]);
                }
            }
        }catch(Throwable){error_log('STREOPS: Telegram stream check unavailable');}
        file_put_contents($cursorFile,(string)$ch['id'],LOCK_EX);
    }
    workProviderJobs($deadline,true);
    sql('DELETE FROM rate_limits WHERE expires_at<UTC_TIMESTAMP() LIMIT 300');
    touch(ROOT.'/var/telegram-worker-complete');
}catch(Throwable){error_log('STREOPS: Telegram worker unavailable');exit(1);}
