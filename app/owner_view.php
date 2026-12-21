<?php
declare(strict_types=1);
function adminGlyph(string $type): string {
    $paths=[
        'home'=>'M3 3h7v7H3zM14 3h7v7h-7zM3 14h7v7H3zM14 14h7v7h-7z',
        'people'=>'M3 20v-2a6 5 0 0 1 12 0v2M9 3a4 4 0 1 0 0 8 4 4 0 0 0 0-8M16 4a3.5 3.5 0 0 1 0 7m1 3q4 1 4 6',
        'clock'=>'M3 11a9 9 0 1 1 2 7M3 4v7h6m3-4v5l4 2',
        'back'=>'M21 12H3m7-7-7 7 7 7',
        'next'=>'M4 12h16m-7-7 7 7-7 7',
        'lock'=>'M5 10h14v11H5zM8 10V7a4 4 0 1 1 8 0v3m-4 4v3',
        'site'=>'M3 7h7m4 0h7M3 17h11m4 0h3M10 4h4v6h-4zM14 14h4v6h-4z'
    ];
    return '<svg aria-hidden="true" width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="'.$paths[$type].'"/></svg>';
}
function adminRender(string $tab,string $title,string $html):never {
    header('Referrer-Policy: strict-origin');
    header('X-Robots-Tag: noindex');
    $nav='';
    foreach(['home'=>['','Обзор'],'people'=>['?users=1','Пользователи'],'lock'=>['?view=services','Сервисы и ключи'],'site'=>['?view=site','Доступ к сайту'],'clock'=>['?view=log','Журнал']] as $key=>[$url,$text]){
        $nav.='<a href="/admin'.$url.'"'.($tab===$key?' aria-current="page"':'').'>'.adminGlyph($key).$text.'</a>';
    }
    $notice=empty($_SESSION['ops_saved'])?'':'<p class="success" role="status">Изменения сохранены</p>';
    unset($_SESSION['ops_saved']);
    $page='<!doctype html><html lang="ru"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>'.h($title).' · Streops</title><link rel="stylesheet" href="/assets/fonts.css"><link rel="stylesheet" href="/assets/owner-v1.css"><link rel="stylesheet" href="/assets/work22.css"><body class="ops22">
    <header><div><a class="brand" href="/admin"><svg width="32" height="30" viewBox="0 0 32 30" fill="currentColor" aria-hidden="true"><path d="M1 15 19 2H32L14 15ZM0 28 18 15H31L13 28Z"/></svg>Streops</a><span>Администрирование</span><a class="back" href="/panel">'.adminGlyph('back').'В кабинет</a></div></header>
    <div class="shell"><aside><nav aria-label="Управление">'.$nav.'</nav><div class="identity">'.adminGlyph('lock').'<div><b>'.h(OPS_LOGIN).'</b><small>Владелец</small></div></div></aside>
    <main><h1>'.h($title).'</h1>'.$notice.$html.'</main></div></body></html>';
    echo $page; exit;
}
function adminHistory(array $s,array $labels,int $limit):string {
    $out='';
    foreach(array_reverse(array_slice($s['audit'],-$limit)) as $item){
        $text=$item['action']??($labels[$item['from']].' → '.$labels[$item['to']]);
        $out.='<div class="entry">'.adminGlyph(isset($item['action'])?'lock':'site').'<b>'.h($text).'</b><time>'.h($item['at']).' UTC</time></div>';
    }
    return $out?:'<p>Здесь появятся изменения режима сайта и подтверждения владельца.</p>';
}
function adminOverview(array $s,array $labels):never {
    $status=['open'=>'Сайт открыт','notice'=>'Открыт с объявлением','closed'=>'Технические работы'][$s['mode']];
    $desc=$s['mode']==='closed'?'Для посетителей доступна только главная страница.':'Главная страница и личные кабинеты доступны.';
    $body='<section class="hero"><small>STREOPS.RU</small><h2>'.h($status).'</h2><p>'.$desc.'</p><a class="primary" href="/admin?view=site">Изменить режим '.adminGlyph('next').'</a></section>';
    $body.='<div class="quick"><a href="/admin?users=1">'.adminGlyph('people').'<div><b>Пользователи</b><small>Аккаунты, тарифы и лимиты AI</small></div>'.adminGlyph('next').'</a><a href="/admin?view=site">'.adminGlyph('site').'<div><b>Объявление</b><small>'.($s['mode']==='open'?'Настроить сообщение на сайте':'Изменить текст на сайте').'</small></div>'.adminGlyph('next').'</a></div>';
    $body.='<section><div class="line"><h2>Последние действия</h2><a href="/admin?view=log">Весь журнал →</a></div>'.adminHistory($s,$labels,4).'</section>';
    adminRender('home','Обзор',$body);
}
