<?php
declare(strict_types=1);
function orbitError(int $status,string $title,string $message,string $url,string $link): never {
    http_response_code($status);
    header('X-Robots-Tag: noindex');
    header('Cache-Control: private, no-store');
    header('Referrer-Policy: no-referrer');
    $art=match($status){404=>'tv',401,403,409=>'lock',429,500,503=>'server',default=>'cable'};
    echo '<!doctype html><html lang="ru"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>'.h($title).' · Streops</title><link rel="stylesheet" href="/assets/fonts.css"><link rel="stylesheet" href="/assets/signal-v1.css"><body class="signal">
    <header><a href="/"><img src="/assets/studio-mark.svg" width="34" alt="">Streops</a></header>
    <main><div><small>ОШИБКА '.(int)$status.'</small><h1>'.h($title).'</h1><p>'.h($message).'</p><a href="'.h($url).'">'.h($link).' ↗</a>'.($url!=='/'?'<a href="/">На главную</a>':'').'</div><div aria-hidden="true" class="signal-art '.$art.'"></div></main></body></html>';
    exit;
}
function missingPage(bool $signedIn): never {
    orbitError(404,'Страница не найдена','Возможно, ссылка устарела или в адресе есть опечатка. Проверьте адрес и попробуйте снова.',$signedIn?'/panel':'/',$signedIn?'В кабинет':'На главную');
}
