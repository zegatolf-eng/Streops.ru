<?php
declare(strict_types=1);

function orbitError(int $status,string $title,string $message,string $url,string $link): never {
    http_response_code($status);
    header('X-Robots-Tag: noindex');
    echo '<!doctype html><html lang="ru"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>'.h($title).' · STREOPS</title><link rel="stylesheet" href="/assets/fonts.css?v=120"><link rel="stylesheet" href="/assets/orbit/page.css"><script src="/assets/orbit/motion.js" defer></script><body>
    <video id="planet" muted loop playsinline preload="none" poster="/assets/orbit/earth.webp" aria-hidden="true"></video>
    <main><small>'.(int)$status.' / STREOPS</small><h1>'.h($title).'</h1><p>'.h($message).'</p><a href="'.h($url).'">'.h($link).' <span aria-hidden="true">→</span></a></main>
    <button id="motion" type="button" hidden>Приостановить фон</button></body></html>';
    exit;
}
function missingPage(bool $signedIn): never {
    orbitError(404,'Страница не найдена','Проверьте адрес страницы.',$signedIn?'/panel':'/',$signedIn?'В кабинет':'На главную');
}
