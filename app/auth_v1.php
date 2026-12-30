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
function logIn(int $uid,?int $expectedVersion=null): never {
    $admin=($_SESSION['ops_login']??0)>time();
    $telegramResume=function_exists('telegramReverseSession')?telegramReverseSession():'';
    retireCurrentSession();
    if (!session_regenerate_id(true)) throw new RuntimeException('Session renewal failed');
    $_SESSION=['uid'=>$uid,'sid'=>token(),'csrf'=>token()];
    atomic(function() use($uid,$expectedVersion){
        if($expectedVersion!==null && (int)(row('SELECT auth_version FROM users WHERE id=? FOR UPDATE',[$uid])['auth_version']??-1)!==$expectedVersion){$_SESSION=['csrf'=>token()];throw new UserError('Войдите заново.');}
        $ch=row('SELECT id FROM channels WHERE owner_id=? FOR UPDATE',[$uid]);
        if (!$ch || !empty(pref($ch,'owner-policy')['blocked'])) {
            $_SESSION=['csrf'=>token()];
            throw new UserError('Вход ограничен. Обратитесь в поддержку.');
        }
        sql('INSERT INTO sessions (id,user_id) VALUES (?,?)',[$_SESSION['sid'],$uid]);
    });
    rememberSession($uid);
    if(!$admin&&$telegramResume!==''){$_SESSION['telegram_reverse']=$telegramResume;go('/telegram/connect');}
    go($admin?'/admin':'/panel');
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
function twoFactorPost(): never {
    limit('auth:'.($_SERVER['REMOTE_ADDR']??'unknown').':two-factor',20,900);
    [$uid,$expiry,$grant]=array_pad($_SESSION['pending']??[],3,null);
    if (!$uid || $expiry<=time() || !is_array($grant) ||
        (isset($_SESSION['ops_login']) && !opsPendingOwner())) {
        unset($_SESSION['pending'],$_SESSION['ops_login']);
        go('/login');
    }
    limit('totp:'.$uid,8,900);
    $record=row('SELECT * FROM users WHERE id=?',[$uid]);
    if (!$record || !$record['totp'] || (int)$record['auth_version']!==($grant['version']??null)) {
        unset($_SESSION['pending'],$_SESSION['ops_login']);
        go('/login');
    }
    $code=post('code');
    $counter=totpMatch(unseal($record['totp']),$code);
    $ok=$counter && sql('UPDATE users SET totp_counter=? WHERE id=? AND totp_counter<? AND auth_version=? AND BINARY totp=?',[$counter,$uid,$counter,$grant['version'],$record['totp']])->rowCount();
    if (!$ok && preg_match('/^[a-f0-9]{16}$/D',$code)) {
        $ok=sql('DELETE FROM recovery_codes WHERE user_id=? AND hash=?',[$uid,hash('sha256',$code)])->rowCount();
    }
    if (!$ok) throw new UserError('Код недействителен или уже использован.');
    unset($_SESSION['pending']);
    if(!empty($grant['emailLogin']))logIn($uid,(int)$grant['version']);
    bindSignedInTwitchChannel($uid,$grant);
    logIn($uid);
}
