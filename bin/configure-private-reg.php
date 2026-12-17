<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
umask(0077);
ini_set('display_errors','0');
ini_set('log_errors','0');
ini_set('zend.exception_ignore_args','1');
function stopInstall(string $msg): never {
    fwrite(STDERR,"Остановлено. ".$msg.PHP_EOL);
    exit(1);
}
function askInstall(string $label, bool $hidden=false): string {
    echo $label, ' ';
    if ($hidden) {
        if (!function_exists('exec')) stopInstall('Для скрытого ввода нужен exec и stty.');
        exec('stty -echo 2>/dev/null',$unused,$rc);
        if ($rc !== 0) stopInstall('Нет защищённого ввода. Используйте интерактивный Shell.');
    }
    try { $line=fgets(STDIN); }
    finally {
        if ($hidden) {
            exec('stty echo 2>/dev/null',$out,$status);
            echo PHP_EOL;
            if ($status !== 0) stopInstall('Выполните stty echo');
        }
    }
    if ($line===false) stopInstall('Ввод прерван.');
    return rtrim($line,"\r\n");
}
function twitchInstallRequest(string $url, array $args): array {
    $ch=curl_init($url);
    curl_setopt_array($ch,$args+[
        CURLOPT_RETURNTRANSFER=>true, CURLOPT_FOLLOWLOCATION=>false,
        CURLOPT_CONNECTTIMEOUT=>8, CURLOPT_TIMEOUT=>20, CURLOPT_SSL_VERIFYPEER=>true,
        CURLOPT_SSL_VERIFYHOST=>2,
    ]);
    $raw=curl_exec($ch);
    $code=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);
    if ($code!==200 || !is_string($raw)) stopInstall("Twitch HTTP $code. Проверьте ключи приложения и доступ к API.");
    return json_decode($raw,true,32,JSON_THROW_ON_ERROR);
}
$phase='проверка окружения';
$tmp=null;
try {
    $home=realpath((string)getenv('HOME'));
    $dir=getcwd();
    if (!$home || !$dir || !preg_match('~^'.preg_quote($home,'~').'/\.streops-releases/release\.[a-zA-Z0-9]+/php$~D',$dir)) stopInstall('Запустите из папки php подготовленного релиза.');
    if (trim((string)file_get_contents('../revision'))!=='ee3949bd68ea75c7348344ded4cb1019f9ac0808') stopInstall('Другая версия релиза.');
    if (!stream_isatty(STDIN)) stopInstall('Запустите команду в Shell с терминалом.');
    if (is_file($home.'/Streops.ru-1.0.0/.env')) {
        $old=parse_ini_file($home.'/Streops.ru-1.0.0/.env',false,INI_SCANNER_RAW);
        foreach (['APP_KEY','DB_DATABASE','DB_USERNAME','DB_PASSWORD','TWITCH_CLIENT_ID','TWITCH_CLIENT_SECRET','TWITCH_EVENTSUB_SECRET','MAIL_HOST'] as $field) {
            echo $field.' '.(empty($old[$field])?'не заполнено':'заполнено').PHP_EOL;
        }
    }
    if (is_file($home.'/www/streops.ru/index.php') || is_file($home.'/Streops.ru-1.0.0/.env')) {
        echo "Обнаружена другая PHP-установка. Для неё нужен отдельный план обновления.\n";
        echo "Текущие файлы, база и сайт не изменены.\n";
        exit(2);
    }
    echo is_file($home.'/www/streops.ru/index.html') ? "Найдена статическая главная страница.\n" : "Статическая главная страница не обнаружена.\n";
    $template=file_get_contents('.env.example');
    if (!$template || is_link('.env') || !is_file('.env') || file_get_contents('.env')!==$template) stopInstall('Конфигурация уже изменена либо отсутствует. Перезапись запрещена.');
    $lock=fopen('var/setup.lock','c');
    if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) stopInstall('Другой процесс выполняет настройку.');
    $phase='подключение к отдельной MySQL на localhost';
    $dbName=trim(askInstall('Имя новой пустой базы MySQL (Enter для выхода)'));
    if ($dbName==='') exit;
    $userName=trim(askInstall('Пользователь MySQL'));
    foreach ([$userName,$dbName] as $id) if (!preg_match('/^[a-zA-Z0-9_-]{1,64}$/D',$id)) stopInstall('Проверьте имя базы и пользователя.');
    $dbPass=askInstall('Пароль MySQL (ввод скрыт)',true);
    if ($dbPass==='' || preg_match('/["\x00-\x1F]/',$dbPass)) stopInstall('Для этого формата нужен пароль без двойной кавычки и переносов строк.');
    $pdo=new PDO('mysql:host=localhost;port=3306;dbname='.$dbName.';charset=utf8mb4',$userName,$dbPass,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $empty=static fn()=> $pdo->query('SHOW FULL TABLES')->fetchColumn()===false;
    if (!$empty()) stopInstall('База не пустая. Изменений в ней нет.');
    $phase='проверка клиентского приложения Twitch';
    $client=trim(askInstall('Twitch Client ID'));
    $secret=askInstall('Twitch Client Secret (ввод скрыт)',true);
    if (!preg_match('/^[a-zA-Z0-9]{10,128}$/D',$client) || !preg_match('/^[a-zA-Z0-9_-]{10,128}$/D',$secret)) stopInstall('Неверный формат ключей Twitch.');
    $token=twitchInstallRequest('https://id.twitch.tv/oauth2/token',[
        CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>http_build_query(['client_id'=>$client,'client_secret'=>$secret,'grant_type'=>'client_credentials'])
    ])['access_token']??'';
    if ($token==='') stopInstall('Токен приложения не получен.');
    $owner=twitchInstallRequest('https://api.twitch.tv/helix/users?login=zaka_00',[
        CURLOPT_HTTPHEADER=>['Client-Id: '.$client,'Authorization: Bearer '.$token]
    ])['data'][0]??[];
    unset($token);
    if (($owner['login']??'')!=='zaka_00' || !ctype_digit((string)($owner['id']??''))) stopInstall('Не удалось найти аккаунт zaka_00.');
    echo "Twitch принял ключи. Найден zaka_00, ID ".$owner['id'].". Административные права не выдавались.\n";
    $phase='проверка конфигурации';
    $values=['APP_KEY'=>base64_encode(random_bytes(32)),'DB_DATABASE'=>$dbName,'DB_USERNAME'=>$userName,'DB_PASSWORD'=>$dbPass,'TWITCH_CLIENT_ID'=>$client,'TWITCH_CLIENT_SECRET'=>$secret,'TWITCH_EVENTSUB_SECRET'=>bin2hex(random_bytes(32))];
    $lines=explode("\n",$template);
    foreach ($lines as $i=>$line) {
        $k=explode('=',$line,2)[0];
        if (isset($values[$k])) $lines[$i]=$k.'="'.$values[$k].'"';
    }
    $cfg=implode("\n",$lines);
    $parsed=parse_ini_string($cfg,false,INI_SCANNER_RAW);
    foreach ($values as $k=>$v) if (($parsed[$k]??null)!==$v) stopInstall('Формат настройки не поддерживается. Изменений нет.');
    echo "Будут записаны закрытый .env и схема пустой базы $dbName. Сайт не переключится.\n";
    if (askInstall('Для продолжения введите SETUP')!=='SETUP') exit;
    if (!$empty() || file_get_contents('.env')!==$template || is_link('.env')) stopInstall('Обнаружены параллельные изменения.');
    $tmp=tempnam($dir,'.config-');
    if (!$tmp || dirname($tmp)!==$dir || !chmod($tmp,0600) || file_put_contents($tmp,$cfg)!==strlen($cfg) || !rename($tmp,'.env')) stopInstall('Не удалось сохранить настройки.');
    $tmp=null;
    $phase='создание таблиц. Файл .env сохранён. При ошибке возможна частичная схема, не запускайте повторно вслепую';
    $argv=['bin/setup.php'];
    require $dir.'/bin/setup.php';
    foreach (['users','channels','sessions','preferences','twitch_accounts','provider_jobs'] as $table) $pdo->query('SELECT 1 FROM '.$table.' LIMIT 0');
    echo "Базовые таблицы проверены. Конфигурация сохранена. Сайт, cron, SMTP и браузерный OAuth не переключались.\n";
} catch (Throwable $e) {
    if (is_string($tmp) && is_file($tmp)) unlink($tmp);
    stopInstall($phase.' ('.get_class($e).', код '.$e->getCode().').');
}
