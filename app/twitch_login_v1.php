<?php
declare(strict_types=1);

function twitchLoginReady(): bool {
    return cfg('TWITCH_CLIENT_ID')!=='' && cfg('TWITCH_CLIENT_SECRET')!=='' && str_starts_with(appUrl(),'https://');
}
function twitchLoginStart(bool $admin=false): never {
    if (!twitchLoginReady()) throw new UserError('Вход станет доступен после настройки приложения Twitch.');
    unset($_SESSION['ops_login'],$_SESSION['pending']);
    $_SESSION['twitch_login_state']=[token(),time()+600,$admin];
    go('https://id.twitch.tv/oauth2/authorize?'.http_build_query([
        'client_id'=>cfg('TWITCH_CLIENT_ID'),'redirect_uri'=>twitchCallback(),'response_type'=>'code',
        'scope'=>implode(' ',['openid',...TW_SCOPES]),'state'=>$_SESSION['twitch_login_state'][0],
        'force_verify'=>$admin?'true':null,
    ]));
}
function twitchLoginFinish(): never {
    [$state,$expiry,$admin]=array_pad($_SESSION['twitch_login_state']??[],3,null);
    // A delayed response from an older tab must not consume the current attempt.
    if (!is_string($state) || $state==='' || !hash_equals($state,query('state'))) {
        throw new UserError('Ссылка входа устарела. Продолжите в последней открытой вкладке Twitch.');
    }
    unset($_SESSION['twitch_login_state'],$_SESSION['ops_login'],$_SESSION['pending']);
    if ($expiry<=time() || query('code')==='') {
        throw new UserError('Вход через Twitch отменён или истёк. Попробуйте ещё раз.');
    }
    $credentials=twitchToken(['grant_type'=>'authorization_code','code'=>query('code'),'redirect_uri'=>twitchCallback()]);
    [$status,$response]=helix('users',$credentials['access_token']);
    $identity=$response['data'][0]??[];
    $id=$identity['id']??'';
    $login=$identity['login']??'';
    if ($status!==200 || !is_string($id) || !preg_match('/^\d{1,32}$/D',$id) ||
        !is_string($login) || !preg_match('/^[a-zA-Z0-9_]{1,40}$/D',$login)) {
        throw new UserError('Не удалось подтвердить аккаунт Twitch.');
    }
    if ($admin===true && !opsIdentity($identity)) go('/');
    $name=mb_substr((string)($identity['display_name']??$login),0,40);
    $account=twitchLocalAccount($id,$login,$name!==''?$name:$login);
    $uid=(int)$account['id'];
    $channelGrant=['id'=>$id,'login'=>$login,'credentials'=>seal(j($credentials)),'version'=>(int)$account['auth_version']];
    if ($admin===true) $_SESSION['ops_login']=time()+300;
    if ($account['totp']) {
        if (!session_regenerate_id(true)) throw new RuntimeException('Session renewal failed');
        $_SESSION['csrf']=token();
        $_SESSION['pending']=[$uid,time()+300,$channelGrant];
        go('/two-factor');
    }
    bindSignedInTwitchChannel($uid,$channelGrant);
    logIn($uid);
}
function twitchLocalAccount(string $id,string $login,string $name): array {
    for ($attempt=0;$attempt<3;$attempt++) {
        try {
            return atomic(function() use($id,$login,$name) {
                $linked=row('SELECT user_id FROM twitch_accounts WHERE twitch_id=?',[$id]);
                if ($linked) {
                    $uid=$linked['user_id'];
                    sql('UPDATE twitch_accounts SET login=? WHERE twitch_id=? AND login<>?',[$login,$id,$login]);
                } else {
                    $legacy=row('SELECT owner_id FROM channels WHERE twitch_id=? FOR UPDATE',[$id]);
                    if ($legacy) {
                        $uid=$legacy['owner_id'];
                    } else {
                        $internalAddress='twitch-'.token().'@accounts.streops.invalid';
                        sql('INSERT INTO users(email,name,password,verified_at) VALUES (?,?,?,UTC_TIMESTAMP())',[
                            $internalAddress,$name,password_hash(token(),PASSWORD_DEFAULT),
                        ]);
                        $uid=db()->lastInsertId();
                        sql('INSERT INTO channels(owner_id) VALUES (?)',[$uid]);
                    }
                    sql('INSERT INTO twitch_accounts(twitch_id,user_id,login) VALUES (?,?,?)',[$id,$uid,$login]);
                }
                return row('SELECT id,totp,auth_version FROM users WHERE id=?',[$uid]) ?? throw new RuntimeException('Twitch account missing');
            });
        } catch (PDOException $e) {
            if (!in_array($e->getCode(),['23000','40001'],true) || $attempt===2) throw $e;
        }
    }
    throw new RuntimeException('Twitch account retry exhausted');
}


function bindSignedInTwitchChannel(int $uid,array $grant): void {
    try {
        atomic(function() use($uid,$grant) {
            $channel=row('SELECT id,twitch_id FROM channels WHERE owner_id=? FOR UPDATE',[$uid]);
            $identity=row('SELECT a.twitch_id,u.auth_version FROM twitch_accounts a JOIN users u ON u.id=a.user_id WHERE a.user_id=? FOR UPDATE',[$uid]);
            if (!$channel || !$identity || (int)$identity['auth_version']!==($grant['version']??null) || $identity['twitch_id']!==$grant['id'] ||
                ($channel['twitch_id']!==null && $channel['twitch_id']!==$grant['id'])) {
                throw new UserError('Этот Twitch-аккаунт не совпадает с каналом аккаунта STREOPS.');
            }
            sql('UPDATE channels SET twitch_id=?,twitch_login=?,credentials=? WHERE id=?',[
                $grant['id'],$grant['login'],$grant['credentials'],$channel['id'],
            ]);
        });
    } catch (PDOException $e) {
        if ($e->getCode()==='23000') throw new UserError('Этот канал уже подключён к другому аккаунту STREOPS.');
        throw $e;
    }
}
