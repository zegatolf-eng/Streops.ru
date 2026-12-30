<?php
declare(strict_types=1);

function telegramCall(string $method,array $params=[]): array {
    $credential=providerCredential('telegram');
    if(!telegramBotId())throw new UserError('Telegram не настроен.');
    [$status,$body]=twitchHttp('https://api.telegram.org/bot'.$credential.'/'.$method,'POST',['Content-Type: application/json'],j($params?: (object)[]));
    if($status!==200||empty($body['ok']))throw new UserError('Telegram отклонил запрос. Проверьте права бота.');
    return (array)($body['result']??[]);
}
function telegramWebhookSecret(): string {
    $key=providerCredential('telegram');
    return $key!==''?hash_hmac('sha256','streops-telegram-webhook-v1',$key):'';
}
function telegramId(mixed $value): string {
    $s=is_int($value)||is_string($value)?(string)$value:'';
    return preg_match('/^[1-9][0-9]{0,15}$/D',$s)?$s:'';
}
function telegramBotLink(array $ch): void {
    requirePermission($ch,'owner');
    if(empty($ch['twitch_id'])||plan($ch)==='start')throw new UserError('Подключите Twitch и проверьте тариф.');
    limit('telegram-bot-link:'.$ch['id'],6,600);
    $me=telegramCall('getMe');$name=(string)($me['username']??'');
    if(!preg_match('/^[A-Za-z0-9_]{5,32}$/D',$name))throw new UserError('Бот недоступен.');
    $code=bin2hex(random_bytes(16));
    atomic(function()use($ch,$code,$name){
        row('SELECT id FROM channels WHERE id=? FOR UPDATE',[$ch['id']]);
        setPref($ch,'telegram-bot-pending',[]);
        setPref($ch,'telegram-bot-link',['hash'=>hash('sha256',$code),'expires'=>time()+900,'bot'=>telegramBotId(),'twitch'=>(string)$ch['twitch_id']]);
    });
    $_SESSION['telegram_bot_link']=['channel'=>(int)$ch['id'],'url'=>'https://t.me/'.$name.'?start=s_'.$ch['id'].'_'.$code,'expires'=>time()+900];
}
function telegramBotReply(string $user,string $text,?array $keyboard=null): void {
    $data=['chat_id'=>$user,'text'=>$text,'link_preview_options'=>['is_disabled'=>true]];
    $data['reply_markup']=$keyboard??['remove_keyboard'=>true];
    telegramCall('sendMessage',$data);
}
function telegramBotMenu(string $user,string $text): void {
    telegramBotReply($user,$text,['keyboard'=>[[['text'=>'Статус'],['text'=>'Предпросмотр']],[['text'=>'Включить'],['text'=>'Пауза']],[['text'=>'Настройки'],['text'=>'Помощь']]],'resize_keyboard'=>true,'is_persistent'=>true]);
}
function telegramBotRights(): array {
    return ['is_anonymous'=>false,'can_manage_chat'=>true,'can_delete_messages'=>false,'can_manage_video_chats'=>false,'can_restrict_members'=>false,'can_promote_members'=>false,'can_change_info'=>false,'can_invite_users'=>false,'can_post_messages'=>true,'can_edit_messages'=>false,'can_post_stories'=>false,'can_edit_stories'=>false,'can_delete_stories'=>false];
}
function telegramBotPick(string $user,int $request): void {
    $rights=telegramBotRights();
    telegramBotReply($user,"Выберите свой Telegram-канал. Telegram предложит добавить бота с правом публикации. После проверки анонсы включатся автоматически.",['keyboard'=>[[['text'=>'Выбрать канал','request_chat'=>['request_id'=>$request,'chat_is_channel'=>true,'user_administrator_rights'=>$rights,'bot_administrator_rights'=>$rights,'request_title'=>true]]]],'resize_keyboard'=>true,'one_time_keyboard'=>true]);
}
function telegramBotFind(string $name,string $user): array {
    return sql("SELECT c.* FROM channels c JOIN preferences p ON p.channel_id=c.id AND p.name=? WHERE JSON_UNQUOTE(JSON_EXTRACT(p.value,'$.user'))=? AND JSON_UNQUOTE(JSON_EXTRACT(p.value,'$.bot'))=? ORDER BY c.id LIMIT 2",[$name,$user,telegramBotId()])->fetchAll();
}
function telegramBotStart(string $user,string $arg): bool {
    if(!preg_match('/^s_([1-9][0-9]{0,18})_([a-f0-9]{32})$/D',$arg,$m))return false;
    $ch=row('SELECT * FROM channels WHERE id=?',[$m[1]]);
    if(!$ch||plan($ch)==='start'||empty($ch['twitch_id']))return false;
    $request=random_int(1,2147483647);
    $ok=atomic(function()use($ch,$m,$user,$request){
        row('SELECT id FROM channels WHERE id=? FOR UPDATE',[$ch['id']]);
        $v=pref($ch,'telegram-bot-link');
        if(($v['expires']??0)<time()||($v['bot']??'')!==telegramBotId()||($v['twitch']??'')!==(string)$ch['twitch_id']||!hash_equals((string)($v['hash']??''),hash('sha256',$m[2])))return false;
        setPref($ch,'telegram-bot-link',[]);
        setPref($ch,'telegram-bot-pending',['user'=>$user,'request'=>$request,'expires'=>time()+900,'bot'=>telegramBotId(),'twitch'=>(string)$ch['twitch_id']]);
        return true;
    });
    if($ok)telegramBotPick($user,$request);
    return $ok;
}
function telegramBotCanPost(array $member,bool $ownerAllowed): bool {
    return ($ownerAllowed&&($member['status']??'')==='creator')||(($member['status']??'')==='administrator'&&($member['can_post_messages']??false)===true);
}
function telegramBotShared(string $user,array $shared): void {
    $target=(string)($shared['chat_id']??'');$request=$shared['request_id']??null;
    if(!preg_match('/^-100\d{1,16}$/D',$target)||!is_int($request))throw new UserError('Выберите канал Telegram.');
    $channels=telegramBotFind('telegram-bot-pending',$user);
    $ch=null;$pending=[];
    foreach($channels as $candidate){$v=pref($candidate,'telegram-bot-pending');if(($v['request']??null)===$request&&($v['expires']??0)>=time()&&($v['twitch']??'')===(string)$candidate['twitch_id']){$ch=$candidate;$pending=$v;break;}}
    if(!$ch||plan($ch)==='start')throw new UserError('Ссылка устарела. Начните подключение на Streops.ru.');
    $info=telegramCall('getChat',['chat_id'=>$target]);
    if(($info['type']??'')!=='channel'||(string)($info['id']??'')!==$target)throw new UserError('Выберите именно Telegram-канал.');
    if(!telegramBotCanPost(telegramCall('getChatMember',['chat_id'=>$target,'user_id'=>telegramBotId()]),false))throw new UserError('Добавьте бота администратором с правом публикации, затем повторите выбор.');
    if(!telegramBotCanPost(telegramCall('getChatMember',['chat_id'=>$target,'user_id'=>$user]),true))throw new UserError('Для подключения нужны права администратора канала.');
    $binding=['target'=>$target,'bot'=>telegramBotId(),'twitch'=>(string)$ch['twitch_id'],'binding'=>bin2hex(random_bytes(16)),'linked'=>now(),'user'=>$user,'title'=>mb_substr((string)($info['title']??$target),0,100)];
    atomic(function()use($ch,$pending,$binding){
        $current=row('SELECT twitch_id FROM channels WHERE id=? FOR UPDATE',[$ch['id']]);
        if(($current['twitch_id']??null)!==$ch['twitch_id']||pref($ch,'telegram-bot-pending')!==$pending||$pending['expires']<time()||!telegramLinked($ch,$binding)||plan($ch)==='start')throw new UserError('Подключение устарело.');
        setPref($ch,'telegram',$binding);setPref($ch,'telegram-pause',['paused'=>false]);setPref($ch,'telegram-bot-pending',[]);setPref($ch,'telegram-challenge',[]);
    });
    telegramBotMenu($user,"✅ Канал «".$binding['title']."» подключён! Анонсы включены. Название, категория и ссылка Twitch подставляются автоматически. Настройки уже заполнены.");
}
function telegramBotCurrent(string $user): ?array {
    $valid=[];
    foreach(telegramBotFind('telegram',$user) as $ch){$v=pref($ch,'telegram');if(($v['user']??'')===$user&&telegramLinked($ch,$v)&&plan($ch)!=='start')$valid[]=$ch;}
    return count($valid)===1?$valid[0]:null;
}
function telegramBotUpdate(array $update): void {
    $m=$update['message']??[];
    if(!is_array($m)||($m['chat']['type']??'')!=='private'||!empty($m['from']['is_bot']))return;
    $user=telegramId($m['from']['id']??null);
    if($user===''||telegramId($m['chat']['id']??null)!==$user)return;
    limit('telegram-user:'.$user,15,60);
    try{
        if(is_array($m['chat_shared']??null)){telegramBotShared($user,$m['chat_shared']);return;}
        $text=trim((string)($m['text']??''));
        if(preg_match('/^\/start\s+(\S+)$/D',$text,$match)){if(telegramBotStart($user,$match[1]))return;telegramBotReply($user,'Ссылка недействительна или уже использована. Откройте https://streops.ru/panel/misc?tab=telegram и получите новую.');return;}
        $ch=telegramBotCurrent($user);
        if(!$ch){telegramBotReply($user,"👋 Streops — помощник стримера.\nПодключите канал из кабинета: https://streops.ru/panel/misc?tab=telegram\nПосле этого здесь можно управлять анонсами.");return;}
        $active=pref($ch,'telegram');
        if(in_array($text,['/enable','Включить','/pause','Пауза'],true)){
            $pause=in_array($text,['/pause','Пауза'],true);
            if(!$pause&&(!telegramBotCanPost(telegramCall('getChatMember',['chat_id'=>$active['target'],'user_id'=>$user]),true)||!telegramBotCanPost(telegramCall('getChatMember',['chat_id'=>$active['target'],'user_id'=>telegramBotId()]),false)))throw new UserError('Проверьте права публикации в канале.');
            atomic(function()use($ch,$active,$pause){row('SELECT id FROM channels WHERE id=? FOR UPDATE',[$ch['id']]);if(pref($ch,'telegram')!==$active)throw new UserError('Подключение изменилось.');setPref($ch,'telegram-pause',['paused'=>$pause]);});
            telegramBotMenu($user,$pause?'⏸ Анонсы приостановлены.':'✅ Анонсы включены.');return;
        }
        if(in_array($text,['/preview','Предпросмотр'],true)){
            $stream=data($ch['stream_json']??null)+['title'=>'Пример названия трансляции','game_name'=>'Общение'];
            $payload=telegramPayload($ch,$stream,pref($ch,'telegram-draft'),$user,false);
            $payload['chat_id']=$user;
            telegramCall(isset($payload['photo'])?'sendPhoto':'sendMessage',$payload);return;
        }
        if(in_array($text,['/settings','Настройки'],true)){telegramBotReply($user,'Редактируйте текст, картинку, кнопку и премиум-эмодзи в личном кабинете.',['inline_keyboard'=>[[['text'=>'Открыть настройки','url'=>appUrl().'/panel/misc?tab=telegram']]]]);return;}
        if(in_array($text,['/help','Помощь'],true)){telegramBotMenu($user,"/status — состояние\n/preview — пример в личном чате\n/enable — включить\n/pause — приостановить\n/settings — шаблон и оформление\nНичего не публикуется по команде предпросмотра.");return;}
        $paused=!empty(pref($ch,'telegram-pause')['paused']);
        telegramBotMenu($user,"STREOPS · ".$ch['twitch_login']."\nКанал: ".($active['title']??$active['target'])."\nАнонсы: ".($paused?'приостановлены':'включены')."\nНастройки доступны на сайте.");
    }catch(UserError $e){telegramBotReply($user,$e->getMessage());}
}
function telegramWebhook(): never {
    $secret=telegramWebhookSecret();
    if($secret===''||!hash_equals($secret,(string)($_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN']??'')))jsonOut(['ok'=>false],403);
    $raw=file_get_contents('php://input',false,null,0,131073);
    if(!is_string($raw)||strlen($raw)>131072)jsonOut(['ok'=>false],413);
    $update=data($raw);$id=$update['update_id']??null;
    if(!is_int($id)||$id<0)jsonOut(['ok'=>false],400);
    $bucket=hash('sha256','telegram-update:'.telegramBotId().':'.$id);
    if(!sql('INSERT IGNORE INTO rate_limits VALUES (?,1,?)',[$bucket,future(86400)])->rowCount())jsonOut(['ok'=>true]);
    try{telegramBotUpdate($update);}catch(Throwable){error_log('STREOPS: Telegram bot update failed');}
    jsonOut(['ok'=>true]);
}
