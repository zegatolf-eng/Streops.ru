<?php
declare(strict_types=1);

if (PHP_SAPI!=='cli') {
    ini_set('display_errors','0');
    ini_set('display_startup_errors','0');
    ini_set('log_errors','1');
    ini_set('zend.exception_ignore_args','1');
    header_remove('X-Powered-By');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=(), usb=()');
    header('Cross-Origin-Resource-Policy: same-origin');
    header('X-Permitted-Cross-Domain-Policies: none');
}
const ROOT = __DIR__ . '/..';
date_default_timezone_set('UTC');
$config = is_file(ROOT.'/.env') ? parse_ini_file(ROOT.'/.env', false, INI_SCANNER_RAW) : [];
require_once __DIR__.'/services22.php';
require_once __DIR__.'/session_status.php';
function cfg(string $key, string $default = ''): string {
    global $config;
    $v=(string)($config[$key]??$default);
    return in_array($key,['YOUTUBE_API_KEY','YOUTUBE_DATA_API_KEY','JAMENDO_CLIENT_ID','TELEGRAM_BOT_TOKEN','DISCORD_BOT_TOKEN','FACEIT_API_KEY','DA_CLIENT_ID','DA_CLIENT_SECRET'],true)?serviceValue($key,$v):$v;
}
function db(): PDO {
    static $pdo;
    if (!$pdo) {
        $dsn = 'mysql:host='.cfg('DB_HOST','localhost').';port='.cfg('DB_PORT','3306').';dbname='.cfg('DB_DATABASE').';charset=utf8mb4';
        $pdo = new PDO($dsn,cfg('DB_USERNAME'),cfg('DB_PASSWORD'),[
            PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES=>false,
            PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
        ]);
        $pdo->exec("SET time_zone = '+00:00'");
    }
    return $pdo;
}
function sql(string $query, array $params = []): PDOStatement {
    $stmt = db()->prepare($query);
    $stmt->execute($params);
    return $stmt;
}
function row(string $query, array $params = []): ?array {
    return sql($query,$params)->fetch() ?: null;
}
function atomic(callable $operation): mixed {
    db()->beginTransaction();
    try { $result = $operation(); db()->commit(); return $result; }
    catch (Throwable $e) { db()->rollBack(); throw $e; }
}
function keyBytes(): string {
    $key = base64_decode(cfg('APP_KEY'),true);
    if ($key === false || strlen($key)!==32) throw new RuntimeException('APP_KEY');
    return $key;
}
function seal(string $value): string {
    $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    return base64_encode($nonce.sodium_crypto_secretbox($value,$nonce,keyBytes()));
}
function unseal(string $value): string {
    $raw = base64_decode($value,true);
    if ($raw === false || strlen($raw)<40) throw new RuntimeException('Encrypted payload');
    $result = sodium_crypto_secretbox_open(substr($raw,24),substr($raw,0,24),keyBytes());
    if ($result===false) throw new RuntimeException('Encrypted payload');
    return $result;
}
function appUrl(): string { return rtrim(cfg('APP_URL','https://streops.ru'),'/'); }
function j(mixed $v): string { return json_encode($v,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR); }
function data(?string $v): array { return $v ? (json_decode($v,true) ?: []) : []; }
function h(mixed $v): string { return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
function jsonOut(array $body,int $status = 200): never {
    http_response_code($status); header('Content-Type: application/json; charset=utf-8'); echo j($body); exit;
}
function go(string $url): never { header('Location: '.$url,true,303); exit; }
function rawPost(string $key): string { return is_string($_POST[$key]??null) ? $_POST[$key] : ''; }
function post(string $key): string { return trim(rawPost($key)); }
function query(string $key): string { return is_string($_GET[$key]??null) ? trim($_GET[$key]) : ''; }
function now(): string { return gmdate('Y-m-d H:i:s'); }
function future(int $seconds): string { return gmdate('Y-m-d H:i:s',time()+$seconds); }
function token(): string { return bin2hex(random_bytes(32)); }
function notice(int $id,string $title,string $body): void {
    sql('INSERT INTO notices (user_id,title,body) VALUES (?,?,?)',[$id,$title,$body]);
}
class UserError extends RuntimeException {}
class RequestThrottled extends UserError {}
function limit(string $scope,int $max,int $seconds): void {
    $bucket = hash('sha256',$scope);
    sql('INSERT INTO rate_limits VALUES (?,1,?) ON DUPLICATE KEY UPDATE hits=IF(expires_at<=UTC_TIMESTAMP(),1,hits+1), expires_at=IF(expires_at<=UTC_TIMESTAMP(),VALUES(expires_at),expires_at)',[$bucket,future($seconds)]);
    if ((int)row('SELECT hits FROM rate_limits WHERE bucket=?',[$bucket])['hits']>$max) throw new RequestThrottled('Слишком много запросов. Повторите позже.');
}
function startSession(): void {
    session_name('streops');
    ini_set('session.use_strict_mode','1');
    ini_set('session.use_only_cookies','1');
    ini_set('session.use_trans_sid','0');
    session_set_cookie_params(['path'=>'/','secure'=>str_starts_with(appUrl(),'https://'),'httponly'=>true,'samesite'=>'Lax']);
    if (!session_start()) throw new RuntimeException('Session unavailable');
    $_SESSION['csrf'] ??= token();
}
function csrf(): string { return '<input type="hidden" name="csrf" value="'.h($_SESSION['csrf']).'">'; }
function verifyCsrf(): void {
    $origin=$_SERVER['HTTP_ORIGIN']??'';
    $base=appUrl();
    $allowed=[$base];
    if ($base==='https://streops.ru') $allowed[]='https://www.streops.ru';
    if (($_SERVER['HTTP_SEC_FETCH_SITE']??'')==='cross-site' ||
        ($origin!=='' && !in_array($origin,$allowed,true))) {
        jsonOut(['error'=>'Откройте форму на сайте STREOPS.'],403);
    }
    if (!hash_equals($_SESSION['csrf'],post('csrf'))) jsonOut(['error'=>'Сессия формы истекла. Откройте страницу снова.'],403);
}
function user(): ?array {
    if (!isset($_SESSION['uid'],$_SESSION['sid'])) return null;
    $user=row('SELECT u.*,s.last_seen AS session_seen FROM users u JOIN sessions s ON s.user_id=u.id WHERE u.id=? AND s.id=? AND s.last_seen>? AND s.created>?', [$_SESSION['uid'],$_SESSION['sid'],future(-2592000),future(-7776000)]);
    if (!$user) {
        forgetSession((string)$_SESSION['sid']);
        $_SESSION=['csrf'=>token()];
        session_regenerate_id(true);
        return null;
    }
    if ($user['session_seen']<future(-300)) sql('UPDATE sessions SET last_seen=UTC_TIMESTAMP() WHERE id=? AND last_seen<?',[$_SESSION['sid'],future(-300)]);
    rememberSession((int)$user['id']);
    unset($user['session_seen']);
    return $user;
}
function channel(int $owner): array {
    return row('SELECT * FROM channels WHERE owner_id=?',[$owner]) ?? throw new RuntimeException('Channel missing');
}
function flash(string $message): void { $_SESSION['flash']=$message; }
function noticeFlash(): string {
    $message=$_SESSION['flash']??''; unset($_SESSION['flash']);
    return $message ? '<p class="flash" role="status">'.h($message).'</p>' : '';
}
