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
function studioIcon(string $name): string {
    $paths=[
        'home'=>'<rect x="3" y="3" width="7" height="7" rx="1.4"/><rect x="14" y="3" width="7" height="7" rx="1.4"/><rect x="3" y="14" width="7" height="7" rx="1.4"/><rect x="14" y="14" width="7" height="7" rx="1.4"/>',
        'shield'=>'<path d="M12 3 4 6v6c0 5 4 8 8 10 4-2 8-5 8-10V6z"/><path d="m8 12 3 3 5-6"/>',
        'chart'=>'<path d="M4 19h16M6 15V9m6 6V4m6 11v-5"/>',
        'music'=>'<path d="M9 18V5l12-2v13M9 9l12-2"/><ellipse cx="6" cy="18" rx="3" ry="2.5"/><ellipse cx="18" cy="16" rx="3" ry="2.5"/>',
        'widgets'=>'<rect x="3" y="3" width="18" height="18" rx="3"/><path d="M3 10h18M10 10v11"/>',
        'events'=>'<path d="M4 6h16M4 12h16M4 18h16"/><circle cx="4" cy="6" r="1"/><circle cx="4" cy="12" r="1"/><circle cx="4" cy="18" r="1"/>',
        'team'=>'<circle cx="9" cy="8" r="3"/><path d="M3 20v-2a6 6 0 0 1 12 0v2M16 5a3 3 0 1 1 0 6m2 3c2 1 3 2 3 5v1"/>',
        'settings'=>'<circle cx="12" cy="12" r="3"/><path d="M12 2v3m0 14v3M2 12h3m14 0h3M5 5l2 2m10 10 2 2M5 19l2-2M17 7l2-2"/><circle cx="12" cy="12" r="7"/>',
        'bell'=>'<path d="M5 17h14l-2-3V9a5 5 0 0 0-10 0v5zm5 3h4"/>',
        'collapse'=>'<rect x="3" y="4" width="18" height="16" rx="2"/><path d="M9 4v16m7-11-3 3 3 3"/>',
        'search'=>'<circle cx="10.5" cy="10.5" r="6.5"/><path d="m16 16 5 5"/>',
        'link'=>'<path d="m10 14 4-4m-7 5-2 2a4 4 0 0 0 6 6l5-5m-8-5 5-5a4 4 0 0 1 6 6l-2 2" transform="translate(0 -2)"/>',
        'docs'=>'<rect x="5" y="3" width="14" height="18" rx="2"/><path d="M9 8h6M9 12h6M9 16h4"/>',
    ];
    return '<svg class="studio-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'.($paths[$name]??'').'</svg>';
}
function brand(bool $public=false): string {
    return '<a class="brand" href="/" aria-label="Streops — главная"><span class="brand-icon" aria-hidden="true"><svg viewBox="0 0 48 48" fill="currentColor"><path d="M47 4 18 26H1L28 4ZM1 44l29-22h17L20 44Z"/></svg></span><strong>Streops</strong></a>';
}
function htmlPage(string $title,string $body,string $class='',bool $moderation=false,bool $music=false,bool $home=false): void {
    echo '<!doctype html><html lang="ru"><head><meta charset="utf-8"><link rel="icon" href="/assets/studio-mark.svg" type="image/svg+xml"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="description" content="Панель управления Twitch-стримом, чатом, модерацией и виджетами OBS"><title>'.h($title).' · STREOPS</title><link rel="stylesheet" href="/assets/fonts.css?v=120"><link rel="stylesheet" href="/assets/site.v5.css?v=1330">'.($music?'<link rel="stylesheet" href="/assets/music/page.css?v=1812"><script defer src="/assets/music/artist-picker.v1.js?v=1335"></script><script defer src="/assets/music/player.v3.js?v=1813"></script><script defer src="/assets/music/navigation.js?v=1330"></script><script defer src="/assets/music/listen.v1.js?v=1330"></script>':'').($moderation?'<link rel="stylesheet" href="/assets/moderation.v1.css">':'').'<link rel="stylesheet" href="/assets/chat.v1.css?v=151"><script defer src="/assets/chat.v1.js?v=151"></script><script defer src="/assets/plus.v1.js?v=132"></script><script src="/assets/site.v4.js?v='.($class==='widget'?OBS_REVISION:'1813').'" defer></script><link rel="stylesheet" href="/assets/ops-v1.css">'.($home?'<link rel="stylesheet" href="/assets/dashboard.v1.css">':'').'<link rel="stylesheet" href="/assets/studio-system.v1.css?v=1"><script defer src="/assets/studio-nav.v1.js?v=1"></script><link rel="stylesheet" href="/assets/air.css"><link rel="stylesheet" href="/assets/signal-v1.css"><script defer src="/assets/air.js"></script>'.'<link rel="stylesheet" href="/assets/work22.css?v=25"><script defer src="/assets/work22.js?v=25"></script>'.'</head><body class="'.h($class).'">'.($class==='widget'?'':opsBanner()).$body.'</body></html>';
}
function publicHeader(?array $u=null): string {
    return '<header class="site-header">'.brand(true).'<nav aria-label="Сайт"><a href="/#features">Инструменты</a><a href="/#how">Как это работает</a><a href="/#plans">Тарифы</a><a href="/docs">Документация</a><a href="/#faq">Частые вопросы</a></nav><a class="button" href="'.($u?'/panel':'/login').'">'.($u?'Кабинет':'Войти').'</a></header>';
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
    $title=$twoFactor?'Двухфакторная защита':'Твой стрим. Твои правила.';
    if ($twoFactor) {
        $form='<form method="post" action="/two-factor">'.csrf().field('Код приложения или резервный код','code','text','autocomplete="one-time-code"').btn('Подтвердить',true).'</form><div class="auth-links"><a href="/login">Вернуться ко входу</a></div>';
    } elseif (twitchLoginReady()) {
        $form='<p>Подключите Twitch, чтобы управлять эфиром, чатом и музыкой в одном месте.</p><a class="button primary studio-login" href="/login/twitch">'.icon('twitch').' Войти через Twitch</a><small>При первом входе будет создан аккаунт Streops. Авторизация проходит на стороне Twitch.</small>';
    } else {
        $form='<p class="muted">Вход через Twitch временно недоступен. Вы можете войти по почте.</p>';
    }
    if(!$twoFactor){
        $form.='<form class="stack email-login" action="/login" method="post">'.csrf().field('Почта','email','email','autocomplete="email"').field('Пароль','password','password','autocomplete="current-password"').btn('Войти по почте',true).'</form><div class="auth-links"><a href="/register">Создать аккаунт</a><a href="/forgot">Забыли пароль?</a><a href="/resend">Повторить письмо</a></div>';
    }
    htmlPage($title,publicHeader().'<main class="auth-wrap"><section class="box auth-card"><div class="air-label">Личный кабинет</div><h1>'.$title.'</h1>'.noticeFlash().($error?'<p role="alert" class="error">'.h($error).'</p>':'').$form.'</section></main>'.publicFooter(),'public-site auth-page');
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
        'Трансляция'=>['/panel'=>['home','Главная',null],'/panel/moderation'=>['shield','Модерация','moderation'],'/panel/analytics'=>['chart','Аналитика','analytics'],'/panel/events'=>['events','История событий','analytics']],
        'Инструменты'=>['/panel/music'=>['music','Музыка','owner'],'/panel/widgets'=>['widgets','Виджеты','owner'],'/panel/announcements'=>['bell','Анонсы','owner']],
        'Управление'=>['/panel/team'=>['team','Команда',null],'/panel/settings'=>['settings','Настройки','owner']],
    ];
    $mod=in_array($path,['/panel/moderation','/panel/rules'],true);
    $navIcon=static fn(string $name)=>studioIcon($name);
    $logo=brand();
    $owner=allowed($ch,'owner');
    $routes=[];
    $teamHome=!$owner;
    $links=$profile='';
    foreach ($groups as $label=>$pages) {
        foreach ($pages as $route=>[$ic,$text,$permission]) {
            if ($permission && !allowed($ch,$permission)) continue;
            $active=$route===$path||($route==='/panel/moderation'&&in_array($path,['/panel/rules','/panel/viewer'],true));
            $routes[$route]=[$ic,$text];
            $link='<a '.($active?'aria-current="page"':'').' aria-label="'.h($text).'" title="'.h($text).'" href="'.$route.'">'.$navIcon($ic).'<span>'.h($text).'</span></a>';
            if ($label==='Управление'||$ic==='events') $profile.=$link;
            else $links.=$link;
        }
    }
    $profile.='<a href="/docs">'.studioIcon('docs').'Документация</a>';
    if ($owner) $profile.='<a href="/panel/settings?tab=integrations">'.studioIcon('link').'Интеграции</a>';
    $nav='<header class="airbar">'.$logo.'<nav aria-label="Рабочее пространство">'.$links.'</nav><div class="air-tools">'.
        '<button id="sidebar-toggle" type="button" aria-label="Свернуть меню" aria-expanded="true">'.studioIcon('collapse').'</button>'.
        '<button id="studio-search-open" type="button" title="Поиск разделов · Ctrl K" aria-label="Поиск разделов">'.studioIcon('search').'</button>'.
        '<button type="button" data-open-dialog="notification-preview" aria-label="Уведомления">'.studioIcon('bell').'<b id="unread">'.$count.'</b></button>'.
        '<details class="air-account"><summary aria-label="Меню аккаунта"><b>'.h(mb_strtoupper(mb_substr($u['name'],0,2))).'</b><span>'.h($u['name']).'</span><svg width="14" height="14" viewBox="0 0 14 14" aria-hidden="true"><path d="m3 5 4 4 4-4" fill="none" stroke="currentColor" stroke-width="1.5"/></svg></summary>'.
        '<div><small>'.($teamHome?'Сменить канал':'Мой канал').' · '.h(!empty($ch['twitch_login'])?'@'.$ch['twitch_login']:'Twitch не подключён').'</small>'.$profile.
        '<label class="scale-choice">Масштаб<select id="ui-scale" aria-label="Масштаб кабинета"><option value="80">80%</option><option value="90">90%</option><option value="100">100%</option></select></label>'.actionForm('logout',btn('Выйти из аккаунта')).'</div></details></div></header>';
    $nav.='<dialog class="box studio-route-dialog" id="studio-route-dialog" aria-labelledby="studio-route-title"><div class="section-head"><h2 id="studio-route-title">Поиск по кабинету</h2><form method="dialog">'.btn('Закрыть').'</form></div><label for="studio-route-query">Название раздела</label><input id="studio-route-query" type="search" placeholder="Например, музыка" autocomplete="off"><div id="studio-route-results">';
    foreach ($routes as $route=>[$ic,$text]) $nav.='<a class="studio-route-result" href="'.$route.'">'.$navIcon($ic).'<span>'.h($text).'</span><span aria-hidden="true">→</span></a>';
    $nav.='<a class="studio-route-result" href="/docs">'.$navIcon('docs').'<span>Документация</span><span aria-hidden="true">→</span></a></div><p id="studio-route-empty" class="muted" hidden>Раздел не найден.</p></dialog>';
    $nav.=notificationPreview($u,$ch??[],!$teamHome);
    if (isset($ch) && allowed($ch,'moderation')) {
        $nav.='<dialog class="box viewer-dialog" id="viewer-dialog" aria-label="Карточка зрителя"><div id="viewer-slot"></div></dialog>';
    }
    $footer=$path==='/panel/settings'?'<footer class="box panel-footer"><a href="/docs">Документация</a><a href="/legal/payment">Условия оплаты</a><a href="/legal/privacy">Конфиденциальность</a><a href="/legal/terms">Пользовательское соглашение</a></footer>':'';
    $pageClass=match($path){'/panel'=>'dashboard-home','/panel/settings'=>'dashboard-settings','/panel/moderation','/panel/rules'=>'dashboard-moderation','/panel/music'=>'dashboard-music','/panel/widgets'=>'dashboard-widgets',default=>''};
    htmlPage($title,'<div class="dashboard '.h($pageClass).($aside?' has-aside':'').'">'.$nav.'<main class="panel-main">'.noticeFlash().$main.$footer.'</main>'.($aside?'<aside class="panel-aside">'.$aside.'</aside>':'').'</div>','panel',$mod,$path==='/panel/music',$path==='/panel');
}
