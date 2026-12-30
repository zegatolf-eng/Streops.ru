<?php
declare(strict_types=1);

function telegramCall(string $method,array $params=[]): array {
    $credential=providerCredential('telegram');
    if(!telegramBotId())throw new UserError('Telegram не настроен.');
    try{[$status,$body]=twitchHttp('https://api.telegram.org/bot'.$credential.'/'.$method,'POST',['Content-Type: application/json'],j($params?: (object)[]));}
    catch(UserError){throw new UserError('Telegram временно недоступен. Повторите команду немного позже.');}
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
function telegramAccount(array $ch): ?array {
    return row('SELECT * FROM telegram_accounts WHERE user_id=? AND bot_id=?',[$ch['owner_id'],telegramBotId()]);
}
function telegramAccountByUser(string $user): ?array {
    return row('SELECT * FROM telegram_accounts WHERE telegram_id=? AND bot_id=?',[$user,telegramBotId()]);
}
function telegramAccountMatches(array $ch,string $user): bool {
    $a=telegramAccount($ch);
    return $a&&($a['telegram_id']??'')===$user;
}
function telegramBotLink(array $ch): string {
    requirePermission($ch,'owner');limit('telegram-bot-link:'.$ch['id'],6,600);
    $me=telegramCall('getMe');$name=(string)($me['username']??'');
    if(!preg_match('/^[A-Za-z0-9_]{5,32}$/D',$name))throw new UserError('Бот недоступен.');
    if(telegramAccount($ch))return 'https://t.me/'.$name;
    // The URL contains only an opaque random value, not a site account ID.
    $code=bin2hex(random_bytes(24));
    atomic(function()use($ch,$code){
        $u=row('SELECT id,auth_version FROM users WHERE id=? FOR UPDATE',[$ch['owner_id']]);
        if(!$u)throw new UserError('Аккаунт не найден.');
        sql("DELETE FROM auth_tokens WHERE user_id=? AND purpose='telegram-link'",[$u['id']]);
        sql("INSERT INTO auth_tokens(hash,user_id,purpose,payload,expires_at) VALUES (?,?,'telegram-link',?,?)",[hash('sha256',$code),$u['id'],telegramBotId().':'.(int)$u['auth_version'],future(300)]);
    });
    return 'https://t.me/'.$name.'?start=a_'.$code;
}
function telegramAccountUnlink(array $ch): void {
    requirePermission($ch,'owner');
    atomic(function()use($ch){
        row('SELECT id FROM users WHERE id=? FOR UPDATE',[$ch['owner_id']]);
        row('SELECT id FROM channels WHERE id=? FOR UPDATE',[$ch['id']]);
        $a=telegramAccount($ch);
        if($a)sql('DELETE FROM telegram_link_requests WHERE bot_id=? AND telegram_id=?',[$a['bot_id'],$a['telegram_id']]);
        sql('DELETE FROM telegram_accounts WHERE user_id=?',[$ch['owner_id']]);
        sql("DELETE FROM auth_tokens WHERE user_id=? AND purpose='telegram-link'",[$ch['owner_id']]);
        setPref($ch,'telegram-bot-pending',[]);setPref($ch,'telegram-bot-link',[]);
        // Revoke personal bot management, but preserve existing channel announcements.
    });
}
function telegramBotReply(string $user,string $text,?array $keyboard=null): void {
    $data=['chat_id'=>$user,'text'=>$text,'link_preview_options'=>['is_disabled'=>true]];
    $data['reply_markup']=$keyboard??['remove_keyboard'=>true];
    telegramBotSend('sendMessage',$data);
}
// During an authenticated webhook, send the final text reply in its HTTP response.
// Outside that request (website linking, CLI, notifications), keep the ordinary API.
function telegramBotSend(string $method,array $data): void {
    if($method==='sendMessage'&&isset($GLOBALS['telegramWebhookReply'])&&$GLOBALS['telegramWebhookReply']===[]){
        $GLOBALS['telegramWebhookReply']=['method'=>$method]+$data;
        return;
    }
    telegramCall($method,$data);
}
function telegramBotResponse(array $update): array {
    $GLOBALS['telegramWebhookReply']=[];
    try {
        telegramBotUpdate($update);
        return $GLOBALS['telegramWebhookReply']?:['ok'=>true];
    } finally {unset($GLOBALS['telegramWebhookReply']);}
}
function telegramReverseLink(string $user,array $from=[]): string {
    $secret=bin2hex(random_bytes(24));
    $username=(string)($from['username']??'');if(!preg_match('/^[A-Za-z0-9_]{1,32}$/D',$username))$username='';
    $display=mb_substr(trim((string)($from['first_name']??'').' '.(string)($from['last_name']??'')),0,100);
    sql('INSERT INTO telegram_link_requests(bot_id,telegram_id,token_hash,username,display_name,expires_at) VALUES (?,?,?,?,?,?) ON DUPLICATE KEY UPDATE token_hash=VALUES(token_hash),username=VALUES(username),display_name=VALUES(display_name),expires_at=VALUES(expires_at)',[telegramBotId(),$user,hash('sha256',$secret),$username,$display,future(600)]);
    return appUrl().'/telegram/connect?key='.$secret;
}
function telegramReversePending(string $hash,bool $lock=false): ?array {
    if(!preg_match('/^[a-f0-9]{64}$/D',$hash)||telegramBotId()==='')return null;
    return row('SELECT * FROM telegram_link_requests WHERE token_hash=? AND bot_id=? AND expires_at>UTC_TIMESTAMP()'.($lock?' FOR UPDATE':''),[$hash,telegramBotId()]);
}
function telegramReverseSession(): string {
    $hash=$_SESSION['telegram_reverse']??'';
    return is_string($hash)&&preg_match('/^[a-f0-9]{64}$/D',$hash)?$hash:'';
}
function telegramReverseBind(int $uid,string $hash): string {
    return atomic(function()use($uid,$hash){
        if(!row('SELECT id FROM users WHERE id=? FOR UPDATE',[$uid]))throw new UserError('Аккаунт Streops не найден.');
        $r=telegramReversePending($hash,true);
        if(!$r)throw new UserError('Ссылка устарела. Нажмите /start в Telegram и получите новую.');
        $user=telegramId($r['telegram_id']);
        if($user==='')throw new UserError('Telegram-аккаунт не найден.');
        $other=telegramAccountByUser($user);$existing=row('SELECT * FROM telegram_accounts WHERE user_id=?',[$uid]);
        if(($other&&(int)$other['user_id']!==$uid)||($existing&&$existing['bot_id']===telegramBotId()&&$existing['telegram_id']!==$user))throw new UserError('Один из аккаунтов уже привязан. Отвяжите его в личном кабинете или вернитесь к своему Telegram.');
        if($existing)sql('UPDATE telegram_accounts SET bot_id=?,telegram_id=?,username=?,display_name=?,linked_at=UTC_TIMESTAMP() WHERE user_id=?',[telegramBotId(),$user,$r['username'],$r['display_name'],$uid]);
        else sql('INSERT INTO telegram_accounts(user_id,bot_id,telegram_id,username,display_name) VALUES (?,?,?,?,?)',[$uid,telegramBotId(),$user,$r['username'],$r['display_name']]);
        sql('DELETE FROM telegram_link_requests WHERE token_hash=? AND bot_id=?',[$hash,telegramBotId()]);
        sql("DELETE FROM auth_tokens WHERE user_id=? AND purpose='telegram-link'",[$uid]);
        return $user;
    });
}
function telegramConnectPage(?array $u,string $method): never {
    header('Referrer-Policy: no-referrer');header('X-Robots-Tag: noindex');
    if($method==='GET'&&query('key')!==''){
        limit('telegram-connect-ip:'.($_SERVER['REMOTE_ADDR']??'unknown'),30,60);
        $key=query('key');
        $hash=preg_match('/^[a-f0-9]{48}$/D',$key)?hash('sha256',$key):'';
        if(!telegramReversePending($hash)){unset($_SESSION['telegram_reverse']);throw new UserError('Ссылка недействительна или устарела. Откройте бота и нажмите /start.');}
        $_SESSION['telegram_reverse']=$hash;
        go('/telegram/connect');
    }
    $hash=telegramReverseSession();$r=telegramReversePending($hash);
    if(!$r){unset($_SESSION['telegram_reverse']);infoPage('Подключение Telegram','<p>Ссылка устарела или уже использована. Запросите новую через /start в боте.</p><a class="button primary" href="https://t.me/streops_bot">Открыть бота</a>',$u);exit;}
    if(!$u){if($method!=='GET')jsonOut(['error'=>'Войдите в Streops'],401);go('/login');}
    $uid=(int)$u['id'];$own=row('SELECT * FROM channels WHERE owner_id=?',[$uid]);
    if($method==='POST'){
        verifyCsrf();
        if(post('owner')!==(string)$uid||!hash_equals($hash,post('request')))throw new UserError('Аккаунт или заявка изменились. Откройте ссылку снова.');
        if(post('decision')==='cancel'){unset($_SESSION['telegram_reverse']);go('/panel/misc?tab=telegram');}
        if(post('decision')!=='connect')throw new UserError('Выберите действие.');
        limit('telegram-confirm:'.$uid,8,600);
        $user=telegramReverseBind($uid,$hash);
        unset($_SESSION['telegram_reverse']);
        try{telegramBotMenu($user,'✅ Аккаунт Streops привязан. Нажмите «Добавить канал» в меню.');}catch(Throwable){error_log('STREOPS: Telegram account connected, menu notification unavailable');}
        infoPage('Telegram подключён','<p>Ваш Telegram-аккаунт связан со Streops. Теперь в боте можно добавить канал и управлять анонсами.</p><div class="actions"><a class="button primary" href="https://t.me/streops_bot">Вернуться в бота</a><a class="button" href="/panel/misc?tab=telegram">Настройки Streops</a></div>',$u);exit;
    }
    if($method!=='GET')jsonOut(['error'=>'Метод недоступен'],405);
    $identity=($r['username']??'')!==''?'@'.$r['username']:(($r['display_name']??'')?:'Telegram ID '.$r['telegram_id']);
    $siteName=(string)($u['name']??'Аккаунт Streops');$twitch=(string)($own['twitch_login']??'');
    $body='<p>Подтвердите, что хотите связать эти два аккаунта. Бот сможет управлять настройками анонсов вашего канала, но не получит пароль или доступ к входу на сайт.</p><div class="stack"><div class="event-row"><div><b>Streops</b><small>'.h($siteName).($twitch!==''?' · Twitch: '.h($twitch):' · Twitch не подключён').'</small></div></div><div class="event-row"><div><b>Telegram</b><small>'.h($identity).' · ID '.h($r['telegram_id']).'</small></div></div></div><form class="stack" method="post" action="/telegram/connect">'.csrf().hidden('owner',(string)$uid).hidden('request',$hash).'<button type="submit" class="button primary" name="decision" value="connect">Подключить аккаунт к боту</button><button type="submit" class="button" name="decision" value="cancel">Отмена</button></form><p><small>Если это не ваш Telegram или аккаунт Streops, не подтверждайте подключение.</small></p>';
    infoPage('Подключение Telegram',$body,$u);exit;
}
function telegramBotMenu(string $user,string $text='',?array $ch=null,array $from=[]): void {
    $ch=$ch??telegramBotCurrent($user);
    if(!$ch){telegramBotReply($user,($text!==''?$text."\n\n":'')."👋 STREOPS\nПодключите аккаунт с сайта — после Start появится личное меню.",['inline_keyboard'=>[[['text'=>'Подключить аккаунт','url'=>telegramReverseLink($user,$from)]]]]);return;}
    $active=pref($ch,'telegram');$linked=telegramLinked($ch,$active);
    $account=telegramAccount($ch);
    $identity=($account['username']??'')!==''?'@'.$account['username']:(($account['display_name']??'')?:'Telegram');
    $paused=!empty(pref($ch,'telegram-pause')['paused']);
    $status="🎛 STREOPS · Личный кабинет\n✅ Аккаунт: ".$identity."\n🎮 Twitch: ".(($ch['twitch_login']??'')?:'не подключён')."\n📢 Канал: ".($linked?($active['title']??$active['target']):'не добавлен')."\n🔔 Анонсы: ".($linked?($paused?'пауза':'включены'):'не настроены');
    $keys=$linked?[[['text'=>'➕ Изменить канал'],['text'=>'📊 Статус']],[['text'=>'🔔 Включить'],['text'=>'⏸ Пауза']],[['text'=>'👁 Предпросмотр'],['text'=>'⚙ Настройки']],[['text'=>'🗑 Отключить канал'],['text'=>'👤 Мой аккаунт']],[['text'=>'❓ Помощь']]]:[[['text'=>'➕ Добавить канал']],[['text'=>'👤 Мой аккаунт'],['text'=>'⚙ Настройки']],[['text'=>'👁 Предпросмотр'],['text'=>'❓ Помощь']]];
    telegramBotReply($user,($text!==''?$text."\n\n":'').$status,['keyboard'=>$keys,'resize_keyboard'=>true,'is_persistent'=>true,'input_field_placeholder'=>'Выберите действие']);
}
function telegramBotBeginPick(array $ch,string $user): void {
    if(empty($ch['twitch_id'])||plan($ch)==='start')throw new UserError('Для анонсов подключите Twitch и подходящий тариф на сайте.');
    $request=random_int(1,2147483647);
    atomic(function()use($ch,$user,$request){
        row('SELECT id FROM users WHERE id=? FOR UPDATE',[$ch['owner_id']]);
        row('SELECT id FROM channels WHERE id=? FOR UPDATE',[$ch['id']]);
        if(!telegramAccountMatches($ch,$user))throw new UserError('Аккаунт отвязан.');
        setPref($ch,'telegram-bot-pending',['user'=>$user,'request'=>$request,'expires'=>time()+900,'bot'=>telegramBotId(),'twitch'=>(string)$ch['twitch_id']]);
    });
    telegramBotPick($user,$request);
}
function telegramBotRights(): array {
    return ['is_anonymous'=>false,'can_manage_chat'=>true,'can_delete_messages'=>false,'can_manage_video_chats'=>false,'can_restrict_members'=>false,'can_promote_members'=>false,'can_change_info'=>false,'can_invite_users'=>false,'can_post_messages'=>true,'can_edit_messages'=>false,'can_post_stories'=>false,'can_edit_stories'=>false,'can_delete_stories'=>false];
}
function telegramBotPick(string $user,int $request): void {
    $rights=telegramBotRights();
    telegramBotReply($user,"Выберите свой Telegram-канал. Telegram предложит добавить бота с правом публикации. Новый канал заменит прежний, если он был настроен. После проверки анонсы включатся автоматически.",[
        'keyboard'=>[[['text'=>'Выбрать канал','request_chat'=>['request_id'=>$request,'chat_is_channel'=>true,'user_administrator_rights'=>$rights,'bot_administrator_rights'=>$rights,'request_title'=>true]]],[['text'=>'↩ Главное меню']]],
        'resize_keyboard'=>true,'one_time_keyboard'=>true
    ]);
}
function telegramBotStart(string $user,string $arg,array $from=[]): bool {
    if(!preg_match('/^a_([a-f0-9]{48})$/D',$arg,$m))return false;
    $hash=hash('sha256',$m[1]);
    $token=row("SELECT user_id FROM auth_tokens WHERE hash=? AND purpose='telegram-link' AND expires_at>UTC_TIMESTAMP()",[$hash]);
    if(!$token)return false;
    $ok=atomic(function()use($token,$hash,$user,$from){
        $u=row('SELECT id,auth_version FROM users WHERE id=? FOR UPDATE',[$token['user_id']]);
        $v=row("SELECT user_id,payload FROM auth_tokens WHERE hash=? AND purpose='telegram-link' AND expires_at>UTC_TIMESTAMP() FOR UPDATE",[$hash]);
        if(!$u||!$v||(string)$v['user_id']!==(string)$u['id']||$v['payload']!==telegramBotId().':'.(int)$u['auth_version'])return false;
        $existing=row('SELECT * FROM telegram_accounts WHERE user_id=?',[$u['id']]);
        $other=telegramAccountByUser($user);
        if(($other&&(string)$other['user_id']!==(string)$u['id'])||($existing&&$existing['bot_id']===telegramBotId()&&$existing['telegram_id']!==$user))throw new UserError('Telegram уже связан с другим аккаунтом. Сначала отвяжите его в личном кабинете.');
        $name=mb_substr(trim((string)($from['first_name']??'').' '.(string)($from['last_name']??'')),0,100);
        $username=(string)($from['username']??'');if(!preg_match('/^[A-Za-z0-9_]{1,32}$/D',$username))$username='';
        if($existing){
            sql('UPDATE telegram_accounts SET bot_id=?,telegram_id=?,username=?,display_name=?,linked_at=UTC_TIMESTAMP() WHERE user_id=?',[telegramBotId(),$user,$username,$name,$u['id']]);
        }else{
            // Unique (bot_id,telegram_id) prevents races between two website accounts.
            sql('INSERT INTO telegram_accounts(user_id,bot_id,telegram_id,username,display_name) VALUES (?,?,?,?,?)',[$u['id'],telegramBotId(),$user,$username,$name]);
        }
        sql("DELETE FROM auth_tokens WHERE user_id=? AND purpose='telegram-link'",[$u['id']]);
        sql('DELETE FROM telegram_link_requests WHERE bot_id=? AND telegram_id=?',[telegramBotId(),$user]);
        return true;
    });
    if($ok)telegramBotMenu($user,'✅ Аккаунт Streops привязан. Теперь можно добавить канал или управлять текущим.');
    return $ok;
}
function telegramBotCanPost(array $member,bool $ownerAllowed): bool {
    return ($ownerAllowed&&($member['status']??'')==='creator')||(($member['status']??'')==='administrator'&&($member['can_post_messages']??false)===true);
}
function telegramBotShared(string $user,array $shared): void {
    $target=(string)($shared['chat_id']??'');$request=$shared['request_id']??null;
    if(!preg_match('/^-100\d{1,16}$/D',$target)||!is_int($request))throw new UserError('Выберите канал Telegram.');
    $ch=telegramBotCurrent($user);
    $pending=$ch?pref($ch,'telegram-bot-pending'):[];
    if(!$ch||($pending['request']??null)!==$request||($pending['user']??'')!==$user||($pending['bot']??'')!==telegramBotId()||($pending['expires']??0)<time()||($pending['twitch']??'')!==(string)$ch['twitch_id']||plan($ch)==='start')throw new UserError('Выбор устарел. Нажмите «Добавить канал» ещё раз.');
    $info=telegramCall('getChat',['chat_id'=>$target]);
    if(($info['type']??'')!=='channel'||(string)($info['id']??'')!==$target)throw new UserError('Выберите именно Telegram-канал.');
    if(!telegramBotCanPost(telegramCall('getChatMember',['chat_id'=>$target,'user_id'=>telegramBotId()]),false))throw new UserError('Добавьте бота администратором с правом публикации, затем повторите выбор.');
    if(!telegramBotCanPost(telegramCall('getChatMember',['chat_id'=>$target,'user_id'=>$user]),true))throw new UserError('Для подключения нужны права администратора канала.');
    $binding=['target'=>$target,'bot'=>telegramBotId(),'twitch'=>(string)$ch['twitch_id'],'binding'=>bin2hex(random_bytes(16)),'linked'=>now(),'user'=>$user,'title'=>mb_substr((string)($info['title']??$target),0,100)];
    atomic(function()use($ch,$pending,$binding,$user){
        row('SELECT id FROM users WHERE id=? FOR UPDATE',[$ch['owner_id']]);
        if(!telegramAccountMatches($ch,$user))throw new UserError('Аккаунт отвязан.');
        $current=row('SELECT twitch_id FROM channels WHERE id=? FOR UPDATE',[$ch['id']]);
        if(($current['twitch_id']??null)!==$ch['twitch_id']||pref($ch,'telegram-bot-pending')!==$pending||$pending['expires']<time()||!telegramLinked($ch,$binding)||plan($ch)==='start')throw new UserError('Подключение устарело.');
        setPref($ch,'telegram',$binding);setPref($ch,'telegram-pause',['paused'=>false]);setPref($ch,'telegram-bot-pending',[]);setPref($ch,'telegram-challenge',[]);
    });
    telegramBotMenu($user,"✅ Канал «".$binding['title']."» подключён! Анонсы включены. Название, категория и ссылка Twitch подставляются автоматически. Настройки уже заполнены.");
}
function telegramBotCurrent(string $user): ?array {
    $a=telegramAccountByUser($user);
    if(!$a)return null;
    return row('SELECT * FROM channels WHERE owner_id=?',[$a['user_id']]);
}
function telegramBotSetPaused(array $ch,string $user,bool $pause): void {
    $active=pref($ch,'telegram');
    if(!telegramLinked($ch,$active)||plan($ch)==='start')throw new UserError('Сначала добавьте Telegram-канал.');
    if(!$pause&&(!telegramBotCanPost(telegramCall('getChatMember',['chat_id'=>$active['target'],'user_id'=>$user]),true)||!telegramBotCanPost(telegramCall('getChatMember',['chat_id'=>$active['target'],'user_id'=>telegramBotId()]),false)))throw new UserError('Проверьте права публикации в канале.');
    atomic(function()use($ch,$active,$pause,$user){
        row('SELECT id FROM users WHERE id=? FOR UPDATE',[$ch['owner_id']]);
        row('SELECT id FROM channels WHERE id=? FOR UPDATE',[$ch['id']]);
        if(!telegramAccountMatches($ch,$user)||pref($ch,'telegram')!==$active)throw new UserError('Подключение изменилось.');
        setPref($ch,'telegram-pause',['paused'=>$pause]);
    });
}
function telegramBotUpdate(array $update): void {
    $m=$update['message']??[];
    if(!is_array($m)||($m['chat']['type']??'')!=='private'||!empty($m['from']['is_bot']))return;
    $user=telegramId($m['from']['id']??null);
    if($user===''||telegramId($m['chat']['id']??null)!==$user)return;
    try{limit('telegram-user:'.$user,30,60);}
    catch(RequestThrottled){
        // Keep abuse limits, but don't leave a legitimate user waiting in silence.
        try{limit('telegram-user-feedback:'.$user,1,15);telegramBotReply($user,'Слишком много команд подряд. Подождите немного и повторите.');}catch(RequestThrottled){}
        return;
    }
    try{
        if(is_array($m['chat_shared']??null)){telegramBotShared($user,$m['chat_shared']);return;}
        $text=trim((string)($m['text']??''));
        if(preg_match('/^\/start\s+(\S+)$/D',$text,$match)){
            if(telegramBotStart($user,$match[1],$m['from']))return;
            telegramBotMenu($user,'Ссылка недействительна или уже использована.',null,$m['from']);return;
        }
        $ch=telegramBotCurrent($user);
        if(!$ch){telegramBotMenu($user,'',null,$m['from']);return;}
        if(in_array($text,['/add','➕ Добавить канал','➕ Изменить канал','Добавить канал'],true)){telegramBotBeginPick($ch,$user);return;}
        if(in_array($text,['/enable','Включить','🔔 Включить','/pause','Пауза','⏸ Пауза'],true)){
            $pause=in_array($text,['/pause','Пауза','⏸ Пауза'],true);telegramBotSetPaused($ch,$user,$pause);
            telegramBotMenu($user,$pause?'⏸ Анонсы приостановлены.':'✅ Анонсы включены.',$ch);return;
        }
        if(in_array($text,['/preview','Предпросмотр','👁 Предпросмотр'],true)){
            if(empty($ch['twitch_login']))throw new UserError('Сначала подключите Twitch на сайте.');
            $stream=data($ch['stream_json']??null)+['title'=>'Пример названия трансляции','game_name'=>'Общение'];
            $payload=telegramPayload($ch,$stream,pref($ch,'telegram-draft'),$user,false);$payload['chat_id']=$user;
            telegramBotSend(isset($payload['photo'])?'sendPhoto':'sendMessage',$payload);return;
        }
        if(in_array($text,['/settings','Настройки','⚙ Настройки'],true)){telegramBotReply($user,'Редактируйте текст, картинку, кнопку и премиум-эмодзи в личном кабинете.',['inline_keyboard'=>[[['text'=>'Открыть настройки','url'=>appUrl().'/panel/misc?tab=telegram']]]]);return;}
        if(in_array($text,['/account','👤 Мой аккаунт'],true)){telegramBotReply($user,'✅ Telegram связан с вашим аккаунтом Streops. Управление доступом и отключение Telegram-аккаунта — в личном кабинете.',['inline_keyboard'=>[[['text'=>'Личный кабинет','url'=>appUrl().'/panel/misc?tab=telegram']]]]);return;}
        if($text==='🗑 Отключить канал'){
            telegramBotReply($user,'Отключить автоматические анонсы? Ваш Telegram-аккаунт останется привязанным.',['keyboard'=>[[['text'=>'Подтвердить отключение канала']],[['text'=>'↩ Главное меню']]],'resize_keyboard'=>true,'one_time_keyboard'=>true]);return;
        }
        if($text==='Подтвердить отключение канала'){
            atomic(function()use($ch,$user){
                row('SELECT id FROM users WHERE id=? FOR UPDATE',[$ch['owner_id']]);row('SELECT id FROM channels WHERE id=? FOR UPDATE',[$ch['id']]);
                if(!telegramAccountMatches($ch,$user))throw new UserError('Аккаунт отвязан.');
                setPref($ch,'telegram',[]);setPref($ch,'telegram-pause',['paused'=>true]);setPref($ch,'telegram-bot-pending',[]);setPref($ch,'telegram-challenge',[]);
            });
            telegramBotMenu($user,'Канал отключён. Аккаунт остаётся связанным.',$ch);return;
        }
        if(in_array($text,['/help','Помощь','❓ Помощь'],true)){telegramBotMenu($user,"Добавить канал — выберите канал, где у вас есть права публикации.\nПредпросмотр — пример только в личном чате.\nНастройки — текст, кнопка и картинка на сайте.\nАккаунт и канал отключаются отдельно.",$ch);return;}
        if($text==='↩ Главное меню'){
            atomic(function()use($ch,$user){row('SELECT id FROM users WHERE id=? FOR UPDATE',[$ch['owner_id']]);row('SELECT id FROM channels WHERE id=? FOR UPDATE',[$ch['id']]);if(telegramAccountMatches($ch,$user))setPref($ch,'telegram-bot-pending',[]);});
        }
        telegramBotMenu($user,'',$ch);
    }catch(UserError $e){telegramBotMenu($user,$e->getMessage(),null,$m['from']);}
}
// Shared delivery deduplication for webhook and long polling.
function telegramClaimUpdate(array $update): bool {
    $id=$update['update_id']??null;
    if(!is_int($id)||$id<0)return false;
    $bucket=hash('sha256','telegram-update:'.telegramBotId().':'.$id);
    return (bool)sql('INSERT IGNORE INTO rate_limits VALUES (?,1,?)',[$bucket,future(86400)])->rowCount();
}
function telegramWebhook(): never {
    $secret=telegramWebhookSecret();
    if($secret===''||!hash_equals($secret,(string)($_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN']??'')))jsonOut(['ok'=>false],403);
    $raw=file_get_contents('php://input',false,null,0,131073);
    if(!is_string($raw)||strlen($raw)>131072)jsonOut(['ok'=>false],413);
    $update=data($raw);$id=$update['update_id']??null;
    if(!is_int($id)||$id<0)jsonOut(['ok'=>false],400);
    if(!telegramClaimUpdate($update))jsonOut(['ok'=>true]);
    $started=microtime(true);$reply=['ok'=>true];
    try{$reply=telegramBotResponse($update);}catch(Throwable){error_log('STREOPS: Telegram bot update failed');}
    $ms=(int)round((microtime(true)-$started)*1000);
    $sentAt=$update['message']['date']??null;
    $lag=is_int($sentAt)?max(0,time()-$sentAt):0;
    // Log only latency, no message text, token, or personal identifiers.
    if($ms>1000||$lag>5)error_log('STREOPS: Telegram latency processing_ms='.$ms.' delivery_lag_s='.$lag);
    jsonOut($reply);
}
