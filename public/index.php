<?php
declare(strict_types=1);
require '/var/www/u3661097/data/.streops-releases/release.NioGXeQI/php/app/bootstrap.php';
require ROOT.'/app/control_v1.php';
require ROOT.'/app/auth_v1.php';
require ROOT.'/app/twitch.php';
require ROOT.'/app/twitch_login_v1.php';
require ROOT.'/app/panel.php';
require ROOT.'/app/access.php';
require ROOT.'/app/emotes.php';
require ROOT.'/app/rules.php';
require ROOT.'/app/jobs.php';
require ROOT.'/app/telegram_bot.php';
require ROOT.'/app/views_v1.php';
require ROOT.'/app/orbit_error.php';
require ROOT.'/app/screens.php';

header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header('X-Frame-Options: SAMEORIGIN');
header("Content-Security-Policy: default-src 'self'; script-src 'self' https://www.youtube.com https://s.ytimg.com; object-src 'none'; base-uri 'none'; frame-ancestors 'self'; connect-src 'self' https://chat.eblo.id; img-src 'self' https://i.ytimg.com https://*.jamendo.com https://*.dzcdn.net https://*.deezer.com https://creatornode.audius.co https://*.mzstatic.com https://cdn.betterttv.net https://cdn.frankerfacez.com https://chat.eblo.id https://ws.chat.eblo.id https://static-cdn.jtvnw.net https://cdn.7tv.app; media-src 'self' https: blob:; frame-src https://www.youtube-nocookie.com https://www.youtube.com 'self'; form-action 'self' https://id.twitch.tv https://www.donationalerts.com");
header('Cache-Control: no-store');
header('Content-Type: text/html; charset=utf-8');
if (str_starts_with(appUrl(),'https://')) header('Strict-Transport-Security: max-age=31536000');

$path=rtrim(parse_url($_SERVER['REQUEST_URI']??'/',PHP_URL_PATH)?:'/','/')?:'/';
if ($path==='/panel/music') header('Referrer-Policy: strict-origin');
$method=$_SERVER['REQUEST_METHOD']??'GET';
$auth=['/login','/register','/forgot','/resend','/verify','/reset','/email-confirm','/two-factor'];
try {
    if (!in_array($method,['GET','HEAD','POST'],true)) {
        header('Allow: GET, HEAD, POST');
        jsonOut(['error'=>'Метод недоступен.'],405);
    }
    if ($method==='POST' && (int)($_SERVER['CONTENT_LENGTH']??0)>26*1024*1024)
        jsonOut(['error'=>'Размер запроса превышает лимит.'],413);
    $pageRequest=$method==='GET' && str_contains($_SERVER['HTTP_ACCEPT']??'','text/html') && !str_starts_with($path,'/api/') && !str_starts_with($path,'/webhooks/') && !str_starts_with($path,'/widget/');
    $opsState=opsRead();
    if(!in_array($path,['/webhooks/twitch','/webhooks/telegram'],true)||$method!=='POST'){
        $sessionRoot=ROOT.'/var/php-sessions';
        if(!is_dir($sessionRoot)&&!@mkdir($sessionRoot,0700)&&!is_dir($sessionRoot))throw new RuntimeException('Session directory unavailable');
        if(is_link($sessionRoot)||!is_writable($sessionRoot))throw new RuntimeException('Session storage unavailable');
        session_save_path($sessionRoot);
        startSession();
        $u=user();
        $opsIsOwner=opsOwner($u);
        if($path==='/admin'){
            if(!$u && $method==='GET'){
                limit('ops-start:'.($_SERVER['REMOTE_ADDR']??'unknown'),15,300);
                twitchLoginStart(true);
            }
            if(!$opsIsOwner && $pageRequest) orbitError(403,'Доступ ограничен','Управлять сайтом может только владелец. Вернитесь в свой кабинет.','/panel','В кабинет');
            if(!$opsIsOwner)jsonOut(['error'=>'Доступ только для владельца.'],403);
            if($method==='POST')opsUpdate();
            opsPage($opsState,$u);
        }
        if($opsState['mode']==='closed' && !$opsIsOwner && !opsMaintenancePass($path,$method,$u))opsBlock($opsState,$u);
    }
    if ($path==='/telegram/connect') telegramConnectPage($u??null,$method);
    if ($method==='GET' && preg_match('~^/emote-image/(seven|twitch)/([a-zA-Z0-9_-]{1,100})/([a-f0-9]{24})$~D',$path,$image)) serveEmoteImage($image[1],$image[2],$image[3]);
    if ($path==='/api/highlights') highlightsApi($method);
    if ($path==='/webhooks/twitch' && $method==='POST') twitchWebhook();
    if ($path==='/webhooks/telegram' && $method==='POST') telegramWebhook();
    if (preg_match('~^/widget/([a-f0-9]{64})$~D',$path,$matches) && in_array($method,['GET','POST'],true)) widgetResponse(hash('sha256',$matches[1]));
    if ($path==='/login/twitch') limit('oauth-start:'.($_SERVER['REMOTE_ADDR']??'unknown'),30,300);

    if ($path==='/' || $path==='/studio-preview') {
        $studio=file_get_contents(ROOT.'/var/'.($path==='/studio-preview'?'studio-next.html':'stream-studio-v2.html'));
        if (!$studio) {landing($u);exit;}
        $nonce=base64_encode(random_bytes(24));
        header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; font-src 'self' data:; script-src 'nonce-$nonce'; style-src 'self' 'nonce-$nonce'; style-src-attr 'unsafe-inline'; object-src 'none'; frame-ancestors 'none'; base-uri 'none'; form-action 'self'");
        echo strtr($studio,[
            '@@TOKEN@@'=>$nonce, '@@NOTICE@@'=>opsBanner(),
            '@@TWITCH@@'=>$u?'/panel':'/login/twitch',
            '@@AUTH@@'=>$u?'Мой кабинет':'Подключить Twitch'
        ]);
        exit;
    }
    if ($path==='/plans') {
        $body='<p>Предварительные цены. Покупка тарифа откроется после подключения оплаты.</p><div class="stack">';
        foreach (PLANS as [$title,$price,$desc,$features]) $body.='<div class="event-row"><div><b>'.h($title).'</b><small>'.h($desc).'</small></div><b>'.h($price).' ₽ / месяц</b></div>';
        infoPage('Тарифы',$body.'</div>',$u); exit;
    }
    if ($path==='/docs') {
        infoPage('Документация',helpIndex(),$u); exit;
    }
    if (str_starts_with($path,'/docs/') && isset(DOCS[substr($path,6)])) {
        $key=substr($path,6);
        infoPage(DOCS[$key][0],helpGuide($key,(bool)$u),$u); exit;
    }
    if (str_starts_with($path,'/legal/') && isset(LEGAL[substr($path,7)])) {
        header('X-Robots-Tag: noindex');
        infoPage(LEGAL[substr($path,7)],'<p>Документ ожидает утверждения владельцем STREOPS.</p>',$u); exit;
    }
    if ($path==='/login/twitch' || ($path==='/oauth/twitch/callback' && isset($_SESSION['twitch_login_state']))) {
        header('Referrer-Policy: no-referrer'); header('X-Robots-Tag: noindex');
        if ($u) { unset($_SESSION['twitch_login_state']); go('/panel'); }
        if ($path==='/login/twitch' && in_array($method,['GET','POST'],true)) {
            if ($method==='POST') verifyCsrf();
            twitchLoginStart();
        }
        if ($path==='/oauth/twitch/callback' && $method==='GET') twitchLoginFinish();
        go('/login');
    }
    if (in_array($path,$auth,true)) {
        header('Referrer-Policy: strict-origin');header('X-Robots-Tag: noindex');
        if($u && $path!=='/email-confirm')go('/panel');
        if($method==='POST'){
            verifyCsrf();
            if($path==='/two-factor')twoFactorPost();
            emailPost($path);
        }
        if(!in_array($path,['/login','/two-factor'],true))accountView($path);
        if ($path==='/two-factor' && empty($_SESSION['pending'])) go('/login');
        authView($path); exit;
    }
    if($path==='/oauth/donationalerts/callback' && $method==='GET'){
        if(!$u)go('/login');
        header('Referrer-Policy: no-referrer');
        daFinish(selectedChannel($u));
    }
    if (str_starts_with($path,'/panel') || $path==='/oauth/twitch/callback' || $path==='/api/live') {
        header('X-Robots-Tag: noindex');
        if (!$u && $path==='/api/live') jsonOut(['error'=>'Войдите снова.'],401);
        if (!$u) go('/login');
        $ch=selectedChannel($u);
        if ($path==='/panel/action' && $method==='POST') verifyCsrf();
        if(realEmail($u) && empty($ch['twitch_id']) && allowed($ch,'owner') && !row('SELECT user_id FROM twitch_accounts WHERE user_id=?',[$u['id']])){
            if($path==='/api/live')jsonOut(['error'=>'Подключите Twitch'],403);
            if($path!=='/oauth/twitch/callback' && !($path==='/panel/action' && $method==='POST' && in_array(post('action'),['logout','twitch-connect'],true)))firstChannel($u,$ch);
        }
        panelAccess($ch,$path,$method);
        if($path==='/panel/highlights/download' && $method==='GET')highlightsDownload($ch);
        if ($path==='/oauth/twitch/callback' && $method==='GET') twitchFinish($u,$ch);
        if ($path==='/panel/action' && $method==='POST') panelPost($u,$ch);
        if ($path==='/panel/viewer' && $method==='GET' && query('fragment')==='1') jsonOut(['html'=>viewerScreen($u,$ch,true)]);
        if ($path==='/api/live' && $method==='GET') {
            session_write_close();
            $mode=query('mode');
            if (!in_array($mode,['','music','stream','notices','mod'],true)) jsonOut(['error'=>'Неизвестный раздел.'],400);
            limit('live:'.$u['id'],180,60);
            $result=['unread'=>(int)row('SELECT COUNT(*) c FROM notices WHERE user_id=? AND seen IS NULL',[$u['id']])['c']];
            if ($mode==='stream') {
                try { repairChatSubscription($ch); }
                catch (Throwable $e) { error_log('STREOPS: chat subscription check failed'); }
                $after=max(0,(int)query('after')); $entries=visibleChat($ch,$after);
                if (!$after) $entries=array_reverse($entries);
                $catalog=emoteCatalog($ch);
                $emotes=$catalog['channel']+$catalog['global'];
                $signature=hash('sha256',j($catalog));
                $result['catalog']=$signature;
                $result['delivery']=chatDeliveryStatus($ch);
                if ($ch['twitch_id'] && allowed($ch,'chat') && query('catalog')!==$signature) $result['picker']=emotePicker($catalog);
                $result['chat']=implode('',array_map(static fn($entry)=>chatLine($entry,$u,false,$emotes),$entries));
                $result['cursor']=$entries?max(array_column($entries,'id')):$after;
                $result['deleted']=array_column(eventList($ch,0,'channel.chat.message_delete',0,100),'provider_id');
                $home=homeMusic($ch);
                $result['homeVersion']=hash('sha256',$home);
                if ($result['homeVersion']!==query('homeVersion')) $result['homeMusic']=$home;
                $result['stream']=streamInner($ch); $result['activity']=recentActivity($u,$ch,query('activity'));
            }
            if ($mode==='mod') $result['moderation']=moderationInner($u,$ch);
            if ($mode==='music') {
                $html=musicContent($ch);
                $stamp=hash('sha256',$html);
                $result['musicVersion']=$stamp;
                if (!hash_equals($stamp,query('musicVersion'))) $result['music']=$html;
            }
            if ($mode==='notices') {
                if (!query('before')) $result['notices']=notificationContent($u,0);
                $result['seen']=array_map('intval',array_column(sql('SELECT id FROM notices WHERE user_id=? AND seen IS NOT NULL ORDER BY id DESC LIMIT 100',[$u['id']])->fetchAll(),'id'));
            }
            jsonOut($result);
        }
        panelView($u,$ch,$path); exit;
    }
    if(str_starts_with($path,'/api/')) jsonOut(['error'=>'Адрес не найден.'],404);
    missingPage((bool)$u);
} catch (RequestThrottled $e) {
    header('Retry-After: 60');
    if(!empty($pageRequest)) orbitError(429,'Слишком много запросов','Подождите немного перед следующей попыткой.','/','На главную');
    jsonOut(['error'=>$e->getMessage()],429);
} catch (UserError $e) {
    if ($path==='/panel/action' && post('musicAjax')==='1') jsonOut(['error'=>$e->getMessage()],422);
    if ($path==='/panel/action' && post('quick')==='1') jsonOut(['error'=>$e->getMessage()],422);
    if ($path==='/panel/viewer' && query('fragment')==='1') jsonOut(['error'=>$e->getMessage()],422);
    http_response_code(422);
    if(in_array($path,$auth,true) && !in_array($path,['/login','/two-factor'],true))accountView($path,$e->getMessage());
    if ($path==='/two-factor') authView($path,$e->getMessage());
    elseif (in_array($path,['/login','/login/twitch'],true) || ($path==='/oauth/twitch/callback' && !$u)) authView('/login',$e->getMessage());
    elseif (isset($u,$ch)) shell($u,$path,'Операция недоступна',paneTitle('Операция недоступна',$e->getMessage()).'<a class="button" href="/panel">В кабинет</a>');
    else infoPage('Операция недоступна','<p>'.h($e->getMessage()).'</p>',null);
} catch (Throwable $e) {
    error_log('STREOPS exception: '.get_class($e).' '.basename($e->getFile()).':'.$e->getLine());
    http_response_code(503);
    if ($path==='/api/live' || in_array($path,['/webhooks/twitch','/webhooks/telegram'],true)) jsonOut(['error'=>'Сервис временно недоступен.'],503);
    if(str_starts_with($path,'/api/') || post('musicAjax')==='1' || post('quick')==='1') jsonOut(['error'=>'Сервис временно недоступен.'],503);
    header('Retry-After: 60');
    orbitError(503,'Сервис временно недоступен','Попробуйте вернуться через минуту. Если вы отправляли форму, проверьте изменения перед повторной отправкой.','/','На главную');
}
