<?php
declare(strict_types=1);

require_once __DIR__.'/help.php';
const LEGAL=['terms'=>'Пользовательское соглашение','privacy'=>'Конфиденциальность','payment'=>'Условия оплаты и возврата','invites'=>'Правила приглашений'];
const PLANS=[
    ['Старт',100,'Для первых эфиров',['Аналитика за 7 дней','Чат и базовая модерация','Виджеты для OBS']],
    ['Плюс',200,'Для регулярных эфиров',['Аналитика за 30 дней','Всё из тарифа «Старт»','Заказ музыки зрителями','Анонсы эфиров в Telegram и Discord']],
    ['Про',300,'Для развития канала',['Аналитика за 3 месяца','Всё из тарифа «Плюс»','Графики подписок, донатов и фоллоу по периодам']],
];
function icon(string $name): string {
    if (in_array($name,['home','shield','chart','music','widgets','ad','settings','collapse','twitch','chat-settings','action-donate','action-subscribe','action-ban','action-gift','action-mute','send','search','chat-shield'],true)) {
        return figmaGraphic($name.'.svg','icon figma-icon figma-icon-'.$name);
    }
    $paths=[
        'bell'=>'<path d="M5 16h14l-2-3V9a5 5 0 0 0-10 0v4zm5 3a2 2 0 0 0 4 0"/>',
        'link'=>'<path d="m10 14 4-4m-6 7-2 2a4 4 0 0 1-5-5l5-5a4 4 0 0 1 5 0m2 6a4 4 0 0 0 5 0l5-5a4 4 0 0 0-5-5l-2 2"/>',
    ];
    return '<svg class="icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'.($paths[$name]??'').'</svg>';
}
function figmaGraphic(string $name,string $class=''): string {
    return '<img class="'.h($class).'" src="/assets/figma/'.h($name).'" alt="" aria-hidden="true">';
}
function brand(bool $public=false): string {
    return '<a class="brand" href="/"><span class="brand-icon" aria-hidden="true">'.figmaGraphic($public?'brand.svg':'mark.svg').'</span><strong>streops.ru</strong></a>';
}
function htmlPage(string $title,string $body,string $class='',bool $moderation=false,bool $music=false,bool $home=false): void {
    echo '<!doctype html><html lang="ru"><head><meta charset="utf-8"><link rel="icon" href="/assets/figma/mark.svg" type="image/svg+xml"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="description" content="Панель управления Twitch-стримом, чатом, модерацией и виджетами OBS"><title>'.h($title).' · STREOPS</title><link rel="stylesheet" href="/assets/fonts.css?v=120"><link rel="stylesheet" href="/assets/site.v5.css?v=1330">'.($music?'<link rel="stylesheet" href="/assets/music/page.css?v=1330"><script defer src="/assets/music/artist-picker.v1.js?v=1330"></script><script defer src="/assets/music/player.v3.js?v=1330"></script><script defer src="/assets/music/navigation.js?v=1330"></script><script defer src="/assets/music/listen.v1.js?v=1330"></script>':'').($moderation?'<link rel="stylesheet" href="/assets/moderation.v1.css">':'').'<link rel="stylesheet" href="/assets/chat.v1.css?v=151"><script defer src="/assets/chat.v1.js?v=151"></script><script defer src="/assets/plus.v1.js?v=132"></script><script src="/assets/site.v4.js?v=1330" defer></script><link rel="stylesheet" href="/assets/ops-v1.css">'.($home?'<link rel="stylesheet" href="/assets/dashboard.v1.css">':'').'</head><body class="'.h($class).'">'.opsBanner().$body.'</body></html>';
}
function publicHeader(?array $u=null): string {
    return '<header class="site-header">'.brand(true).'<nav aria-label="Сайт"><a href="/#widgets">Виджеты</a><a href="/#plans">Тарифы</a><a href="/docs">Документация</a><a href="/#faq">Частые вопросы</a></nav><a class="button" href="'.($u?'/panel':'/login').'">'.($u?'Кабинет':'Войти').'</a></header>';
}
function publicFooter(): string {
    $links='<a href="/docs">Документация</a>';
    foreach (LEGAL as $slug=>$title) $links.='<a href="/legal/'.$slug.'">'.h($title).'</a>';
    return '<footer class="site-footer"><span>© STREOPS</span><nav aria-label="Правовая информация">'.$links.'</nav></footer>';
}
function sample(string $type='full'): string {
    $chat='<section class="box demo-chat"><b>'.icon('twitch').' Чат трансляции</b><small>@streamer · Демо</small><div class="rail">• Эмоции Twitch　 ✓ 7TV</div>';
    foreach ([['luna_wave','Всем привет! Как настроение?'],['max_play','Вот это поворот!'],['mod_anna','Без спойлеров. Уважаем друг друга.'],['sonic','Что за трек? Очень нравится'],['pixel_cat','7TV тоже видно!'],['streamer','Да, Twitch и 7TV на месте!'],['nightowl','А можно трек в плейлист?'],['mira_wave','Спасибо за стрим!']] as [$name,$line]) {
        $chat.='<div class="chat-line"><small>19:42</small> <b>'.h($name).'</b><div>'.h($line).'</div></div>';
    }
    $chat.='<div class="rail demo-emotes"><b>Эмоции</b>'.icon('search').'<div>';
    foreach (['pog','omegalul','nodders','catjam','ratjam','kekw','peepoclap','clap'] as $emote) {
        $chat.=figmaGraphic($emote.'.png');
    }
    $chat.='</div></div><div class="rail demo-message">Отправить сообщение '.icon('send').'</div></section>';
    $stream='<section class="box demo-stream"><b>Трансляция</b><small>Подключенные площадки</small><div class="metrics"><div class="rail"><small>Сейчас смотрят</small><strong>1 284</strong></div><div class="rail"><small>Длительность эфира</small><strong>02:47:18</strong></div></div><div class="rail">Бот <span>Включён ●</span></div><div class="rail">'.icon('twitch').' Twitch <span>942</span></div><div class="rail"> Kick <span>218</span></div><div class="rail"> VK Видео <span>124</span></div></section>';
    $music='<section class="box demo-music"><div class="cover">'.figmaGraphic('cover.svg').'</div><div><small>NORTHLINE</small><strong>Night Drive</strong><small>After Hours · 2026</small><div class="demo-progress"></div><div>⤨　 ⏮　 ▮▮　 ⏭　 ⟳</div></div><div class="demo-queue"><b>Далее в очереди</b><div class="rail">Soft Focus</div><div class="rail">Blue Hour</div><div class="rail">Last Light</div></div></section>';
    if ($type==='chat') return $chat;
    if ($type==='stream') return $stream;
    if ($type==='music') return $music;
    $activity='<section class="box"><b>Последние действия</b><small>Обновлено сейчас</small>';
    foreach (['luna_cat · донат'=>'donate','pixel_soul · подписка'=>'subscribe','spam_bot · бан'=>'ban','neonfox · донат'=>'donate','mira_wave · продление'=>'gift','slow_mode · мут'=>'mute'] as $name=>$action) {
        $activity.='<div class="rail">'.icon('action-'.$action).' '.h($name).'</div>';
    }
    $activity.='</section>';
    $nav='<section class="box demo-nav"><div class="demo-brand"><span class="brand-icon">'.figmaGraphic('mark.svg').'</span> streops.ru</div><small>ОБЗОР КАНАЛА</small>';
    foreach (['home'=>'Главная','shield'=>'Модерация','chart'=>'Аналитика','music'=>'Музыка','widgets'=>'Виджеты','ad'=>'Реклама'] as $ic=>$v) $nav.='<div class="rail">'.icon($ic).' '.h($v).'</div>';
    return '<div class="demo">'.$nav.'</section><div class="demo-center"><div class="box demo-banner"><small>streops.ru / Анонс канала</small><strong>Вечерний эфир</strong>'.figmaGraphic('wave.svg','banner-wave').'</div><div class="demo-inner">'.$activity.$stream.'</div>'.$music.'</div>'.$chat.'</div>';
}
function landing(?array $u): void {
    $body=publicHeader($u).'<main class="public-main"><section class="hero"><div><h1>Панель для<br>вашего стрима</h1><p>Управляйте чатом, заказами музыки и виджетами OBS из одной панели.</p><div class="actions"><a class="button primary" href="'.($u?'/panel':'/login').'">Открыть STREOPS</a><a class="button" href="#widgets">Посмотреть виджеты</a></div></div><figure class="preview" aria-label="Демонстрация стрим-панели">'.sample().'</figure></section>';
    $body.='<section class="public-section" id="widgets"><h2>Виджеты</h2><div class="cards">';
    foreach (['chat'=>['Чат трансляции','Сообщения зрителей и эмоции Twitch.'],'music'=>['Музыкальный плеер','Текущий трек и очередь заказов.'],'stream'=>['Статус трансляции','Зрители и длительность эфира.']] as $kind=>[$title,$desc]) {
        $body.='<article class="box feature"><div class="widget-preview" aria-hidden="true">'.sample($kind).'</div><h3>'.h($title).'</h3><p>'.h($desc).'</p></article>';
    }
    $body.='</div></section><section class="public-section" id="plans"><h2>Тарифы</h2><p>Выберите, за какой период нужна аналитика и какие инструменты вы хотите<br class="desktop"> использовать в эфире.</p><div class="cards">';
    foreach (PLANS as $i=>[$title,$cost,$sub,$features]) {
        $body.='<article class="box plan '.($i===2?'featured':'').'"><h3>'.h($title).'</h3><p><strong>'.$cost.' ₽</strong> / месяц</p><div class="muted">'.h($sub).'</div><ul>';
        foreach ($features as $feature) $body.='<li>'.h($feature).'</li>';
        $body.='</ul><a class="button '.($i===2?'primary':'').'" href="/plans">Выбрать «'.h($title).'»</a></article>';
    }
    $body.='</div></section><section class="public-section docs-callout" id="documentation"><div><h2>Документация</h2><p>Подключение Twitch, настройка OBS и работа с очередью музыки.</p></div><a class="button" href="/docs">Открыть документацию →</a></section><section class="public-section" id="faq"><h2>Частые вопросы</h2>';
    foreach ([
        'Как подключить Twitch?'=>'Откройте «Интеграции» в настройках кабинета, выберите Twitch и подтвердите доступ для канала.',
        'Как добавить виджет в OBS?'=>'Выпустите ссылку в разделе «Виджеты». Добавьте её в источник «Браузер» в OBS.',
        'Нужно ли обновлять панель вручную?'=>'Открытый кабинет автоматически подгружает события Twitch и уведомления.',
        'Можно ли оплатить тариф?'=>'Оплата станет доступна после подключения кассы и публикации условий.',
    ] as $question=>$answer) $body.='<details class="box"><summary>'.h($question).'</summary><p>'.h($answer).'</p></details>';
    htmlPage('Панель для стрима',$body.'</section></main>'.publicFooter(),'public-site');
}
function infoPage(string $title,string $body,?array $u): void {
    htmlPage($title,publicHeader($u).'<main class="public-main slim"><section class="box content"><h1>'.h($title).'</h1>'.$body.'</section></main>'.publicFooter(),'public-site');
}
function field(string $label,string $name,string $type='text',string $extra=''): string {
    return '<label>'.h($label).'<input required name="'.h($name).'" type="'.h($type).'" '.$extra.'></label>';
}
function actionForm(string $action,string $body,string $class='',string $confirm=''): string {
    global $ch;
    $context=isset($ch['id'])?hidden('context',$ch['id']):'';
    return '<form method="post" action="/panel/action" class="'.h($class).'"'.($confirm?' data-confirm="'.h($confirm).'"':'').'>'.csrf().'<input type="hidden" name="action" value="'.h($action).'">'.$context.$body.'</form>';
}
function btn(string $label,bool $primary=false): string { return '<button class="button'.($primary?' primary':'').'" type="submit">'.h($label).'</button>'; }
function hidden(string $key,mixed $value): string { return '<input type="hidden" name="'.h($key).'" value="'.h($value).'">'; }
function authView(string $path,string $error=''): void {
    $twoFactor=$path==='/two-factor';
    $title=$twoFactor?'Двухфакторная защита':'Вход в STREOPS';
    if ($twoFactor) {
        $form='<form method="post" action="/two-factor">'.csrf().field('Код приложения или резервный код','code','text','autocomplete="one-time-code"').btn('Подтвердить',true).'</form><div class="auth-links"><a href="/login">Вернуться ко входу</a></div>';
    } elseif (twitchLoginReady()) {
        $form='<p>При первом входе STREOPS создаст аккаунт и подключит ваш Twitch-канал.</p><a class="button primary" href="/login/twitch">Войти через Twitch</a>';
    } else {
        $form='<p class="muted">Вход станет доступен после настройки приложения Twitch.</p>';
    }
    htmlPage($title,publicHeader().'<main class="auth-wrap"><section class="box auth-card"><h1>'.$title.'</h1>'.noticeFlash().($error?'<p role="alert" class="error">'.h($error).'</p>':'').$form.'</section></main>'.publicFooter(),'public-site');
}
function paneTitle(string $title,string $desc): string {
    return '<header class="box pane-title"><h1>'.h($title).'</h1><p>'.h($desc).'</p></header>';
}
function notificationPreview(array $u,array $ch,bool $showHistory=true): string {
    $records=sql('SELECT title,body,seen FROM notices WHERE user_id=? ORDER BY id DESC LIMIT 2',[$u['id']])->fetchAll();
    $html='<dialog class="box notification-preview" id="notification-preview" aria-labelledby="notification-title"><div class="section-head"><h2 id="notification-title">Уведомления</h2><form method="dialog">'.btn('Закрыть').'</form></div>';
    foreach ($records as $entry) {
        $html.='<div class="rail"><b>'.($entry['seen']?'':'● ').h($entry['title']).'</b><small>'.h($entry['body']).'</small></div>';
    }
    if (!$records) $html.='<p class="empty">Уведомлений пока нет.</p>';
    $html.='<div class="actions">';
    if ($showHistory) $html.='<a class="button" href="/panel/notifications">Все уведомления</a>';
    if ($records && allowed($ch,'owner')) $html.=actionForm('seen',hidden('id','all').btn('Отметить прочитанными'));
    return $html.'</div></dialog>';
}
function shell(array $u,string $path,string $title,string $main,string $aside=''): void {
    global $ch;
    $count=(int)row('SELECT COUNT(*) c FROM notices WHERE user_id=? AND seen IS NULL',[$u['id']])['c'];
    $groups=[
        'Обзор канала'=>['/panel'=>['home','Главная'],'/panel/moderation'=>['shield','Модерация'],'/panel/analytics'=>['chart','Аналитика']],
        'Инструменты'=>['/panel/music'=>['music','Музыка'],'/panel/widgets'=>['widgets','Виджеты'],'/panel/ads'=>['ad','Реклама']],
    ];
    $mod=in_array($path,['/panel/moderation','/panel/rules'],true);
    $navIcon=static fn(string $name)=>$mod?figmaGraphic('mod/'.$name.'.svg','mod-icon'):icon($name);
    $logo=$mod?str_replace('figma/mark.svg','figma/mod/mark.svg',brand()):brand();
    if ($path==='/panel/music') {
        $names=['home'=>'img2','shield'=>'imgShield','chart'=>'img3','music'=>'img4','widgets'=>'img5','ad'=>'img6','settings'=>'imgSettings','bell'=>'img9','collapse'=>'imgClose'];
        $navIcon=static fn(string $name)=>musicGlyph($names[$name]);
        $logo=str_replace('/assets/figma/mark.svg','/assets/music/imgStreops.svg',brand());
    }
    $nav='<aside class="box sidebar"><header>'.$logo.'<button id="sidebar-toggle" class="icon-button" type="button" aria-label="Свернуть меню" aria-expanded="true">'.$navIcon('collapse').'</button></header><nav aria-label="Кабинет">';
    foreach ($groups as $label=>$pages) {
        $nav.='<small class="group-title">'.h($label).'</small>';
        foreach ($pages as $route=>[$ic,$text]) {
            $permission=match($route) { '/panel','/panel/team'=>null, '/panel/moderation'=>'moderation', '/panel/analytics'=>'analytics',default=>'owner' };
            if ($permission && isset($ch) && !allowed($ch,$permission)) continue;
            $nav.='<a class="nav-link'.($route===$path?' active':'').'" '.($route===$path?'aria-current="page"':'').' title="'.h($text).'" href="'.$route.'">'.$navIcon($ic).'<span>'.h($text).'</span></a>';
        }
    }
    $teamHome=$path==='/panel' && isset($ch) && !allowed($ch,'owner');
    $profileAction=$teamHome
        ?'<a class="icon-button" title="Сменить канал" aria-label="Сменить канал" href="/panel/team">'.icon('link').'</a>'
        :'<a class="icon-button" title="Настройки" aria-label="Настройки" href="/panel/settings">'.$navIcon('settings').'</a>';
    $nav.='<a class="nav-link" href="/docs" target="_blank" rel="noopener" title="Документация в новой вкладке"><b aria-hidden="true">?</b><span>Документация</span></a></nav><div class="side-bottom"><button class="button notice-link" type="button" data-open-dialog="notification-preview" aria-label="Уведомления">'.$navIcon('bell').'<span>Уведомления</span> <b id="unread">'.$count.'</b></button><div class="profile"><div class="avatar">'.h(mb_strtoupper(mb_substr($u['name'],0,2))).'</div><a class="profile-text" href="/panel/team"><b>'.h($u['name']).'</b><small>'.($teamHome?'Сменить канал':'Мой канал').'</small></a>'.$profileAction.'</div></div></aside>';
    $nav.=notificationPreview($u,$ch??[],!$teamHome);
    if (isset($ch) && allowed($ch,'moderation')) {
        $nav.='<dialog class="box viewer-dialog" id="viewer-dialog" aria-label="Карточка зрителя"><div id="viewer-slot"></div></dialog>';
    }
    $footer=$path==='/panel/settings'?'<footer class="box panel-footer"><a href="/docs">Документация</a><a href="/legal/payment">Условия оплаты</a><a href="/legal/privacy">Конфиденциальность</a><a href="/legal/terms">Пользовательское соглашение</a></footer>':'';
    $pageClass=match($path){'/panel'=>'dashboard-home','/panel/settings'=>'dashboard-settings','/panel/moderation','/panel/rules'=>'dashboard-moderation','/panel/music'=>'dashboard-music','/panel/widgets'=>'dashboard-widgets',default=>''};
    htmlPage($title,'<div class="dashboard '.h($pageClass).($aside?' has-aside':'').'">'.$nav.'<main class="panel-main">'.noticeFlash().$main.$footer.'</main>'.($aside?'<aside class="panel-aside">'.$aside.'</aside>':'').'</div>','panel',$mod,$path==='/panel/music',$path==='/panel');
}
