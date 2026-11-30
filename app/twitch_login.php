<?php
declare(strict_types=1);

function twitchLoginReady(): bool {
    return cfg('TWITCH_CLIENT_ID')!=='' && cfg('TWITCH_CLIENT_SECRET')!=='' && str_starts_with(appUrl(),'https://');
}
function twitchLoginStart(): never {
    if (!twitchLoginReady()) throw new UserError('Вход станет доступен после настройки приложения Twitch.');
    $_SESSION['twitch_login_state']=[token(),time()+600];
    go('https://id.twitch.tv/oauth2/authorize?'.http_build_query([
        'client_id'=>cfg('TWITCH_CLIENT_ID'),'redirect_uri'=>twitchCallback(),'response_type'=>'code',
        'scope'=>'openid','state'=>$_SESSION['twitch_login_state'][0],
    ]));
}
function twitchLoginFinish(): never {
    [$state,$expiry]=$_SESSION['twitch_login_state']??['',0];
    unset($_SESSION['twitch_login_state']);
    if ($expiry<time() || !hash_equals($state,query('state')) || query('code')==='') {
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
    $name=mb_substr((string)($identity['display_name']??$login),0,40);
    $account=twitchLocalAccount($id,$login,$name!==''?$name:$login);
    if ($account['totp']) {
        session_regenerate_id(true);
        $_SESSION['pending']=[(int)$account['id'],time()+300];
        go('/two-factor');
    }
    logIn((int)$account['id']);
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
                return row('SELECT id,totp FROM users WHERE id=?',[$uid]) ?? throw new RuntimeException('Twitch account missing');
            });
        } catch (PDOException $e) {
            if (!in_array($e->getCode(),['23000','40001'],true) || $attempt===2) throw $e;
        }
    }
    throw new RuntimeException('Twitch account retry exhausted');
}
