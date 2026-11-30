<?php
declare(strict_types=1);

function mailReady(): bool {
    return cfg('MAIL_HOST')!=='' && filter_var(cfg('MAIL_FROM_ADDRESS'),FILTER_VALIDATE_EMAIL)!==false;
}
function mailToken(int $uid,string $email,string $purpose,string $title,string $route): void {
    if (!mailReady()) throw new UserError('Отправка писем ещё не настроена.');
    $raw=token();
    sql('INSERT INTO auth_tokens VALUES (?,?,?,?,?)',[hash('sha256',$raw),$uid,$purpose,$email,future($purpose==='reset'?1800:86400)]);
    $message=$title."\r\n\r\n".appUrl().$route.'?token='.$raw;
    sql('INSERT INTO mail_queue (user_id,recipient,title,message) VALUES (?,?,?,?)',[$uid,$email,$title,seal($message)]);
}
function sendMail(array $mail): void {
    $secure=cfg('MAIL_ENCRYPTION','tls')==='ssl';
    $host=cfg('MAIL_HOST');
    $port=(int)cfg('MAIL_PORT',$secure?'465':'587');
    if (!preg_match('/^[a-z0-9.-]+$/i',$host) || !mailReady()) throw new RuntimeException('SMTP config');
    $from=cfg('MAIL_FROM_ADDRESS');
    $subject=base64_encode($mail['title']);
    $body="From: <$from>\r\nTo: <{$mail['recipient']}>\r\nSubject: =?UTF-8?B?$subject?=\r\nDate: ".gmdate(DATE_RFC2822)."\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n".chunk_split(base64_encode(unseal($mail['message'])));
    $stream=fopen('php://temp','r+');
    fwrite($stream,$body); rewind($stream);
    $curl=curl_init(($secure?'smtps':'smtp').'://'.$host.':'.$port);
    curl_setopt_array($curl,[CURLOPT_UPLOAD=>true,CURLOPT_INFILE=>$stream,CURLOPT_MAIL_FROM=>$from,
        CURLOPT_MAIL_RCPT=>[$mail['recipient']],CURLOPT_USE_SSL=>CURLUSESSL_ALL,CURLOPT_RETURNTRANSFER=>true,
        CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>12]);
    if (cfg('MAIL_CA_FILE')!=='') curl_setopt($curl,CURLOPT_CAINFO,cfg('MAIL_CA_FILE'));
    if (cfg('MAIL_USERNAME')!=='') {
        curl_setopt($curl,CURLOPT_USERNAME,cfg('MAIL_USERNAME'));
        curl_setopt($curl,CURLOPT_PASSWORD,cfg('MAIL_PASSWORD'));
    }
    $sent=curl_exec($curl);
    fclose($stream);
    if ($sent===false) throw new RuntimeException('SMTP delivery failed');
}
function passwordField(): string {
    $value=rawPost('password');
    if (strlen($value)<12 || strlen($value)>72) throw new UserError('Пароль должен содержать от 12 до 72 байт.');
    return password_hash($value,PASSWORD_DEFAULT);
}
function emailField(): string {
    $email=strtolower(post('email'));
    if (strlen($email)>254 || !filter_var($email,FILTER_VALIDATE_EMAIL)) throw new UserError('Введите действующий адрес почты.');
    return $email;
}
function logIn(int $uid): never {
    session_regenerate_id(true);
    $_SESSION=['uid'=>$uid,'sid'=>token(),'csrf'=>token()];
    sql('INSERT INTO sessions (id,user_id) VALUES (?,?)',[$_SESSION['sid'],$uid]);
    go('/panel');
}
function totpSecret(): array {
    $raw=random_bytes(20);
    $bits='';
    foreach (str_split($raw) as $ch) $bits.=str_pad(decbin(ord($ch)),8,'0',STR_PAD_LEFT);
    $encoded='';
    foreach (str_split($bits,5) as $bits5) $encoded.='ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'[bindec($bits5)];
    return [base64_encode($raw),$encoded];
}
function totpMatch(string $secret,string $code): int {
    if (!preg_match('/^\d{6}$/D',$code)) return 0;
    $step=intdiv(time(),30);
    foreach ([$step-1,$step,$step+1] as $counter) {
        $hash=hash_hmac('sha1',pack('N2',0,$counter),base64_decode($secret),true);
        $offset=ord($hash[19])&15;
        $num=(unpack('N',substr($hash,$offset,4))[1]&0x7fffffff)%1000000;
        if (hash_equals(sprintf('%06d',$num),$code)) return $counter;
    }
    return 0;
}
function authPost(string $path): never {
    $ip=$_SERVER['REMOTE_ADDR']??'unknown';
    limit('auth:'.$ip.':'.$path,20,900);
    if ($path==='/login') {
        $email=emailField();
        limit('login:'.$email,10,900);
        $record=row('SELECT * FROM users WHERE email=?',[$email]);
        if (!password_verify(rawPost('password'),$record['password']??'$2y$12$0yjGRy4uavS0WHrBnIrVMOjS.IrEipSfqcamlkQjxwE19tsopNpvy') || !$record) throw new UserError('Проверьте почту и пароль.');
        if (!$record['verified_at']) throw new UserError('Подтвердите почту по ссылке из письма.');
        if ($record['totp']) {
            session_regenerate_id(true);
            $_SESSION['pending']=[(int)$record['id'],time()+300];
            go('/two-factor');
        }
        logIn((int)$record['id']);
    }
    if ($path==='/two-factor') {
        [$uid,$expiry]=$_SESSION['pending']??[0,0];
        if (!$uid || $expiry<time()) go('/login');
        limit('totp:'.$uid,8,900);
        $record=row('SELECT * FROM users WHERE id=?',[$uid]);
        if (!$record || !$record['totp']) go('/login');
        $code=post('code');
        $counter=totpMatch(unseal($record['totp']),$code);
        $ok=$counter && sql('UPDATE users SET totp_counter=? WHERE id=? AND totp_counter<?',[$counter,$uid,$counter])->rowCount();
        if (!$ok && preg_match('/^[a-f0-9]{16}$/D',$code)) {
            $ok=sql('DELETE FROM recovery_codes WHERE user_id=? AND hash=?',[$uid,hash('sha256',$code)])->rowCount();
        }
        if (!$ok) throw new UserError('Код недействителен или уже использован.');
        logIn($uid);
    }
    if ($path==='/register') {
        $email=emailField(); $name=post('name'); $hash=passwordField();
        if (mb_strlen($name)<2 || mb_strlen($name)>40) throw new UserError('Имя должно содержать от 2 до 40 символов.');
        if (!mailReady()) throw new UserError('Регистрация станет доступна после настройки почты.');
        try {
            atomic(function() use($email,$name,$hash) {
                sql('INSERT INTO users (email,name,password) VALUES (?,?,?)',[$email,$name,$hash]);
                $uid=(int)db()->lastInsertId();
                sql('INSERT INTO channels (owner_id) VALUES (?)',[$uid]);
                mailToken($uid,$email,'verify','Подтвердите почту STREOPS','/verify');
            });
        } catch (PDOException $e) { if ($e->getCode()!=='23000') throw $e; }
        flash('Если регистрация доступна для этого адреса, ссылка для подтверждения придёт на почту.');
        go('/login');
    }
    if ($path==='/forgot' || $path==='/resend') {
        $email=emailField();
        limit('mail:'.$email,4,3600);
        $record=row('SELECT * FROM users WHERE email=?',[$email]);
        if ($record && $path==='/forgot' && $record['verified_at']) {
            atomic(fn()=>mailToken((int)$record['id'],$email,'reset','Сброс пароля STREOPS','/reset'));
        }
        if ($record && $path==='/resend' && !$record['verified_at']) {
            atomic(fn()=>mailToken((int)$record['id'],$email,'verify','Подтвердите почту STREOPS','/verify'));
        }
        flash('Если адрес подходит, инструкция придёт на почту.');
        go('/login');
    }
    if ($path==='/verify' || $path==='/reset' || $path==='/email-confirm') {
        $hash=hash('sha256',post('token'));
        $password=$path==='/reset'?passwordField():null;
        $purpose=substr($path,1);
        atomic(function() use($hash,$purpose,$password) {
            $record=row('SELECT * FROM auth_tokens WHERE hash=? AND purpose=? AND expires_at>UTC_TIMESTAMP() FOR UPDATE',[$hash,$purpose]);
            if (!$record) throw new UserError('Ссылка истекла или уже использована.');
            $uid=$record['user_id'];
            if ($purpose==='verify') sql('UPDATE users SET verified_at=UTC_TIMESTAMP() WHERE id=? AND email=?',[$uid,$record['payload']]);
            if ($purpose==='email-confirm') {
                if (row('SELECT id FROM users WHERE email=? AND id<>?',[$record['payload'],$uid])) throw new UserError('Адрес уже занят.');
                sql('UPDATE users SET email=?,verified_at=UTC_TIMESTAMP() WHERE id=?',[$record['payload'],$uid]);
                sql('DELETE FROM sessions WHERE user_id=?',[$uid]);
                sql('DELETE FROM auth_tokens WHERE user_id=?',[$uid]);
            }
            if ($purpose==='reset') {
                sql('UPDATE users SET password=? WHERE id=?',[$password,$uid]);
                sql('DELETE FROM sessions WHERE user_id=?',[$uid]);
            }
            sql('DELETE FROM auth_tokens WHERE user_id=? AND purpose=?',[$uid,$purpose]);
        });
        flash('Изменения сохранены. Войдите в свой аккаунт.');
        go('/login');
    }
    go('/login');
}
