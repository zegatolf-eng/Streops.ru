<?php
declare(strict_types=1);

const DOCS=[
    'twitch'=>['Подключение Twitch','Откройте настройки → Интеграции → Twitch. Выберите аккаунт владельца канала и подтвердите разрешения. После подключения планировщик зарегистрирует подписки. Новые сообщения появятся в панели после доставки EventSub.'],
    'obs'=>['Настройка OBS','В кабинете откройте «Виджеты» и выпустите ссылку для нужного виджета. В OBS добавьте источник «Браузер», вставьте ссылку и задайте размеры. При утечке ссылки отзовите её и выпустите новую.'],
    'music'=>['Очередь музыки','Откройте «Музыка», введите название и ссылку на видео YouTube или трек Яндекс Музыки. YouTube открывается в официальном плеере. Ссылки Яндекс Музыки остаются на ручной проверке.'],
    'analytics'=>['Источники аналитики','STREOPS учитывает события Twitch, полученные после подключения канала. Время трансляции вычисляется по событиям начала и окончания эфира. В статистике используются UTC и заданный часовой пояс канала.'],
];
const LEGAL=['terms'=>'Пользовательское соглашение','privacy'=>'Конфиденциальность','payment'=>'Условия оплаты и возврата','invites'=>'Правила приглашений'];
const PLANS=[
    ['Старт',100,'Для первых эфиров',['Аналитика за 7 дней','Чат и базовая модерация','Виджеты для OBS']],
    ['Плюс',200,'Для регулярных эфиров',['Аналитика за 30 дней','Всё из тарифа «Старт»','Заказ музыки зрителями','Анонсы эфиров в Telegram и Discord']],
    ['Про',300,'Для развития канала',['Аналитика за 3 месяца','Всё из тарифа «Плюс»','Графики подписок, донатов и фоллоу по периодам']],
];
function icon(string $name): string {
    $paths=[
        'home'=>'<path d="M3 10 12 3l9 7v10h-6v-6H9v6H3z"/>',
        'shield'=>'<path d="m12 3 8 3v6c0 5-5 8-8 9-3-1-8-4-8-9V6z"/><path d="m9 12 2 2 4-4"/>',
        'chart'=>'<path d="M3 3v18h18M8 16v-5m5 5V7m5 9V5"/>',
        'music'=>'<path d="M9 18V5l11-2v13M9 17c-5-3-8 5-3 4 2 0 3-1 3-3m11-3c-5-3-8 5-3 4 2 0 3-1 3-3"/>',
        'widgets'=>'<rect x="3" y="3" width="6" height="6" rx="1"/><rect x="15" y="3" width="6" height="6" rx="1"/><rect x="3" y="15" width="6" height="6" rx="1"/><rect x="15" y="15" width="6" height="6" rx="1"/>',
        'ad'=>'<path d="M3 10v5h5l12 5V5L8 10zm5 5 2 5h3"/>',
        'bell'=>'<path d="M5 16h14l-2-3V9a5 5 0 0 0-10 0v4zm5 3a2 2 0 0 0 4 0"/>',
        'settings'=>'<circle cx="12" cy="12" r="3"/><path d="m9 3-1 3-3 1-2 3 2 2-1 3 2 3h3l2 3 3-1 1-3 3-1 2-3-2-2 1-3-2-3h-3l-2-2z"/>',
        'collapse'=>'<path d="M17 4v16M12 6l-6 6 6 6"/>',
        'twitch'=>'<path d="M4 3h16v12l-5 5h-5l-3 3v-3H4zm6 5v6m5-6v6"/>',
        'link'=>'<path d="m10 14 4-4m-6 7-2 2a4 4 0 0 1-5-5l5-5a4 4 0 0 1 5 0m2 6a4 4 0 0 0 5 0l5-5a4 4 0 0 0-5-5l-2 2"/>',
    ];
    return '<svg class="icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'.($paths[$name]??'').'</svg>';
}
function brand(): string { return '<a class="brand" href="/"><span class="brand-icon" aria-hidden="true"></span><strong>streops.ru</strong></a>'; }
function htmlPage(string $title,string $body,string $class=''): void {
    echo '<!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="description" content="Панель управления Twitch-стримом, чатом, модерацией и виджетами OBS"><title>'.h($title).' · STREOPS</title><link rel="stylesheet" href="/assets/fonts.css"><link rel="stylesheet" href="/assets/site.v1.css"><script src="/assets/site.v1.js" defer></script></head><body class="'.h($class).'">'.$body.'</body></html>';
}
function publicHeader(?array $u=null): string {
    return '<header class="site-header">'.brand().'<nav aria-label="Сайт"><a href="/#widgets">Виджеты</a><a href="/#plans">Тарифы</a><a href="/docs">Документация</a><a href="/#faq">Частые вопросы</a></nav><a class="button" href="'.($u?'/panel':'/login').'">'.($u?'Кабинет':'Войти').'</a></header>';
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
    $chat.='<div class="rail demo-message">Отправить сообщение</div></section>';
    $stream='<section class="box demo-stream"><b>Трансляция</b><small>Подключенные площадки</small><div class="metrics"><div class="rail"><small>Сейчас смотрят</small><strong>1 284</strong></div><div class="rail"><small>Длительность эфира</small><strong>02:47:18</strong></div></div><div class="rail">Бот <span>Включён ●</span></div><div class="rail">'.icon('twitch').' Twitch <span>942</span></div><div class="rail"> Kick <span>218</span></div><div class="rail"> VK Видео <span>124</span></div></section>';
    $music='<section class="box demo-music"><div class="cover" aria-hidden="true">♪</div><div><small>NORTHLINE</small><strong>Night Drive</strong><small>After Hours · 2026</small><div class="demo-progress"></div><div>⤨　 ⏮　 ▮▮　 ⏭　 ⟳</div></div><div class="demo-queue"><b>Далее в очереди</b><div class="rail">Soft Focus</div><div class="rail">Blue Hour</div><div class="rail">Last Light</div></div></section>';
    if ($type==='chat') return $chat;
    if ($type==='stream') return $stream;
    if ($type==='music') return $music;
    $activity='<section class="box"><b>Последние действия</b><small>Обновлено сейчас</small>';
    foreach (['luna_cat · донат','pixel_soul · подписка','spam_bot · бан','neonfox · донат','mira_wave · продление','slow_mode · мут'] as $v) $activity.='<div class="rail">'.h($v).'</div>';
    $activity.='</section>';
    $nav='<section class="box demo-nav"><div class="demo-brand"><span class="brand-icon"></span> streops.ru</div><small>ОБЗОР КАНАЛА</small>';
    foreach (['home'=>'Главная','shield'=>'Модерация','chart'=>'Аналитика','music'=>'Музыка','widgets'=>'Виджеты','ad'=>'Реклама'] as $ic=>$v) $nav.='<div class="rail">'.icon($ic).' '.h($v).'</div>';
    return '<div class="demo">'.$nav.'</section><div class="demo-center"><div class="box demo-banner"><small>streops.ru / Анонс канала</small><strong>Вечерний эфир</strong><svg viewBox="0 0 500 105" preserveAspectRatio="none" aria-hidden="true"><path fill="#e8e6df" d="M0,75 Q42,125 130,33 T275,56 T500,38 L500,66 Q460,26 402,83 T280,66 T160,25 T0,105Z"/></svg></div><div class="demo-inner">'.$activity.$stream.'</div>'.$music.'</div>'.$chat.'</div>';
}
function landing(?array $u): void {
    $body=publicHeader($u).'<main class="public-main"><section class="hero"><div><h1>Панель для<br>вашего стрима</h1><p>Управляйте чатом, заказами музыки и виджетами OBS из одной панели.</p><div class="actions"><a class="button primary" href="'.($u?'/panel':'/register').'">Открыть STREOPS</a><a class="button" href="#widgets">Посмотреть виджеты</a></div></div><figure class="preview" aria-label="Демонстрация стрим-панели">'.sample().'</figure></section>';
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
    $titles=['/login'=>'Вход','/register'=>'Регистрация','/forgot'=>'Восстановление пароля','/resend'=>'Подтверждение почты','/reset'=>'Новый пароль','/verify'=>'Подтверждение почты','/email-confirm'=>'Подтверждение адреса','/two-factor'=>'Двухфакторная защита'];
    $title=$titles[$path];
    $form='<form method="post" action="'.h($path).'">'.csrf();
    if ($path==='/register') $form.=field('Имя канала','name','text','maxlength="40" autocomplete="nickname"');
    if (in_array($path,['/login','/register','/forgot','/resend'],true)) $form.=field('Электронная почта','email','email','maxlength="254" autocomplete="email"');
    if (in_array($path,['/login','/register','/reset'],true)) $form.=field('Пароль','password','password','autocomplete="'.($path==='/login'?'current-password':'new-password').'"'.($path==='/login'?'':' minlength="12"'));
    if ($path==='/two-factor') $form.=field('Код приложения или резервный код','code','text','autocomplete="one-time-code"');
    if (in_array($path,['/verify','/email-confirm','/reset'],true)) $form.=hidden('token',query('token')?:post('token'));
    if ($path==='/register' && !mailReady()) $form.='<p class="muted">Регистрация откроется после настройки отправки писем.</p>';
    $form.=btn(match($path){'/login'=>'Войти','/register'=>'Создать аккаунт','/forgot','/resend'=>'Отправить письмо',default=>'Подтвердить'},true).'</form>';
    $links=match($path){
        '/login'=>'<a href="/register">Создать аккаунт</a><a href="/forgot">Забыли пароль?</a><a href="/resend">Повторить письмо</a>',
        default=>'<a href="/login">Вернуться ко входу</a>',
    };
    htmlPage($title,publicHeader().'<main class="auth-wrap"><section class="box auth-card"><h1>'.$title.'</h1>'.noticeFlash().($error?'<p role="alert" class="error">'.h($error).'</p>':'').$form.'<div class="auth-links">'.$links.'</div></section></main>'.publicFooter(),'public-site');
}
function paneTitle(string $title,string $desc): string {
    return '<header class="box pane-title"><h1>'.h($title).'</h1><p>'.h($desc).'</p></header>';
}
function shell(array $u,string $path,string $title,string $main,string $aside=''): void {
    global $ch;
    $count=(int)row('SELECT COUNT(*) c FROM notices WHERE user_id=? AND seen IS NULL',[$u['id']])['c'];
    $groups=[
        'Обзор канала'=>['/panel'=>['home','Главная'],'/panel/moderation'=>['shield','Модерация'],'/panel/analytics'=>['chart','Аналитика']],
        'Инструменты'=>['/panel/music'=>['music','Музыка'],'/panel/widgets'=>['widgets','Виджеты'],'/panel/ads'=>['ad','Реклама'],'/panel/team'=>['settings','Команда']],
    ];
    $nav='<aside class="box sidebar"><header>'.brand().'<button id="sidebar-toggle" class="icon-button" type="button" aria-label="Свернуть меню" aria-expanded="true">'.icon('collapse').'</button></header><nav aria-label="Кабинет">';
    foreach ($groups as $label=>$pages) {
        $nav.='<small class="group-title">'.h($label).'</small>';
        foreach ($pages as $route=>[$ic,$text]) {
            $permission=match($route) { '/panel','/panel/team'=>null, '/panel/moderation'=>'moderation', '/panel/analytics'=>'analytics',default=>'owner' };
            if ($permission && isset($ch) && !allowed($ch,$permission)) continue;
            $nav.='<a class="nav-link'.($route===$path?' active':'').'" '.($route===$path?'aria-current="page"':'').' title="'.h($text).'" href="'.$route.'">'.icon($ic).'<span>'.h($text).'</span></a>';
        }
    }
    $nav.='</nav><div class="side-bottom"><a class="button notice-link" href="/panel/notifications" aria-label="Уведомления">'.icon('bell').'<span>Уведомления</span> <b id="unread">'.$count.'</b></a><div class="profile"><div class="avatar">'.h(mb_strtoupper(mb_substr($u['name'],0,2))).'</div><div class="profile-text"><b>'.h($u['name']).'</b><small>Мой канал</small></div><a class="icon-button" title="Настройки" aria-label="Настройки" href="/panel/settings">'.icon('settings').'</a></div></div></aside>';
    htmlPage($title,'<div class="dashboard'.($aside?' has-aside':'').'">'.$nav.'<main class="panel-main">'.noticeFlash().$main.'</main>'.($aside?'<aside class="panel-aside">'.$aside.'</aside>':'').'</div>','panel');
}
