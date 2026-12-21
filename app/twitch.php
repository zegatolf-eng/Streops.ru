<?php
declare(strict_types=1);

const TW_EVENTS=[
    'channel.chat.message'=>'1','stream.online'=>'1','stream.offline'=>'1','channel.follow'=>'2',
    'channel.channel_points_custom_reward_redemption.add'=>'1','channel.subscribe'=>'1','channel.subscription.message'=>'1','channel.ban'=>'1',
    'automod.message.hold'=>'2','automod.message.update'=>'2','channel.chat.message_delete'=>'1',
];
const TW_SCOPES=[
    'user:read:chat','user:write:chat','user:bot','channel:bot','moderator:read:followers',
    'channel:read:subscriptions','channel:read:redemptions','channel:moderate','moderator:manage:banned_users',
    'moderator:manage:automod','moderator:manage:chat_messages','moderator:manage:warnings',
    'channel:manage:vips','channel:manage:moderators',
];
function twitchReady(): bool {
    return cfg('TWITCH_CLIENT_ID')!=='' && cfg('TWITCH_CLIENT_SECRET')!=='' &&
        strlen(cfg('TWITCH_EVENTSUB_SECRET'))>=10 && strlen(cfg('TWITCH_EVENTSUB_SECRET'))<=100 &&
        str_starts_with(appUrl(),'https://');
}
function twitchCallback(): string { return appUrl().'/oauth/twitch/callback'; }
function twitchHttp(string $url,string $method,array $headers=[],?string $payload=null): array {
    $req=curl_init($url);
    curl_setopt_array($req,[CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>3,
        CURLOPT_TIMEOUT=>($url==='https://octavapi.shop/v1/chat/completions'?18:7),CURLOPT_HTTPHEADER=>$headers,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS]);
    if ($payload!==null) curl_setopt($req,CURLOPT_POSTFIELDS,$payload);
    $body=curl_exec($req); $status=curl_getinfo($req,CURLINFO_RESPONSE_CODE);
    if ($body===false) throw new UserError('Twitch временно недоступен.');
    return [$status,data($body)];
}
function twitchToken(array $params): array {
    [$status,$body]=twitchHttp('https://id.twitch.tv/oauth2/token','POST',['Content-Type: application/x-www-form-urlencoded'],http_build_query($params+[
        'client_id'=>cfg('TWITCH_CLIENT_ID'),'client_secret'=>cfg('TWITCH_CLIENT_SECRET'),
    ]));
    if ($status!==200 || empty($body['access_token'])) throw new UserError('Twitch не выдал токен. Проверьте настройки или повторите авторизацию.');
    $body['expires_at']=time()+(int)($body['expires_in']??0);
    return $body;
}
function appToken(): string {
    static $token;
    return $token??=twitchToken(['grant_type'=>'client_credentials'])['access_token'];
}
function helix(string $resource,string $token,string $method='GET',array $query=[],?array $body=null): array {
    return twitchHttp('https://api.twitch.tv/helix/'.$resource.($query?'?'.http_build_query($query):''),$method,
        ['Client-Id: '.cfg('TWITCH_CLIENT_ID'),'Authorization: Bearer '.$token,'Content-Type: application/json'],$body===null?null:j($body));
}
function userToken(array $channel,bool $force=false): string {
    return atomic(function() use($channel,$force) {
        $locked=row('SELECT credentials FROM channels WHERE id=? FOR UPDATE',[$channel['id']]);
        if (!$locked || !$locked['credentials']) throw new UserError('Подключите Twitch в настройках.');
        $credentials=data(unseal($locked['credentials']));
        if ($force || (int)$credentials['expires_at']<time()+90) {
            $credentials=twitchToken(['grant_type'=>'refresh_token','refresh_token'=>$credentials['refresh_token']])+['refresh_token'=>$credentials['refresh_token']];
            sql('UPDATE channels SET credentials=? WHERE id=?',[seal(j($credentials)),$channel['id']]);
        }
        return $credentials['access_token'];
    });
}
function actHelix(array $channel,string $resource,string $method,array $query=[],?array $body=null): array {
    [$status,$result]=helix($resource,userToken($channel),$method,$query,$body);
    if ($status===401) [$status,$result]=helix($resource,userToken($channel,true),$method,$query,$body);
    if ($status===403) throw new UserError('Twitch отказал в доступе. Повторите авторизацию и проверьте разрешения канала.');
    if ($status<200 || $status>=300) throw new UserError('Операция Twitch не выполнена (HTTP '.$status.').');
    return $result;
}
function twitchConnect(array $owner): never {
    if (!twitchReady()) throw new UserError('Сначала заполните параметры Twitch и HTTPS в конфигурации сервера.');
    $_SESSION['twitch_state']=[token(),time()+600,(int)$owner['id'],(int)$owner['auth_version']];
    go('https://id.twitch.tv/oauth2/authorize?'.http_build_query([
        'client_id'=>cfg('TWITCH_CLIENT_ID'),'redirect_uri'=>twitchCallback(),'response_type'=>'code',
        'scope'=>implode(' ',TW_SCOPES),'state'=>$_SESSION['twitch_state'][0],'force_verify'=>'true',
    ]));
}
function twitchFinish(array $owner,array $channel): never {
    [$state,$expiry,$uid,$version]=array_pad($_SESSION['twitch_state']??[],4,null);
    if (!is_string($state) || $state==='' || !hash_equals($state,query('state'))) {
        throw new UserError('Ссылка подключения устарела. Продолжите в последней открытой вкладке Twitch.');
    }
    unset($_SESSION['twitch_state']);
    if ($uid!==(int)$owner['id'] || $uid!==(int)$channel['owner_id'] || $version!==(int)$owner['auth_version'] ||
        $expiry<=time() || query('code')==='') {
        throw new UserError('Авторизация Twitch прервана или истекла.');
    }
    $credentials=twitchToken(['grant_type'=>'authorization_code','code'=>query('code'),'redirect_uri'=>twitchCallback()]);
    [$status,$result]=helix('users',$credentials['access_token']);
    $identity=$result['data'][0]??[];
    if ($status!==200 || !is_string($identity['id']??null) || !preg_match('/^\d{1,32}$/D',$identity['id']) ||
        !is_string($identity['login']??null) || !preg_match('/^[a-zA-Z0-9_]{1,40}$/D',$identity['login'])) {
        throw new UserError('Не удалось получить данные канала.');
    }
    $loginOwner=row('SELECT user_id FROM twitch_accounts WHERE twitch_id=?',[$identity['id']]);
    $loginIdentity=row('SELECT twitch_id FROM twitch_accounts WHERE user_id=?',[$uid]);
    if (($loginOwner && (int)$loginOwner['user_id']!==$uid) || ($loginIdentity && $loginIdentity['twitch_id']!==$identity['id'])) {
        throw new UserError('Подключите тот же Twitch-аккаунт, с которым выполнен вход.');
    }
    if ($channel['twitch_id'] && $channel['twitch_id']!==$identity['id']) throw new UserError('Для смены канала сначала отключите текущий Twitch.');
    try {
        atomic(function() use($channel,$identity,$credentials,$uid,$version) {
            // A disconnect or session revocation can finish during the Twitch HTTP calls.
            $locked=row('SELECT c.twitch_id,u.auth_version FROM channels c JOIN users u ON u.id=c.owner_id JOIN sessions s ON s.user_id=u.id WHERE c.id=? AND c.owner_id=? AND s.id=? FOR UPDATE',
                [$channel['id'],$uid,$_SESSION['sid']]);
            if (!$locked || (int)$locked['auth_version']!==$version || $locked['twitch_id']!==$channel['twitch_id']) {
                throw new UserError('Подключение изменилось. Обновите страницу и повторите действие.');
            }
            $identityLink=row('SELECT twitch_id FROM twitch_accounts WHERE user_id=? FOR UPDATE',[$uid]);
            if(!$identityLink){
                sql('INSERT INTO twitch_accounts(twitch_id,user_id,login) VALUES(?,?,?)',[$identity['id'],$uid,$identity['login']]);
                sql("UPDATE users SET name=? WHERE id=? AND name='Стример'",[$identity['login'],$uid]);
            }elseif($identityLink['twitch_id']!==$identity['id'])throw new UserError('Подключите свой канал Twitch.');
            sql('UPDATE channels SET twitch_id=?,twitch_login=?,credentials=?,stream_checked=NULL WHERE id=?',[
                $identity['id'],$identity['login'],seal(j($credentials)),$channel['id'],
            ]);
            notice($uid,'Twitch подключён','Доставка чата и событий запускается планировщиком.');
        });
    } catch(PDOException $e) {
        if ($e->getCode()==='23000') throw new UserError('Этот канал уже подключён к другому аккаунту STREOPS.');
        throw $e;
    }
    flash('Канал Twitch подключён. Планировщик настроит подписки.');
    go('/panel/settings?tab=integrations');
}
function eventCondition(string $kind,string $id): array {
    return match ($kind) {
        'channel.chat.message','channel.chat.message_delete'=>['broadcaster_user_id'=>$id,'user_id'=>$id],
        'channel.follow','automod.message.hold','automod.message.update'=>['broadcaster_user_id'=>$id,'moderator_user_id'=>$id],
        default=>['broadcaster_user_id'=>$id],
    };
}
function remoteSubscription(array $ch,string $kind,float $deadline): ?array {
    $query=['user_id'=>$ch['twitch_id']];
    do {
        [$status,$body]=helix('eventsub/subscriptions',appToken(),'GET',$query);
        if ($status!==200 || !isset($body['data'])) throw new RuntimeException('EventSub lookup failed');
        foreach ($body['data'] as $sub) {
            if ($sub['type']===$kind && $sub['condition']==eventCondition($kind,$ch['twitch_id']) &&
                ($sub['transport']['callback']??'')===appUrl().'/webhooks/twitch' &&
                in_array($sub['status'],['enabled','webhook_callback_verification_pending'],true)) return $sub;
        }
        $query['after']=$body['pagination']['cursor']??'';
        if ($query['after'] && microtime(true)>$deadline-7) throw new RuntimeException('EventSub lookup incomplete');
    } while ($query['after']);
    return null;
}
function repairChatSubscription(array $ch): void {
    if (!$ch['twitch_id'] || !twitchReady()) return;
    $kind='channel.chat.message';
    $local=row("SELECT * FROM subscriptions WHERE channel_id=? AND kind=? ORDER BY (status='enabled') DESC,updated_at DESC LIMIT 1",[$ch['id'],$kind]);
    if ($local && $local['status']==='enabled' && strtotime($local['updated_at'])>time()-900) return;
    $key='chat-repair-'.$ch['id'];
    $claimed=atomic(function() use($key) {
        sql('INSERT IGNORE INTO rate_limits VALUES (?,0,UTC_TIMESTAMP())',[$key]);
        return sql('UPDATE rate_limits SET expires_at=? WHERE bucket=? AND expires_at<=UTC_TIMESTAMP()',[future(90),$key])->rowCount();
    });
    if (!$claimed) return;
    if ($local && $local['status']==='enabled') {
        $sub=remoteSubscription($ch,$kind,microtime(true)+15);
        if (!$sub || $sub['id']!==$local['subscription_id']) saveSubscription($local['subscription_id'],$ch['id'],$kind,'missing');
        if ($sub && $sub['status']==='enabled') {
            saveSubscription($sub['id'],$ch['id'],$kind,'enabled');
            return;
        }
    }
    subscribe($ch,microtime(true)+30,[$kind=>'1']);
}
function subscribe(array $channel,float $deadline,array $events=TW_EVENTS): void {
    if (!$channel['twitch_id'] || !twitchReady()) return;
    $counts=sql("SELECT kind,status FROM subscriptions WHERE channel_id=? AND (status='enabled' OR (status='webhook_callback_verification_pending' AND updated_at>?))",[$channel['id'],future(-900)])->fetchAll(PDO::FETCH_KEY_PAIR);
    foreach ($events as $kind=>$version) {
        if (microtime(true)>$deadline-15) break;
        if (isset($counts[$kind])) continue;
        [$status,$body]=helix('eventsub/subscriptions',appToken(),'POST',[],[
            'type'=>$kind,'version'=>$version,'condition'=>eventCondition($kind,$channel['twitch_id']),
            'transport'=>['method'=>'webhook','callback'=>appUrl().'/webhooks/twitch','secret'=>cfg('TWITCH_EVENTSUB_SECRET')],
        ]);
        if ($status===409) {
            $sub=remoteSubscription($channel,$kind,$deadline);
            if ($sub) {
                if ($sub['status']==='webhook_callback_verification_pending' && strtotime($sub['created_at'])<time()-900) {
                    helix('eventsub/subscriptions',appToken(),'DELETE',['id'=>$sub['id']]);
                } else {
                    saveSubscription($sub['id'],$channel['id'],$kind,$sub['status']);
                }
            }
        }
        if ($status===202 && !empty($body['data'][0]['id'])) {
            $sub=$body['data'][0];
            sql("INSERT INTO subscriptions VALUES (?,?,?,?,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE updated_at=UTC_TIMESTAMP()",[$sub['id'],$channel['id'],$kind,$sub['status']]);
        }
    }
}
function saveSubscription(string $id,int|string $channel,string $kind,string $status): void {
    sql('INSERT INTO subscriptions VALUES (?,?,?,?,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE status=VALUES(status),updated_at=UTC_TIMESTAMP()',[$id,$channel,$kind,$status]);
}
function twitchDisconnect(array $channel): void {
    unset($_SESSION['twitch_state']);
    if (!$channel['credentials']) return;
    foreach (sql('SELECT subscription_id FROM subscriptions WHERE channel_id=?',[$channel['id']])->fetchAll() as $sub) {
        [$status]=helix('eventsub/subscriptions',appToken(),'DELETE',['id'=>$sub['subscription_id']]);
        if (!in_array($status,[204,404],true)) throw new UserError('Twitch не удалил подписку. Повторите отключение позже.');
        sql('DELETE FROM subscriptions WHERE subscription_id=? AND channel_id=?',[$sub['subscription_id'],$channel['id']]);
    }
    [$status]=twitchHttp('https://id.twitch.tv/oauth2/revoke','POST',['Content-Type: application/x-www-form-urlencoded'],
        http_build_query(['client_id'=>cfg('TWITCH_CLIENT_ID'),'token'=>userToken($channel)]));
    if (!in_array($status,[200,400],true)) throw new UserError('Twitch не подтвердил отзыв доступа.');
    atomic(function() use($channel) {
        // Keep historical identities separated when the account later connects another broadcaster.
        row('SELECT id FROM channels WHERE id=? FOR UPDATE',[$channel['id']]);
        sql('UPDATE users SET auth_version=auth_version+1 WHERE id=?',[$channel['owner_id']]);
        foreach (['events','webhooks','subscriptions','widgets','provider_jobs'] as $table) sql("DELETE FROM $table WHERE channel_id=?",[$channel['id']]);
        sql("DELETE FROM preferences WHERE channel_id=? AND name='emotes'",[$channel['id']]);
        sql('UPDATE channels SET twitch_id=NULL,twitch_login=NULL,credentials=NULL,stream_json=NULL,stream_checked=NULL WHERE id=?',[$channel['id']]);
    });
}
function twitchWebhook(): never {
    if (!twitchReady()) jsonOut(['error'=>'Service unavailable'],503);
    $input=file_get_contents('php://input',false,null,0,262145);
    $id=$_SERVER['HTTP_TWITCH_EVENTSUB_MESSAGE_ID']??'';
    $date=$_SERVER['HTTP_TWITCH_EVENTSUB_MESSAGE_TIMESTAMP']??'';
    $signature=$_SERVER['HTTP_TWITCH_EVENTSUB_MESSAGE_SIGNATURE']??'';
    $stamp=strtotime($date);
    $expected='sha256='.hash_hmac('sha256',$id.$date.$input,cfg('TWITCH_EVENTSUB_SECRET'));
    if (!$id || strlen($id)>128 || !$stamp || abs(time()-$stamp)>600 || strlen($input)>262144 || !hash_equals($expected,$signature)) {
        jsonOut(['error'=>'Invalid signature'],403);
    }
    $doc=data($input);
    $sub=$doc['subscription']??[];
    $type=$sub['type']??'';
    $subId=$sub['id']??'';
    $broadcaster=$sub['condition']['broadcaster_user_id']??'';
    $channel=row('SELECT id,owner_id,twitch_id FROM channels WHERE twitch_id=? AND credentials IS NOT NULL',[$broadcaster]);
    if (!$channel || $subId==='' || !isset(TW_EVENTS[$type])) jsonOut(['error'=>'Unknown subscription'],404);
    $mode=$_SERVER['HTTP_TWITCH_EVENTSUB_MESSAGE_TYPE']??'';
    if (!in_array($mode,['webhook_callback_verification','notification','revocation'],true)) jsonOut(['error'=>'Unknown message type'],400);
    $supportedCondition=eventCondition($type,$broadcaster);
    foreach ($supportedCondition as $key=>$value) if (($sub['condition'][$key]??'')!==$value) jsonOut(['error'=>'Unexpected subscription'],403);
    if ($mode==='webhook_callback_verification' && !is_string($doc['challenge']??null)) jsonOut(['error'=>'Missing challenge'],400);
    atomic(function() use($channel,$subId,$id,$type,$mode,$doc,$stamp,$sub) {
        $new=sql('INSERT IGNORE INTO webhooks(message_id,subscription_id,channel_id,kind,data) VALUES (?,?,?,?,?)',[$id,$subId,$channel['id'],$type,j($doc)])->rowCount();
        if (!$new) return;
        if ($mode==='webhook_callback_verification') {
            saveSubscription($subId,$channel['id'],$type,'enabled');
            return;
        }
        if ($mode==='revocation') {
            saveSubscription($subId,$channel['id'],$type,$sub['status']??'revoked');
            notice((int)$channel['owner_id'],'Подписка Twitch отозвана',$type.' · '.($sub['status']??'revoked'));
            return;
        }
        $event=$doc['event']??[];
        $actor=$event['chatter_user_name']??$event['user_name']??null;
        $actorId=$event['chatter_user_id']??$event['user_id']??null;
        $provider=$event['message_id']??$id;
        $inserted=sql('INSERT IGNORE INTO events(channel_id,kind,provider_id,actor_id,actor,data,created) VALUES (?,?,?,?,?,?,?)',[
            $channel['id'],$type,$provider,$actorId,$actor,j($event),gmdate('Y-m-d H:i:s',$stamp),
        ])->rowCount();
        $local=(int)$inserted===0 && $type==='channel.chat.message' && $actorId===$channel['twitch_id']
            ? sql("UPDATE events SET actor_id=?,actor=?,data=? WHERE channel_id=? AND kind=? AND provider_id=? AND JSON_UNQUOTE(JSON_EXTRACT(data,'$.streops_sent'))='true'",[
                $actorId,$actor,j($event),$channel['id'],$type,$provider,
            ])->rowCount()
            : 0;
        if (($inserted || $local) && $type==='channel.chat.message') flagChat($channel,$event,$provider);
        if ($inserted || $local) eventJobs($channel,$type,$provider,$event);
        if (in_array($type,['stream.online','stream.offline'],true)) {
            sql('UPDATE channels SET stream_checked=NULL WHERE id=?',[$channel['id']]);
            notice((int)$channel['owner_id'],$type==='stream.online'?'Эфир начался':'Эфир завершился','Twitch');
        }
    });
    if ($mode==='webhook_callback_verification') {
        header('Content-Type: text/plain'); echo $doc['challenge']; exit;
    }
    http_response_code(204); exit;
}
function refreshStream(array $channel): void {
    [$status,$result]=helix('streams',appToken(),'GET',['user_id'=>$channel['twitch_id']]);
    if ($status===200) sql('UPDATE channels SET stream_json=?,stream_checked=UTC_TIMESTAMP() WHERE id=? AND twitch_id=?',[
        j($result['data'][0]??[]),$channel['id'],$channel['twitch_id'],
    ]);
}
