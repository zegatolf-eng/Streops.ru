<?php
declare(strict_types=1);
function realEmail(array $u):bool {return !str_ends_with(strtolower($u['email']),'.invalid');}
function emailTokenRow(string $key,string $purpose):array {
    if(!preg_match('/^[a-f0-9]{64}$/D',$key))throw new UserError('Ссылка недействительна.');
    return row('SELECT * FROM auth_tokens WHERE hash=? AND purpose=? AND expires_at>UTC_TIMESTAMP() FOR UPDATE',[hash('sha256',$key),$purpose])??throw new UserError('Ссылка устарела или уже использована. Запросите новую.');
}
function requestEmail(string $path,string $email):void {
    if(!mailReady())throw new UserError('Отправка писем временно недоступна.');
    limit('send:'.$email,3,1800);
    atomic(function()use($email,$path){
        $u=row('SELECT * FROM users WHERE email=? FOR UPDATE',[$email]);
        if(!$u && $path==='/register'){
            sql('INSERT INTO users(email,name,password) VALUES (?,?,?)',[$email,'Стример',password_hash(token(),PASSWORD_DEFAULT)]);
            $id=(int)db()->lastInsertId();
            sql('INSERT INTO channels(owner_id) VALUES (?)',[$id]);
            $u=['id'=>$id,'verified_at'=>null];
        }
        if(!$u)return;
        if(!$u['verified_at'] && $path!=='/forgot')mailToken((int)$u['id'],$email,'verify','Подтвердите регистрацию в Streops','/verify');
        if($u['verified_at'] && $path==='/forgot')mailToken((int)$u['id'],$email,'reset','Новый пароль для Streops','/reset');
    });
    flash('Если адрес подходит для этой операции, письмо придёт в течение нескольких минут. Проверьте также папку «Спам».');
    go('/login');
}
function emailPost(string $path):never {
    limit('email-ip:'.($_SERVER['REMOTE_ADDR']??''),24,900);
    if(in_array($path,['/verify','/reset','/email-confirm'],true)){
        $purpose=match($path){'/verify'=>'verify','/reset'=>'reset',default=>'change'};
        $key=post('token');
        if($purpose!=='change' && rawPost('password')!==rawPost('repeat'))throw new UserError('Пароли не совпадают.');
        $hash=$purpose==='change'?'':passwordField();
        atomic(function()use($key,$hash,$purpose){
            $link=emailTokenRow($key,$purpose);
            $uid=(int)$link['user_id'];
            $u=row('SELECT * FROM users WHERE id=? FOR UPDATE',[$uid]);
            if(!$u || ($purpose!=='change' && $u['email']!==$link['payload']) || ($purpose==='verify' && $u['verified_at']) || ($purpose==='reset' && !$u['verified_at']))throw new UserError('Запрос устарел.');
            if($purpose==='change'){
                if(row('SELECT id FROM users WHERE email=?',[$link['payload']]))throw new UserError('Адрес недоступен.');
                sql('UPDATE users SET email=?,verified_at=UTC_TIMESTAMP(),auth_version=auth_version+1 WHERE id=?',[$link['payload'],$uid]);
            }else{
                sql('UPDATE users SET password=?,verified_at=UTC_TIMESTAMP(),auth_version=auth_version+1 WHERE id=?',[$hash,$uid]);
            }
            sql('DELETE FROM auth_tokens WHERE user_id=?',[$uid]);
            sql('DELETE FROM sessions WHERE user_id=?',[$uid]);
            sql('DELETE FROM mail_queue WHERE user_id=?',[$uid]);
        });
        flash($purpose==='verify'?'Почта подтверждена. Войдите и подключите свой Twitch.':'Изменения сохранены. Войдите заново.');
        go('/login');
    }
    $email=emailField();
    if(str_ends_with($email,'.invalid'))throw new UserError('Введите действующий адрес почты.');
    if($path!=='/login')requestEmail($path,$email);
    limit('email-login:'.$email,10,900);
    unset($_SESSION['pending'],$_SESSION['ops_login'],$_SESSION['twitch_login_state']);
    $u=row('SELECT * FROM users WHERE email=?',[$email]);
    $pass=rawPost('password');
    $ok=password_verify($pass,$u['password']??'$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.');
    if(!$u || !$ok || !$u['verified_at'] || strlen($pass)>72 || !realEmail($u))throw new UserError('Проверьте почту и пароль. Если вы ещё не подтвердили адрес, запросите письмо повторно.');
    $uid=(int)$u['id'];
    if($u['totp']){
        $telegramResume=function_exists('telegramReverseSession')?telegramReverseSession():'';
        retireCurrentSession();
        if(!session_regenerate_id(true)) throw new RuntimeException('Session renewal failed');
        $_SESSION=['csrf'=>token(),'pending'=>[$uid,time()+300,['emailLogin'=>true,'version'=>(int)$u['auth_version']]]];
        if($telegramResume!=='')$_SESSION['telegram_reverse']=$telegramResume;
        go('/two-factor');
    }
    logIn($uid,(int)$u['auth_version']);
}
function accountView(string $path,string $error=''):never {
    $titles=['/register'=>'Регистрация','/resend'=>'Повторное письмо','/forgot'=>'Восстановление пароля','/verify'=>'Задайте пароль','/reset'=>'Новый пароль','/email-confirm'=>'Смена почты'];
    $title=$titles[$path];
    $form='<form class="stack" method="post" action="'.$path.'">'.csrf();
    if(in_array($path,['/verify','/reset','/email-confirm'],true)){
        $form.=hidden('token',post('token')?:query('token'));
        if($path!=='/email-confirm')$form.=newPasswordInputs();
        $form.=btn($path==='/email-confirm'?'Подтвердить новый адрес':'Сохранить пароль',true);
    }else{
        if($path==='/register')$form.='<p>Подтвердите почту, создайте пароль и подключите свой Twitch для входа в кабинет. Если вы уже входили через Twitch, используйте прежний способ входа.</p>';
        $form.=field('Электронная почта','email','email','autocomplete="email"').btn('Получить письмо',true);
    }
    $form.='</form><div class="auth-links"><a href="/login">Ко входу</a><a href="'.($path==='/reset'?'/forgot':'/resend').'">Запросить ещё раз</a></div>';
    htmlPage($title,publicHeader().'<main class="auth-wrap"><section class="box auth-card"><h1>'.$title.'</h1>'.($error?'<p role="alert">'.h($error).'</p>':'').$form.'</section></main>'.publicFooter(),'public-site auth-page');
    exit;
}
function newPasswordInputs():string {
    return field('Новый пароль','password','password','minlength="12" maxlength="72" autocomplete="new-password"').'<small>От 12 символов, максимум 72 байта</small>'.field('Повторите пароль','repeat','password','autocomplete="new-password"');
}
function firstChannel(array $u,array $ch):never {
    htmlPage('Подключение Twitch',publicHeader($u).'<main class="auth-wrap"><section class="box auth-card"><small>Последний шаг</small><h1>Подключите канал</h1><p>Подтвердите ваш канал через Twitch. Доступ к чату, событиям и модерации нужен для работы бота. Пароль от Twitch остаётся на стороне Twitch.</p>'.actionForm('twitch-connect',btn('Подключить Twitch',true)).actionForm('logout',btn('Выйти')).'</section></main>','public-site auth-page');
    exit;
}
function accountSecurity(array $u):string {
    $html='<h3>Вход и защита</h3>';
    $current=field('Текущий пароль','current','password','autocomplete="current-password"');
    $otp=field('Код приложения','code','text','inputmode="numeric" pattern="[0-9]{6}" autocomplete="one-time-code"');
    if(realEmail($u)){
        $check=$current.($u['totp']?$otp:'');
        $html.='<details><summary>Изменить пароль</summary>'.actionForm('account-password',$check.newPasswordInputs().btn('Обновить пароль'),'stack').'</details>';
        $html.='<details><summary>Почта · '.h($u['email']).'</summary>'.actionForm('account-email',$check.field('Новый адрес','email','email').btn('Отправить подтверждение'),'stack').'</details>';
    }
    if(!empty($_SESSION['backup_once'])){
        $html.='<section class="box content"><b>Сохраните одноразовые коды. Они показываются один раз.</b><pre>'.h(implode("\n",$_SESSION['backup_once'])).'</pre></section>';
        unset($_SESSION['backup_once']);
    }
    if($u['totp'])$html.='<details><summary>Двухфакторная защита включена</summary>'.actionForm('account-disable',(realEmail($u)?$current:'').$otp.btn('Отключить 2FA'),'stack','Отключить защиту входа и удалить резервные коды?').'</details>';
    elseif(($_SESSION['setup22'][2]??0)>time()){
        $html.='<p>Добавьте ключ в приложение для кодов и подтвердите настройку. Ключ действует 10 минут.</p><code>'.h($_SESSION['setup22'][1]).'</code>'.actionForm('account-enable',(realEmail($u)?$current:'').$otp.btn('Включить 2FA',true),'stack');
    }else $html.=actionForm('account-begin',btn('Настроить двухфакторную защиту'));
    return $html;
}
function accountChange(array $u,string $action):never {
    $uid=(int)$u['id'];
    $back='/panel/settings?tab=security';
    limit('security:'.$uid,12,900);
    if($action==='account-begin' && !$u['totp']){
        $_SESSION['setup22']=[...totpSecret(),time()+600];
        go($back);
    }
    atomic(function()use($uid,$action){
        $u=row('SELECT u.*,s.created AS signed_in FROM users u JOIN sessions s ON u.id=s.user_id WHERE u.id=? AND s.id=? FOR UPDATE',[$uid,$_SESSION['sid']]);
        if(!$u)throw new UserError('Войдите заново.');
        if(realEmail($u)){
            if(!password_verify(rawPost('current'),$u['password']))throw new UserError('Неверный текущий пароль.');
        }elseif($u['signed_in']<future(-600) || !in_array($action,['account-enable','account-disable'],true))throw new UserError('Для настройки защиты войдите через Twitch заново.');
        if($u['totp']){
            $n=totpMatch(unseal($u['totp']),post('code'));
            if(!$n || $n<=(int)$u['totp_counter'])throw new UserError('Нужен новый код из приложения.');
            sql('UPDATE users SET totp_counter=? WHERE id=?',[$n,$uid]);
        }
        if($action==='account-enable' && !$u['totp']){
            [$secret,,$expiry]=array_pad($_SESSION['setup22']??[],3,null);
            if(!$secret || $expiry<=time() || !($n=totpMatch($secret,post('code'))))throw new UserError('Проверьте код или начните настройку заново.');
            sql('UPDATE users SET totp=?,totp_counter=? WHERE id=?',[seal($secret),$n,$uid]);
            unset($_SESSION['setup22']);
            sql('DELETE FROM recovery_codes WHERE user_id=?',[$uid]);
            $codes=[];
            for($i=0;$i<8;$i++){
                $code=bin2hex(random_bytes(8));$codes[]=$code;
                sql('INSERT INTO recovery_codes VALUES(?,?)',[$uid,hash('sha256',$code)]);
            }
            $_SESSION['backup_once']=$codes;
        }elseif($action==='account-disable' && $u['totp']){
            sql('UPDATE users SET totp=NULL,totp_counter=0 WHERE id=?',[$uid]);
            sql('DELETE FROM recovery_codes WHERE user_id=?',[$uid]);
        }elseif($action==='account-password'){
            if(rawPost('password')!==rawPost('repeat'))throw new UserError('Пароли не совпадают.');
            sql('UPDATE users SET password=? WHERE id=?',[passwordField(),$uid]);
        }elseif($action==='account-email'){
            $email=emailField();
            if(str_ends_with($email,'.invalid') || row('SELECT id FROM users WHERE email=?',[$email]))throw new UserError('Адрес недоступен.');
            sql('DELETE FROM auth_tokens WHERE user_id=? AND purpose=?',[$uid,'change']);
            mailToken($uid,$email,'change','Подтвердите смену почты','/email-confirm');
            return;
        }else throw new UserError('Операция недоступна.');
        sql('DELETE FROM auth_tokens WHERE user_id=?',[$uid]);
        sql('DELETE FROM sessions WHERE user_id=? AND id<>?',[$uid,$_SESSION['sid']]);
        sql('UPDATE users SET auth_version=auth_version+1 WHERE id=?',[$uid]);
    });
    flash($action==='account-email'?'Откройте ссылку из письма на новом адресе.':'Настройки защиты обновлены.');
    go($back);
}
