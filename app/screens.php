<?php
declare(strict_types=1);

const EVENT_NAMES=[
    'stream.online'=>'Начало эфира','stream.offline'=>'Окончание эфира','channel.follow'=>'Новый фолловер',
    'channel.subscribe'=>'Подписка','channel.subscription.message'=>'Сообщение подписчика','channel.ban'=>'Бан или тайм-аут',
    'channel.chat.message_delete'=>'Удаление сообщения','automod.decision'=>'Решение AutoMod','local.note'=>'Заметка команды',
    'local.timeout'=>'Тайм-аут','local.ban'=>'Бан','local.warning'=>'Предупреждение','local.vip'=>'VIP','local.moderator'=>'Модератор',
];
function emptyText(string $text): string { return '<p class="empty">'.h($text).'</p>'; }
function eventRows(array $entries,array $u): string {
    $html='';
    foreach ($entries as $e) {
        $event=data($e['data']);
        $text=$event['message']['text']??$event['reason']??$event['decision']??'';
        $html.='<div class="event-row"><div><b>'.h(EVENT_NAMES[$e['kind']]??($e['kind']==='channel.chat.message'?'Сообщение':$e['kind'])).'</b>'.($e['actor']?' · '.h($e['actor']):'').($text?'<small>'.h($text).'</small>':'').'</div><small>'.h(displayTime($e['created'],$u['timezone'])).'</small></div>';
    }
    return $html;
}
function streamInner(array $ch): string {
    $stream=data($ch['stream_json']);
    $connected=$ch['twitch_id']!==null;
    $status=$stream?'В эфире':($connected?($ch['stream_checked']?'Вне эфира':'Ожидание Twitch'):'Twitch не подключён');
    if ($ch['stream_checked'] && strtotime($ch['stream_checked'])<time()-180) $status.=' · данные устарели';
    return '<div class="section-head"><div><h2>Трансляция</h2><p>'.($connected?'@'.h($ch['twitch_login']):'Подключённые площадки').'</p></div><small>● '.h($status).'</small></div><div class="metrics"><div class="rail"><small>Сейчас смотрят</small><strong>'.h(isset($stream['viewer_count'])?number_format($stream['viewer_count'],0,',',' '):'—').'</strong></div><div class="rail"><small>Длительность эфира</small><strong id="duration" data-start="'.h($stream['started_at']??'').'">—</strong></div></div><p class="tiny-title">Платформы</p><div class="event-row"><div>'.icon('twitch').' Twitch</div><small>'.h($status).'</small></div><a class="subtle-link" href="/panel/settings?tab=integrations">Управление трансляцией →</a>';
}
function homeScreen(array $u,array $ch): array {
    $chat='';
    $emotes=emoteMap($ch);
    foreach (array_reverse(visibleChat($ch)) as $entry) $chat.=chatLine($entry,$u,false,$emotes);
    $side='<section class="box live-chat" id="chat"><div class="section-head"><div><h2>'.icon('twitch').' Чат трансляции</h2><p>'.($ch['twitch_login']?'@'.h($ch['twitch_login']):'Twitch').'</p></div><a class="icon-button" title="Интеграции" aria-label="Интеграции чата" href="/panel/settings?tab=integrations">'.icon('settings').'</a></div><div id="chat-lines" class="chat-lines" aria-live="polite">'.($chat?:emptyText($ch['twitch_id']?'Новые сообщения появятся здесь.':'Подключите Twitch, чтобы получать сообщения.')).'</div>';
    $side.='<label class="check chat-preference"><input id="mute-ordinary" type="checkbox"> Приглушить обычные сообщения</label>';
    $side.= $ch['twitch_id']&&allowed($ch,'chat')?emotePicker($ch).actionForm('chat',field('Сообщение','message','text','maxlength="500" placeholder="Отправить сообщение"').btn('Отправить',true),'chat-form'):(isset($ch['permissions'])?'':'<a class="button primary" href="/panel/settings?tab=integrations">Подключить Twitch</a>');
    $side.='</section>';
    $activity=recentActivity($u,$ch);
    $main='<div class="box stream-banner"><small>streops.ru / Анонс канала</small><h1>'.h(data($ch['stream_json'])['title']??$u['name']).'</h1><svg viewBox="0 0 500 105" preserveAspectRatio="none" aria-hidden="true"><path fill="#e8e6df" d="M0,75 Q42,125 130,33 T275,56 T500,38 L500,66 Q460,26 402,83 T280,66 T160,25 T0,105Z"/></svg></div>';
    $main.='<div class="stream-grid"><section class="box content"><h2>Последние действия</h2><div id="activity">'.$activity.'</div><a class="subtle-link" href="/panel/events">Вся история →</a></section><section class="box content" id="stream-status">'.streamInner($ch).'</section></div>';
    $main.='<section class="box content music-summary"><div class="cover" aria-hidden="true">♪</div><div><h2>Музыкальная очередь</h2>';
    $playing=row("SELECT title FROM tracks WHERE channel_id=? AND status='playing'",[$ch['id']]);
    $main.='<p>'.h($playing['title']??'Сейчас ничего не играет.').'</p><a class="button" href="/panel/music">Открыть очередь →</a></div></section>';
    return [$main,$side];
}
function recentActivity(array $u,array $ch): string {
    return eventRows(sql("SELECT * FROM events WHERE channel_id=? AND kind NOT IN ('channel.chat.message','automod.message.hold','automod.message.update') ORDER BY id DESC LIMIT 8",[$ch['id']])->fetchAll(),$u)?:emptyText('Событий пока нет.');
}
function moderationScreen(array $u,array $ch): array {
    $main=paneTitle('Модерация','Правила чата и действия при нарушениях').'<section class="rule-panel"><h2>Режимы автомодерации</h2><p>Правила отмечают опубликованные сообщения для проверки.</p>';
    foreach (RULES as $key=>[$title,$desc]) {
        $rule=pref($ch,'rule.'.$key);
        $main.='<div class="box rule-row"><div><h3>'.h($title).'</h3><p>'.h($desc).'</p></div><small>'.(empty($rule)?'Нужна настройка':(!empty($rule['enabled'])?'Включено':'Выключено')).'</small><a class="button" href="/panel/rules?rule='.$key.'">Настроить</a><a class="button primary" href="/panel/rules?rule='.$key.'">'.(!empty($rule['enabled'])?'Изменить':'Включить').'</a></div>';
    }
    return [$main.'</section>','<section class="box content"><h2>Модерация чата</h2><div id="mod-live">'.moderationInner($u,$ch).'</div></section>'];
}
function moderationInner(array $u,array $ch): string {
    $side='<h3>Сообщения на проверке</h3><p class="muted">Twitch AutoMod</p>';
    $holds=sql("SELECT e.* FROM events e WHERE e.channel_id=? AND e.kind='automod.message.hold' AND e.created>UTC_TIMESTAMP()-INTERVAL 30 MINUTE AND NOT EXISTS (
        SELECT 1 FROM events d WHERE d.channel_id=e.channel_id AND d.provider_id=e.provider_id AND d.kind IN ('automod.message.update','automod.decision')
    ) ORDER BY e.id DESC LIMIT 30",[$ch['id']])->fetchAll();
    if (!$holds) $side.=emptyText('Очередь пуста.');
    foreach ($holds as $e) {
        $event=data($e['data']);
        $side.='<article class="rail review"><b>'.h($e['actor']??'Зритель').'</b><p>'.h($event['message']['text']??'').'</p><div class="actions">';
        foreach (['ALLOW'=>'Подтвердить','DENY'=>'Отклонить'] as $choice=>$label) {
            $side.=actionForm('automod',hidden('id',$e['provider_id']).hidden('choice',$choice).btn($label,$choice==='ALLOW'));
        }
        $side.='</div></article>';
    }
    $flagged=eventList($ch,0,'local.rule',0,12);
    $side.='<h3>Отмечено правилами STREOPS</h3>';
    foreach ($flagged as $record) {
        $v=data($record['data']);
        $side.='<div class="rail review"><a href="/panel/viewer?id='.h($record['actor_id']).'">'.h($record['actor']??'Зритель').'</a><p>'.h($v['text']??'').'</p><small>'.h(RULES[$v['rule']??''][0]??'').'</small></div>';
    }
    if (!$flagged) $side.=emptyText('Отметок пока нет.');
    $events=sql("SELECT * FROM events WHERE channel_id=? AND (kind IN ('channel.ban','channel.chat.message_delete','automod.decision') OR (kind LIKE 'local.%' AND kind<>'local.rule')) ORDER BY id DESC LIMIT 20",[$ch['id']])->fetchAll();
    return $side.'<h3>Действия модерации</h3>'.(eventRows($events,$u)?:emptyText('Действий пока нет.'));
}
function ruleScreen(array $ch): string {
    $key=query('rule');
    if (!isset(RULES[$key])) throw new UserError('Правило не найдено.');
    $object=pref($ch,'rule.'.$key);
    $body='<section class="box content settings-form"><p>Действие: отметить сообщение в ленте модерации.</p>'.actionForm('rule-save',
        hidden('rule',$key).'<label class="check"><input type="checkbox" name="enabled" value="1" '.(!empty($object['enabled'])?'checked':'').'> Включить правило</label>'.
        field('Порог для эмоций или капса','threshold','number','min="2" max="100" value="'.h($object['threshold']??($key==='caps'?70:5)).'"').
        '<label>Исключения: логины Twitch через запятую<textarea name="exceptions" maxlength="1500">'.h($object['exceptions']??'').'</textarea></label>'.
        ($key==='words'?'<label>Слова и фразы через запятую<textarea name="terms" maxlength="2500">'.h($object['terms']??'').'</textarea></label>':'').
        btn('Сохранить',true)).'</section>';
    return paneTitle(RULES[$key][0],RULES[$key][1]).$body;
}
function viewerScreen(array $u,array $ch): string {
    $target=query('id');
    if (!preg_match('/^\d{1,30}$/D',$target)) throw new UserError('Зритель не найден.');
    $identity=row("SELECT actor,data FROM events WHERE channel_id=? AND actor_id=? AND kind='channel.chat.message' ORDER BY id DESC LIMIT 1",[$ch['id'],$target]);
    if (!$identity) throw new UserError('Нет полученных сообщений этого зрителя.');
    $event=data($identity['data']);
    $badges=array_map(static fn($badge)=>match($badge['set_id']??''){
        'broadcaster'=>'Владелец','moderator'=>'Модератор','vip'=>'VIP','subscriber'=>'Подписчик',default=>''
    },$event['badges']??[]);
    $before=max(0,(int)query('before'));
    $entries=sql("SELECT e.* FROM events e WHERE e.channel_id=? AND e.actor_id=? AND e.kind='channel.chat.message' AND e.id<? AND NOT EXISTS (
        SELECT 1 FROM events d WHERE d.channel_id=e.channel_id AND d.kind='channel.chat.message_delete' AND d.provider_id=e.provider_id
    ) ORDER BY e.id DESC LIMIT 6",[$ch['id'],$target,$before?:PHP_INT_MAX])->fetchAll();
    $html=paneTitle($identity['actor']??'Зритель',implode(' · ',array_filter($badges))?:'Зритель Twitch').'<section class="box content"><h2>Последние сообщения</h2>';
    $emotes=emoteMap($ch);
    foreach (array_slice($entries,0,5) as $entry) $html.=chatLine($entry,$u,false,$emotes);
    if (!$entries) $html.=emptyText('Нет данных за доступный период.');
    if (count($entries)>5) $html.='<a class="button" href="/panel/viewer?id='.h($target).'&amp;before='.h($entries[4]['id']).'">Более ранние сообщения</a>';
    $html.='</section><section class="box content"><h2>История действий</h2>';
    $html.=eventRows(sql("SELECT * FROM events WHERE channel_id=? AND actor_id=? AND (kind='channel.ban' OR kind LIKE 'local.%') ORDER BY id DESC LIMIT 20",[$ch['id'],$target])->fetchAll(),$u)?:emptyText('Нет данных.');
    $html.='</section><section class="box content settings-form"><h2>Действия</h2>'.actionForm('viewer',hidden('target',$target).
        '<label>Операция<select name="operation"><option value="note">Заметка команды</option><option value="warning">Предупреждение</option><option value="timeout">Тайм-аут</option><option value="ban">Бан</option><option value="vip">Выдать VIP</option><option value="moderator">Выдать модератора</option></select></label>'.
        field('Причина или заметка','reason','text','maxlength="150"').'<label>Срок тайм-аута, секунд<input name="seconds" type="number" min="1" max="1209600"></label>'.btn('Выполнить',true),'','Выполнить выбранное действие?').'</section>';
    return $html;
}
function musicContent(array $ch): string {
    $tracks=sql("SELECT * FROM tracks WHERE channel_id=? AND status IN ('queued','playing') ORDER BY position LIMIT 101",[$ch['id']])->fetchAll();
    $current=null; $queue='';
    foreach ($tracks as $item) {
        if ($item['status']==='playing') { $current=$item; continue; }
        $actions='';
        foreach (['up'=>'↑','down'=>'↓','skip'=>'Пропустить','play'=>'Воспроизвести'] as $choice=>$label) {
            if ($choice==='play' && !$item['video_id']) continue;
            $actions.=actionForm('track-change',hidden('id',$item['id']).hidden('operation',$choice).btn($label,$choice==='play'));
        }
        $source=$item['video_id']?'YouTube':'<a class="plain-link" href="'.h($item['url']).'" target="_blank" rel="noopener noreferrer">Проверить в Яндекс Музыке ↗</a>';
        $queue.='<div class="event-row track-row"><div><b>'.h($item['title']).'</b><small>'.$source.'</small></div><div class="actions">'.$actions.'</div></div>';
    }
    $main='<section class="box content player" id="music-player"><h2>Сейчас играет</h2>';
    if ($current && $current['video_id']) {
        $main.='<h3>'.h($current['title']).'</h3><iframe title="YouTube — '.h($current['title']).'" allow="encrypted-media; picture-in-picture; fullscreen" allowfullscreen referrerpolicy="strict-origin-when-cross-origin" src="https://www.youtube-nocookie.com/embed/'.h($current['video_id']).'"></iframe>'.
            actionForm('track-change',hidden('id',$current['id']).hidden('operation','skip').btn('Остановить'));
    } else $main.=emptyText('Выберите трек YouTube в очереди.');
    $main.='</section><section class="box content" id="music-queue"><h2>Очередь заказов</h2>'.($queue?:emptyText('В очереди пока нет треков.')).'</section><section class="box content" id="history"><h2>История заказов</h2>';
    $history=sql("SELECT title,status,created FROM tracks WHERE channel_id=? AND status IN ('played','skipped') ORDER BY id DESC LIMIT 20",[$ch['id']])->fetchAll();
    foreach ($history as $v) $main.='<div class="event-row"><b>'.h($v['title']).'</b><small>'.($v['status']==='played'?'Воспроизводился':'Пропущен').'</small></div>';
    $main.=($history?'':emptyText('История пуста.')).'</section>';
    return $main;
}
function musicScreen(array $ch): array {
    $main=paneTitle('Музыка','Заказы зрителей и воспроизведение в эфире').musicContent($ch);
    $side='<section class="box content"><h2>Заказы зрителей</h2>'.actionForm('track-add',field('Название','title','text','maxlength="160"').field('Ссылка на трек','url','url','maxlength="700"').btn('Добавить заказ',true),'stack').
        '<a class="button" href="#history">История заказов</a><h3>Проверка источников</h3><p>Видео YouTube воспроизводятся в официальном плеере. Ссылки Яндекс Музыки открываются для проверки вручную.</p>';
    if (plan($ch)==='start') $side.='<p>Заказы из чата и за баллы доступны на тарифах Плюс и Про.</p>';
    else {
        $opts=songOptions($ch);
        $settings='<label class="check"><input type="checkbox" name="chat" value="1"'.($opts['chat']?' checked':'').'> Принимать команду !song</label>'.
            '<label>ID награды Twitch<input name="reward" value="'.h($opts['reward']).'" maxlength="36"></label>';
        foreach (['minutes'=>['Длительность, мин',1,60],'views'=>['Минимум просмотров',0,1000000000],'cooldown'=>['Пауза между заказами, сек',0,3600],'limit'=>['Активных заказов на зрителя',1,20]] as $key=>[$label,$min,$max]) {
            $settings.=field($label,$key,'number','value="'.h($opts[$key]).'" min="'.$min.'" max="'.$max.'"');
        }
        $side.='<details><summary>Настройки заказов</summary><p>Для YouTube требуется ключ API. Принимаются заказы по ссылке. Погашение награды проверяется в Twitch.</p>'.actionForm('song-options',$settings.btn('Сохранить',true)).'</details>';
    }
    return [$main,$side.'</section>'];
}
function widgetsScreen(array $ch): string {
    $main=paneTitle('Виджеты','Источники для OBS Studio');
    $once=$_SESSION['widget_once']??null; unset($_SESSION['widget_once']);
    if ($once) $main.='<section class="box content"><h2>Ссылка для OBS</h2><label>Скопируйте адрес источника<input id="widget-url" readonly value="'.h($once).'"></label><div class="actions"><button type="button" id="copy-widget" class="button">Копировать</button><a class="button" target="_blank" rel="noopener" href="'.h($once).'">Предпросмотр</a></div><p class="muted">Ссылка показывается один раз.</p></section>';
    foreach (WIDGETS as $kind=>$title) {
        $exists=row('SELECT kind FROM widgets WHERE channel_id=? AND kind=?',[$ch['id'],$kind]);
        $main.='<section class="box content section-head"><div><h2>'.h($title).'</h2><p>'.($exists?'Ссылка действует':'Ссылка ещё не выпущена').'</p></div><div class="actions">'.
            actionForm('widget',hidden('kind',$kind).btn($exists?'Выпустить заново':'Выпустить ссылку',true),'',$exists?'Заменить действующую ссылку?':'').
            ($exists?actionForm('widget-revoke',hidden('kind',$kind).btn('Отозвать'),'','Отозвать ссылку?'):'').'</div></section>';
    }
    return $main.'<p><a href="/docs/obs">Инструкция для OBS →</a></p>';
}
function analyticsScreen(array $u,array $ch): array {
    $tz=new DateTimeZone($u['timezone']);
    [$start,$end,$period,$available]=planPeriod($u,$ch);
    $utc=$start->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    $events=sql("SELECT kind, created FROM events WHERE channel_id=? AND created>=? AND kind IN ('stream.online','stream.offline') ORDER BY created,id",[$ch['id'],$utc])->fetchAll();
    $samples=sql("SELECT kind,FLOOR(UNIX_TIMESTAMP(created)/900) bucket,COUNT(*) count FROM events
        WHERE channel_id=? AND created>=? AND kind IN ('channel.follow','channel.subscribe','channel.chat.message') GROUP BY kind,bucket",[$ch['id'],$utc])->fetchAll();
    $online=row("SELECT kind,created FROM events WHERE channel_id=? AND created<? AND kind IN ('stream.online','stream.offline') ORDER BY created DESC,id DESC LIMIT 1",[$ch['id'],$utc]);
    $opened=$online && $online['kind']==='stream.online' ? $start->getTimestamp() : null;
    $intervals=[]; $counts=[];
    foreach ($events as $e) {
        $at=strtotime($e['created']);
        if ($e['kind']==='stream.online') $opened??=$at;
        if ($e['kind']==='stream.offline' && $opened!==null) { $intervals[]=[$opened,$at]; $opened=null; }
    }
    foreach ($samples as $sample) {
        $day=(new DateTimeImmutable('@'.((int)$sample['bucket']*900)))->setTimezone($tz)->format('Y-m-d');
        $counts[$day][$sample['kind']]=($counts[$day][$sample['kind']]??0)+(int)$sample['count'];
    }
    if ($opened!==null && data($ch['stream_json'])) $intervals[]=[$opened,time()];
    $chart=''; $total=['channel.chat.message'=>0,'channel.follow'=>0,'channel.subscribe'=>0];
    for ($d=$start;$d<$end;$d=$d->modify('+1 day')) {
        $next=$d->modify('+1 day'); $date=$d->format('Y-m-d'); $seconds=0;
        foreach ($intervals as [$s,$e]) $seconds+=max(0,min($next->getTimestamp(),$e)-max($d->getTimestamp(),$s));
        $dayCounts=$counts[$date]??[];
        foreach ($total as $kind=>&$amount) $amount+=$dayCounts[$kind]??0;
        unset($amount);
        $shade=min(4,(int)ceil($seconds/5400));
        $chart.='<div class="calendar-day"><time datetime="'.h($date).'">'.$d->format('d.m').'</time><span class="heat heat-'.$shade.'" title="'.h(round($seconds/3600,1)).' ч"></span><small>'.($intervals?h(number_format($seconds/3600,1,',','')).' ч':'—').'</small></div>';
    }
    $periodButtons='<div class="actions">';
    foreach (['week'=>'Неделя','month'=>'Месяц','quarter'=>'3 месяца'] as $key=>$label) {
        if (in_array($key,$available,true)) $periodButtons.='<a class="button'.($key===$period?' primary':'').'" href="/panel/analytics?period='.$key.'">'.$label.'</a>';
    }
    $periodButtons.='</div>';
    $main=paneTitle('Аналитика','Активность стримов и события аудитории').'<section class="box content"><div class="section-head"><h2>Активность стримов</h2><small>'.$start->format('d.m').'–'.$end->modify('-1 day')->format('d.m').'</small></div>'.$periodButtons.'<div class="calendar">'.$chart.'</div><p class="muted">Часовой пояс: '.h($u['timezone']).'</p></section><section class="box content"><h2>Динамика аудитории</h2><div class="metrics three">';
    foreach (['channel.subscribe'=>'Подписки','channel.follow'=>'Фоллоу','channel.chat.message'=>'Сообщения'] as $kind=>$label) {
        $main.='<div class="rail"><small>'.h($label).'</small><strong>'.($ch['twitch_id']&&isset($total[$kind])&&row("SELECT 1 FROM subscriptions WHERE channel_id=? AND kind=? AND status='enabled'",[$ch['id'],$kind])?$total[$kind]:'—').'</strong></div>';
    }
    $main.='</div><a class="subtle-link" href="/docs/analytics">Источники показателей →</a></section>';
    $top=sql("SELECT MAX(actor) actor,COUNT(*) c FROM events WHERE channel_id=? AND kind='channel.chat.message' AND created>=? GROUP BY actor_id ORDER BY c DESC LIMIT 5",[$ch['id'],$utc])->fetchAll();
    $side='<section class="box content"><h2>Аудитория</h2><h3>Активные зрители чата</h3>';
    foreach ($top as $entry) $side.='<div class="event-row"><b>'.h($entry['actor']).'</b><small>'.h($entry['c']).'</small></div>';
    $side.=($top?'':emptyText('Нет данных.')).'<h3>События</h3>';
    foreach (['channel.chat.message'=>'Все сообщения','channel.ban'=>'Все баны','channel.subscribe'=>'Все подписки','channel.follow'=>'Все фоллоу'] as $kind=>$label) $side.='<a class="button full" href="/panel/events?kind='.h($kind).'&amp;period='.h($period).'">'.h($label).' →</a>';
    return [$main,$side.'</section>'];
}
function settingsScreen(array $u,array $ch): string {
    $tabs=['security'=>'Безопасность','integrations'=>'Интеграции','finance'=>'Финансы','alerts'=>'Уведомления'];
    $tab=query('tab')?:'security';
    if (!isset($tabs[$tab])) $tab='security';
    $main=paneTitle('Настройки','Управление аккаунтом STREOPS').'<nav class="tabs" aria-label="Настройки">';
    foreach ($tabs as $key=>$label) $main.='<a class="button'.($tab===$key?' primary':'').'" href="/panel/settings?tab='.$key.'">'.h($label).'</a>';
    $main.='</nav><section class="box content"><h2>'.h($tabs[$tab]).'</h2>';
    if ($tab==='integrations') {
        $status=$ch['twitch_id']?'@'.$ch['twitch_login']:('Канал, чат и события трансляции');
        $count=(int)row("SELECT COUNT(DISTINCT kind) c FROM subscriptions WHERE channel_id=? AND status='enabled'",[$ch['id']])['c'];
        $main.='<div class="event-row"><div><b>Twitch</b><small>'.h($status).'</small><small>'.h(twitchReady()?($ch['twitch_id']?"Подписок EventSub: $count / ".count(TW_EVENTS):'Готов к авторизации'):'Требуется конфигурация Twitch и HTTPS').'</small></div><div class="actions">'.
            (twitchReady()?actionForm('twitch-connect',btn($ch['twitch_id']?'Повторить авторизацию':'Подключить',true)):'<a class="button" href="/docs/twitch">Инструкция</a>').
            ($ch['twitch_id']?actionForm('twitch-disconnect',btn('Отключить'),'','Отозвать доступ Twitch и удалить историю Twitch и ссылки виджетов?'):'').'</div></div>';
        $main.='<div class="event-row"><div><b>OBS Studio</b><small>Источники для виджетов на стриме</small></div><a class="button" href="/panel/widgets">Виджеты</a></div>';
        $seven=pref($ch,'emotes');
        $main.='<div class="event-row"><div><b>7TV</b><small>Набор эмоций подключённого канала Twitch</small></div><small>'.(!empty($seven['found'])?'Набор получен':($ch['twitch_id']?'Ожидание набора':'Подключите Twitch')).'</small></div>';
        foreach (['telegram'=>'Telegram','discord'=>'Discord'] as $provider=>$name) {
            $target=pref($ch,$provider)['target']??'';
            $main.='<div class="event-row"><div><b>'.$name.'</b><small>'.h($target?:'Анонсы начала эфира').'</small></div><small>'.h(providerCredential($provider)===''?'Требуется ключ бота':($target?'Канал настроен':'Готов к настройке')).'</small></div>';
            if (providerCredential($provider)!=='') {
                $main.='<details><summary>Настроить '.$name.'</summary>'.actionForm('announce',hidden('provider',$provider).
                    '<label>ID канала или чата<input name="target" value="'.h($target).'" maxlength="24"></label>'.
                    '<p>Пустой ID отключает анонсы. Отправка доступна на тарифах Плюс и Про.</p>'.btn('Проверить и сохранить',true),'stack').'</details>';
            }
        }
        $faceit=pref($ch,'faceit');
        $main.='<div class="event-row"><div><b>FACEIT</b><small>'.h($faceit['nickname']??'Профиль игрока и статистика матчей').'</small></div><small>'.h(providerCredential('faceit')===''?'Требуется ключ API':(isset($faceit['nickname'])?'Elo '.($faceit['elo']??'—').' · Матчи '.($faceit['matches']??'—'):'Готов к настройке')).'</small></div>';
        if (providerCredential('faceit')!=='') $main.='<details><summary>Настроить FACEIT</summary>'.actionForm('faceit',
            '<label>Никнейм<input name="nickname" value="'.h($faceit['nickname']??'').'" maxlength="32"></label><p>Пустой никнейм отключает профиль.</p>'.btn('Проверить и сохранить',true),'stack').'</details>';
        foreach (['YouTube'=>'Воспроизведение через встроенный плеер','Донаты'=>'Провайдер выбирается владельцем'] as $name=>$label) {
            $main.='<div class="event-row"><div><b>'.h($name).'</b><small>'.h($label).'</small></div><small>'.h($name==='YouTube'?'Встроенный плеер доступен':'Подключение недоступно').'</small></div>';
        }
    }
    if ($tab==='finance') {
        $main.='<p>Приём оплаты и выплаты закрыты до подключения утверждённого провайдера и публикации условий.</p><div class="metrics three"><div class="rail"><small>Баланс для оплаты</small><strong>—</strong></div><div class="rail"><small>Доступно к выводу</small><strong>—</strong></div><div class="rail"><small>Бонусы</small><strong>—</strong></div></div><div class="actions"><a class="button" href="/plans">Тарифы</a><a class="button" href="/panel/invites">Промокоды и приглашения</a></div>';
    }
    if ($tab==='alerts') {
        $main.='<p>Системные уведомления доступны в кабинете. Email используется для операций с аккаунтом.</p><a class="button" href="/panel/notifications">Центр уведомлений</a>';
    }
    if ($tab==='security') {
        $zones='';
        foreach (DateTimeZone::listIdentifiers() as $zone) $zones.='<option'.($zone===$u['timezone']?' selected':'').'>'.h($zone).'</option>';
        $confirm=field('Текущий пароль','current','password','autocomplete="current-password"');
        $verify=$u['totp']?field('Код 2FA','code','text','inputmode="numeric" autocomplete="one-time-code"'):'';
        $main.='<div class="event-row"><div><b>Электронная почта</b><small>'.h($u['email']).'</small></div><small>Подтверждена</small></div>';
        $main.='<details><summary>Сменить адрес</summary>'.actionForm('email',field('Новый адрес','email','email').$confirm.$verify.btn('Отправить подтверждение',true),'stack').'</details>';
        $main.='<details><summary>Сменить пароль</summary>'.actionForm('password',$confirm.$verify.field('Новый пароль','password','password','minlength="12" autocomplete="new-password"').btn('Сохранить пароль',true),'stack').'</details>';
        $main.='<details><summary>Часовой пояс</summary>'.actionForm('timezone','<label>Часовой пояс<select name="timezone">'.$zones.'</select></label>'.btn('Сохранить'),'stack').'</details>';
        $main.='<details><summary>Двухфакторная защита · '.($u['totp']?'включена':'выключена').'</summary>';
        if ($u['totp']) {
            $main.=actionForm('totp-off',$confirm.$verify.btn('Отключить 2FA'),'stack','Отключить двухфакторную защиту?');
        } else {
            $_SESSION['totp_setup']??=totpSecret();
            $main.='<p>Добавьте ключ в приложение-аутентификатор как TOTP с 6 цифрами и периодом 30 секунд.</p><code class="key">'.h($_SESSION['totp_setup'][1]).'</code>'.actionForm('totp-on',$confirm.field('Код приложения','code','text','inputmode="numeric" autocomplete="one-time-code"').btn('Включить 2FA',true),'stack');
        }
        $main.='</details>';
        $codes=$_SESSION['codes_once']??[]; unset($_SESSION['codes_once']);
        if ($codes) $main.='<div class="rail content"><h3>Резервные коды 2FA</h3><p>Сохраните их. Каждый код действует один раз.</p><code class="key">'.implode('<br>',array_map('h',$codes)).'</code></div>';
        $main.='<h3>Активные сессии</h3>';
        $sessions=sql('SELECT id,created,last_seen FROM sessions WHERE user_id=? AND last_seen>? ORDER BY last_seen DESC LIMIT 100',[$u['id'],future(-2592000)])->fetchAll();
        foreach ($sessions as $entry) {
            $current=hash_equals($_SESSION['sid'],$entry['id']);
            $main.='<div class="event-row"><div><b>'.($current?'Текущая сессия':'Сессия STREOPS').'</b><small>Последняя активность: '.h(displayTime($entry['last_seen'],$u['timezone'])).'</small></div>'.($current?actionForm('logout',btn('Выйти')):actionForm('session-revoke',hidden('id',$entry['id']).btn('Завершить'))).'</div>';
        }
    }
    return $main.'</section>';
}
function notificationContent(array $u,int $before): string {
    $records=sql('SELECT * FROM notices WHERE user_id=? AND id<? ORDER BY id DESC LIMIT 51',[$u['id'],$before>0?$before:PHP_INT_MAX])->fetchAll();
    $main='<div class="section-head"><h2>Последние уведомления</h2>'.actionForm('seen',hidden('id','all').btn('Прочитать все')).'</div>';
    foreach (array_slice($records,0,50) as $v) {
        $main.='<div class="event-row"><div><b>'.h($v['title']).'</b><small>'.h($v['body']).'</small><small>'.h(displayTime($v['created'],$u['timezone'])).'</small></div>'.($v['seen']?'<small>Прочитано</small>':str_replace('<form ', '<form data-notice="'.h($v['id']).'" ',actionForm('seen',hidden('id',$v['id']).btn('Прочитать')))).'</div>';
    }
    if (!$records) $main.=emptyText('Уведомлений пока нет.');
    if (count($records)>50) $main.='<a class="button" href="/panel/notifications?before='.h($records[49]['id']).'">Ранее →</a>';
    return $main;
}
function notificationsScreen(array $u): string {
    $before=(int)query('before');
    return paneTitle('Уведомления','События канала и аккаунта').'<section class="box content" '.($before>0?'':'id="notice-content"').'>'.notificationContent($u,$before).'</section>';
}
function eventsScreen(array $u,array $ch): string {
    $kind=query('kind'); $before=max(0,(int)query('before'));
    if ($kind && !isset(EVENT_NAMES[$kind]) && $kind!=='channel.chat.message') throw new UserError('Неизвестный тип события.');
    [$start,,$period]=planPeriod($u,$ch);
    $time=$start->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    $params=[$ch['id'],$time,$before?:PHP_INT_MAX];
    $extra=$kind?' AND e.kind=?':" AND e.kind NOT IN ('automod.message.hold','automod.message.update')";
    if ($kind) $params[]=$kind;
    $records=sql("SELECT e.* FROM events e WHERE e.channel_id=? AND e.created>=? AND e.id<? $extra AND (e.kind<>'channel.chat.message' OR NOT EXISTS (
        SELECT 1 FROM events d WHERE d.channel_id=e.channel_id AND d.kind='channel.chat.message_delete' AND d.provider_id=e.provider_id
    )) ORDER BY e.id DESC LIMIT 51",$params)->fetchAll();
    $main=paneTitle('События',($kind?(EVENT_NAMES[$kind]??'Сообщения').' · ':'').'Доступный период с '.$start->format('d.m.Y')).'<section class="box content">'.(eventRows(array_slice($records,0,50),$u)?:emptyText('Событий за этот период нет.'));
    if (count($records)>50) $main.='<a class="button" href="/panel/events?'.h(http_build_query(['kind'=>$kind,'period'=>$period,'before'=>$records[49]['id']])).'">Ранее →</a>';
    return $main.'</section>';
}
function panelView(array $u,array $ch,string $path,string $error=''): void {
    $aside='';
    $titles=['/panel'=>'Главная','/panel/moderation'=>'Модерация','/panel/rules'=>'Правила','/panel/viewer'=>'Зритель','/panel/analytics'=>'Аналитика','/panel/music'=>'Музыка','/panel/widgets'=>'Виджеты','/panel/ads'=>'Реклама','/panel/settings'=>'Настройки','/panel/notifications'=>'Уведомления','/panel/events'=>'События','/panel/invites'=>'Промокоды и приглашения','/panel/team'=>'Команда'];
    switch ($path) {
        case '/panel': [$main,$aside]=homeScreen($u,$ch); break;
        case '/panel/moderation': [$main,$aside]=moderationScreen($u,$ch); break;
        case '/panel/analytics': [$main,$aside]=analyticsScreen($u,$ch); break;
        case '/panel/music': [$main,$aside]=musicScreen($ch); break;
        case '/panel/widgets': $main=widgetsScreen($ch); break;
        case '/panel/team': $main=teamScreen($u,$ch); break;
        case '/panel/settings': $main=settingsScreen($u,$ch); break;
        case '/panel/notifications': $main=notificationsScreen($u); break;
        case '/panel/events': $main=eventsScreen($u,$ch); break;
        case '/panel/rules': $main=ruleScreen($ch); break;
        case '/panel/viewer': $main=viewerScreen($u,$ch); break;
        case '/panel/ads': $main=paneTitle('Реклама','Инструменты канала').'<section class="box content"><p>Рекламные операции недоступны.</p></section>'; break;
        case '/panel/invites': $main=paneTitle('Промокоды и приглашения','Предложения STREOPS').'<section class="box content"><p>Активация промокодов и выдача приглашений откроются после утверждения правил.</p><a class="button" href="/legal/invites">Правила приглашений</a></section>'; break;
        default: http_response_code(404); $main=paneTitle('Страница не найдена','Проверьте адрес страницы.');
    }
    if ($error) $main='<p class="error" role="alert">'.h($error).'</p>'.$main;
    shell($u,$path,$titles[$path]??'Страница не найдена',$main,$aside);
}
