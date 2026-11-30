<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit(1);

$root = dirname(__DIR__);
$mode = $argv[1] ?? '--check';
if ($mode === '--init') {
    $url = $argv[2] ?? '';
    $parts = parse_url($url);
    if (($parts['scheme'] ?? '') !== 'https' || empty($parts['host']) ||
        isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) ||
        isset($parts['fragment']) || !in_array($parts['path'] ?? '', ['', '/'], true) ||
        !preg_match('~^https://[a-zA-Z0-9.-]+(?::[0-9]+)?/?$~D', $url)) {
        fwrite(STDERR, "Укажите HTTPS-адрес домена без пути.\n");
        exit(2);
    }
    $template = file_get_contents($root.'/.env.example');
    $config = preg_replace('/^APP_URL=.*$/m', 'APP_URL='.rtrim($url,'/'), $template);
    $config = preg_replace('/^APP_KEY=$/m', 'APP_KEY='.base64_encode(random_bytes(32)), $config);
    $previousMask = umask(0077);
    $file = @fopen($root.'/.env', 'xb');
    umask($previousMask);
    if (!$file) {
        fwrite(STDERR, "Файл .env уже существует или закрытый каталог недоступен для записи.\n");
        exit(2);
    }
    if (fwrite($file, $config) !== strlen($config)) {
        fclose($file);
        fwrite(STDERR, "Запись .env не завершилась. Проверьте файл и свободное место.\n");
        exit(2);
    }
    fclose($file);
    echo "Создан закрытый .env. Заполните DB_DATABASE, DB_USERNAME и DB_PASSWORD. Затем запустите php bin/install.php --apply.\n";
    exit;
}
if (!in_array($mode, ['--check','--apply'], true)) {
    fwrite(STDERR, "Использование: php bin/install.php --init https://streops.ru | --check | --apply\n");
    exit(2);
}
$missing = array_filter(['pdo_mysql','curl','mbstring','sodium','openssl','session','ctype'], static fn($extension) => !extension_loaded($extension));
if (PHP_VERSION_ID < 80300 || $missing) {
    fwrite(STDERR, 'Требуется PHP 8.3 или новее. Отсутствующие расширения: '.implode(', ', $missing)."\n");
    exit(2);
}
require $root.'/app/bootstrap.php';
try {
    keyBytes();
    if (cfg('DB_DATABASE') === '' || cfg('DB_USERNAME') === '') throw new RuntimeException('DB configuration');
    db()->query('SELECT 1');
} catch (Throwable) {
    fwrite(STDERR, "Проверьте APP_KEY, параметры MySQL и доступ к базе в закрытом .env.\n");
    exit(2);
}
if (!is_writable($root.'/var')) {
    fwrite(STDERR, "Каталог var должен быть доступен для записи пользователю cron.\n");
    exit(2);
}
if ($mode === '--apply') require $root.'/bin/setup.php';
echo "PHP, ключ приложения и MySQL проверены. Укажите public/ как корень сайта.\n";
echo "Команда задания cron с интервалом в одну минуту:\n";
echo escapeshellarg(PHP_BINARY).' '.escapeshellarg(realpath($root).'/bin/worker.php')."\n";
