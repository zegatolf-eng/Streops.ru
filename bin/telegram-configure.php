<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(1);
ini_set('display_errors','0');ini_set('zend.exception_ignore_args','1');umask(0077);
require __DIR__.'/../app/bootstrap.php';
require ROOT.'/app/control_v1.php';
require ROOT.'/app/twitch.php';
require ROOT.'/app/jobs.php';
require ROOT.'/app/telegram_bot.php';
function setupCall(string $token,string $method,array $params=[]): array {
    [$status,$body]=twitchHttp('https://api.telegram.org/bot'.$token.'/'.$method,'POST',['Content-Type: application/json'],j($params?: (object)[]));
    if($status!==200||empty($body['ok']))throw new RuntimeException('Telegram '.$method.' failed: HTTP '.$status);
    return $body;
}
try{
    $token=trim((string)fgets(STDIN));
    if(!preg_match('/^\d{1,20}:[A-Za-z0-9_-]{20,100}$/D',$token))throw new RuntimeException('Invalid token format');
    $me=setupCall($token,'getMe')['result']??[];
    $name=(string)($me['username']??'');if(!preg_match('/^[A-Za-z0-9_]{5,32}$/D',$name))throw new RuntimeException('Bot identity unavailable');
    $url=appUrl().'/webhooks/telegram';$old=setupCall($token,'getWebhookInfo')['result']??[];
    if(!empty($old['url'])&&$old['url']!==$url)throw new RuntimeException('Bot has a different webhook. Migration requires review.');
    $lock=fopen(ROOT.'/var/site-control.lock','c');if(!$lock||!flock($lock,LOCK_EX))throw new RuntimeException('Settings lock unavailable');
    $previous=opsRead();$saved=$previous;
    if(file_exists(OPS_PATH)){ $backup=tempnam(ROOT.'/var','telegram-settings-');if(!$backup||!copy(OPS_PATH,$backup)||!chmod($backup,0600))throw new RuntimeException('Private backup failed'); }
    $saved['services']['telegram']=['secret'=>seal($token)];
    if(!empty($saved['seed']))$saved['version']++;
    $saved['audit'][]=['at'=>now(),'action'=>'Telegram · подключение бота с хостинга','actor'=>OPS_OWNER];$saved['audit']=array_slice($saved['audit'],-100);
    opsSave($saved);
    // Verify encrypted settings before registering Telegram callback.
    if(!hash_equals($token,providerCredential('telegram')))throw new RuntimeException('Credential verification failed');
    $poll=is_file(ROOT.'/var/telegram-inbox.enabled');
    if($poll)setupCall($token,'deleteWebhook',['drop_pending_updates'=>false]);
    else setupCall($token,'setWebhook',['url'=>$url,'secret_token'=>telegramWebhookSecret(),'allowed_updates'=>['message'],'max_connections'=>4,'drop_pending_updates'=>false]);
    $info=setupCall($token,'getWebhookInfo')['result']??[];
    if(($info['url']??null)!==($poll?'':$url))throw new RuntimeException('Delivery verification failed');
    echo "BOT @".$name." verified; ".($poll?'long polling':'HTTPS webhook')."; encrypted token saved\n";
    setupCall($token,'setMyCommands',['commands'=>[['command'=>'start','description'=>'Открыть помощника'],['command'=>'status','description'=>'Статус анонсов'],['command'=>'preview','description'=>'Предпросмотр в личном чате'],['command'=>'enable','description'=>'Включить анонсы'],['command'=>'pause','description'=>'Пауза анонсов'],['command'=>'settings','description'=>'Настройки и шаблон'],['command'=>'help','description'=>'Помощь']]]);
    setupCall($token,'setMyDescription',['description'=>'Streops — помощник стримера. Автоматические анонсы Twitch в вашем Telegram-канале, готовый шаблон и управление из личного чата. Подключение: streops.ru.']);
    setupCall($token,'setMyShortDescription',['short_description'=>'Streops · автоматические анонсы Twitch и управление каналом']);
    echo "BOT_MENU_OK\n";
}catch(Throwable $e){echo "BOT_SETUP_FAILED: ".($e instanceof RuntimeException?$e->getMessage():'Provider or configuration error')."\n";exit(1);}
