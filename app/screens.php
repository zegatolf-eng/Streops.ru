<?php
declare(strict_types=1);

const EVENT_NAMES=[
    'stream.online'=>'Начало эфира','stream.offline'=>'Окончание эфира','channel.follow'=>'Новый фолловер',
    'channel.subscribe'=>'Подписка','channel.subscription.message'=>'Сообщение подписчика','channel.ban'=>'Бан или тайм-аут',
    'channel.chat.message_delete'=>'Удаление сообщения','automod.decision'=>'Решение AutoMod','local.note'=>'Заметка команды',
    'local.timeout'=>'Тайм-аут','local.ban'=>'Бан','local.warning'=>'Предупреждение','local.vip'=>'VIP','local.moderator'=>'Модератор',
    'local.song'=>'Заказ музыки','local.rule'=>'Сработало правило','channel.channel_points_custom_reward_redemption.add'=>'Награда канала',
];
function emptyText(string $text): string { return '<p class="empty">'.h($text).'</p>'; }
function eventRows(array $entries,array $u): string {
    $html='';
    foreach ($entries as $e) {
        $event=data($e['data']);
        $text=$event['message']['text']??$event['reason']??$event['decision']??$event['title']??'';
        $html.='<div class="event-row"><div><b>'.h(EVENT_NAMES[$e['kind']]??($e['kind']==='channel.chat.message'?'Сообщение':$e['kind'])).'</b>'.($e['actor']?' · '.h($e['actor']):'').($text?'<small>'.h($text).'</small>':'').'</div><small>'.h(displayTime($e['created'],$u['timezone'])).'</small></div>';
    }
    return $html;
}
// The live endpoint replaces the entire summary. Keep its headline, status and
// metrics together so a new broadcast never inherits the previous title.
function streamInner(array $ch): string {
    $stream=data($ch['stream_json']);
    $connected=!empty($ch['twitch_id']);
    $checked=!empty($ch['stream_checked'])?strtotime($ch['stream_checked'].' UTC'):false;
    $state=match(true) {
        !$connected=>'unlinked',
        !$checked=>'waiting',
        $checked<time()-180=>'stale',
        !empty($stream)=>'live',
        default=>'offline',
    };
    $status=match($state) {
        'unlinked'=>'Нет подключения',
        'waiting'=>'Ждём данные Twitch',
        'stale'=>'Данные устарели',
        'live'=>'В эфире',
        default=>'Вне эфира',
    };
    $live=$state==='live';
    $name=$connected&&!empty($ch['twitch_login'])?'@'.$ch['twitch_login']:'Twitch';
    $channel=$connected&&allowed($ch,'owner')
        ?'<a href="/panel/settings?tab=integrations" title="Настройки интеграций">'.h($name).'</a>'
        :h($name);
    $title=$live?trim((string)($stream['title']??'')):'';
    if ($title==='') $title=$state==='unlinked'?'Подключение Twitch':'Панель эфира';
    $summary=match($state) {
        'unlinked'=>allowed($ch,'owner')?'Свяжите канал, чтобы получать сообщения и события эфира.':'Владелец ещё не подключил канал.',
        'waiting'=>'Статус появится после проверки канала.',
        'stale'=>'Последняя проверка '.gmdate('d.m в H:i',(int)$checked).' UTC. Текущий статус неизвестен.',
        'live'=>(string)($stream['game_name']??''),
        default=>'Показатели появятся с началом трансляции.',
    };
    $viewers=$live&&isset($stream['viewer_count'])?number_format((int)$stream['viewer_count'],0,',',' '):'—';
    $started=$live?($stream['started_at']??''):'';
    $links='<a class="button studio-chat-jump" href="#chat">К чату ↓</a>';
    if (allowed($ch,'owner')) {
        $links.=$state==='unlinked'
            ?'<a class="button primary" href="/panel/settings?tab=integrations">Подключить Twitch</a>'
            :'<a class="button" href="/panel/settings?tab=check">'.icon('chat-shield').'Проверка канала</a>';
    }
    if ($connected&&allowed($ch,'analytics')) $links.='<a class="button" href="/panel/analytics">'.icon('chart').'Аналитика</a>';
    return '<div class="studio-cover">'.figmaGraphic('wave.svg','studio-wave').
        '<div class="studio-kicker"><span>'.icon('twitch').$channel.'</span><small class="studio-status" data-stream-state="'.$state.'">'.h($status).'</small></div>'.
        '<h1>'.h($title).'</h1>'.($summary!==''?'<p>'.h($summary).'</p>':'').'</div>'.
        '<div class="studio-strip"><dl><div><dt>Сейчас смотрят</dt><dd>'.h($viewers).'</dd></div>'.
        '<div><dt>Длительность</dt><dd id="duration" data-start="'.h($started).'">—</dd></div></dl>'.
        '<div class="studio-links">'.$links.'</div></div>';
}
function chatDeliveryStatus(array $ch): string {
    if (!$ch['twitch_id']) return 'Twitch не подключён';
    if (!twitchReady()) return 'Нужен секрет EventSub';
    $subscription=row("SELECT status FROM subscriptions WHERE channel_id=? AND kind='channel.chat.message' ORDER BY (status='enabled') DESC,updated_at DESC LIMIT 1",[$ch['id']]);
    return match($subscription['status']??'') {
        'enabled'=>'Сообщения Twitch подключены',
        'webhook_callback_verification_pending'=>'Twitch проверяет адрес',
        ''=>'Ожидание планировщика',
        default=>'Подписку Twitch нужно восстановить',
    };
}
function homeScreen(array $u,array $ch): array {
    $chat='';
    $owner=allowed($ch,'owner');
    $connected=!empty($ch['twitch_id']);
    $catalog=emoteCatalog($ch);
    $emotes=$catalog['channel']+$catalog['global'];
    foreach (array_reverse(visibleChat($ch)) as $entry) $chat.=chatLine($entry,$u,false,$emotes);
    $side='<section class="box live-chat" id="chat" tabindex="-1" aria-labelledby="studio-chat-title">'.
        '<div class="section-head"><div class="chat-title"><span class="chat-brand">'.icon('twitch').'</span>'.
        '<div><h2 id="studio-chat-title">Чат трансляции</h2><p>'.($connected?'@'.h($ch['twitch_login']):'Twitch').'</p></div></div>'.
        '<button class="icon-button" type="button" data-open-dialog="chat-preferences" title="Настройки чата" aria-label="Настройки чата">'.icon('chat-settings').'</button></div>'.
        '<div class="studio-delivery"><span id="chat-delivery-status" role="status">'.h(chatDeliveryStatus($ch)).'</span>'.
        '<a href="#stream-status" class="studio-chat-jump">Наверх ↑</a></div>'.
        '<div class="air-chat"><input type="search" id="air-find" aria-label="Поиск по загруженным сообщениям" placeholder="Ник или сообщение"><button type="button" id="air-pause" aria-pressed="false">Пауза прокрутки</button></div><small id="air-hits" role="status" hidden></small>'.
        '<div class="chat-feed"><div id="chat-lines" data-channel="'.h($ch['twitch_login']??'').'" class="chat-lines" role="log" aria-label="Сообщения Twitch" aria-live="polite" tabindex="0">'.
        ($chat?:emptyText($connected?'Новые сообщения появятся здесь.':'Для чтения чата нужен подключённый канал.')).'</div></div>';
    if ($connected&&allowed($ch,'chat')) {
        $side.='<div id="chat-emote-picker" data-catalog="'.h(hash('sha256',j($catalog))).'">'.emotePicker($catalog).'</div>'.
            actionForm('chat',field('Сообщение','message','text','maxlength="500" placeholder="Напишите в чат…"').
            '<div class="chat-send"><small>'.icon('chat-shield').' От имени канала</small>'.btn('Отправить',true).'</div>','chat-form');
    } elseif (!$connected&&$owner) {
        $side.='<a class="button" href="/panel/settings?tab=integrations">Подключить Twitch</a>';
    } elseif ($connected) {
        $side.='<p class="studio-readonly">Чат доступен только для чтения.</p>';
    }
    $side.=chatPreferences().'</section>';
    $activity=recentActivity($u,$ch);
    $main='<section class="box studio-summary" aria-label="Трансляция" id="stream-status" tabindex="-1">'.streamInner($ch).'</section>'.
        '<div class="studio-work'.($owner?' with-player':'').'"><section class="box studio-feed" aria-labelledby="studio-activity-title">'.
        '<div class="section-head"><h2 id="studio-activity-title">События канала</h2>'.
        (allowed($ch,'analytics')?'<a class="subtle-link" href="/panel/events">История →</a>':'').'</div>'.
        '<div class="activity-filters" role="group" aria-label="Фильтр событий">'.
        '<button type="button" data-activity-filter="" aria-controls="activity" aria-pressed="true">Все</button>'.
        '<button type="button" data-activity-filter="ban" aria-controls="activity" aria-pressed="false">Блокировки</button>'.
        '<button type="button" data-activity-filter="subscribe" aria-controls="activity" aria-pressed="false">Подписки</button>'.
        '<button type="button" data-activity-filter="follow" aria-controls="activity" aria-pressed="false">Фолловеры</button>'.
        '<button type="button" data-activity-filter="song" aria-controls="activity" aria-pressed="false">Музыка</button>'.
        '<button type="button" data-activity-filter="donate" aria-controls="activity" aria-pressed="false">Донаты</button>'.
        '<button type="button" data-activity-filter="reward" aria-controls="activity" aria-pressed="false">Награды</button></div>'.
        '<div id="activity" tabindex="0" aria-label="События канала" role="region">'.$activity.'</div></section>';
    if ($owner) {
        $music=homeMusic($ch);
        $main.='<div id="home-music" class="box" data-version="'.h(hash('sha256',$music)).'">'.$music.'</div>';
    }
    return [$main.'</div>',$side];
}
function homeMusic(array $ch): string {
    if (!allowed($ch,'owner')) return '';
    $track=row("SELECT id,title,url,video_id FROM tracks WHERE channel_id=? AND status='playing' LIMIT 1",[$ch['id']]);
    $id=(int)($track['id']??0);
    $mode=musicOutput($ch)['mode'];
    $obs=$mode==='obs';
    $seen=$obs?pref($ch,'music-widget-seen'):[];
    $on=$id && (int)($seen['song']??0)===$id && ($seen['state']??'')==='playing';
    $volume=$obs?(int)(pref($ch,'music-audio')['volume']??75):75;
    $count=(int)row("SELECT COUNT(*) c FROM tracks WHERE channel_id=? AND status='queued'",[$ch['id']])['c'];
    $queue='';
    if ($count) {
        $next=sql("SELECT t.title,t.url,t.video_id,t.requester_id,
            (SELECT e.actor FROM events e WHERE e.channel_id=t.channel_id AND e.actor_id=t.requester_id
             AND e.kind IN ('channel.chat.message','channel.channel_points_custom_reward_redemption.add')
             AND e.actor<>'' ORDER BY e.id DESC LIMIT 1) AS nickname
            FROM tracks t WHERE t.channel_id=? AND t.status='queued' ORDER BY t.position,t.id LIMIT 3",[$ch['id']]);
        foreach ($next as $i=>$item) {
            $by=$item['requester_id']?($item['nickname']?'Зритель · '.$item['nickname']:'Зритель'):'Владелец';
            if (!$item['video_id']) $by.=' · На проверке';
            $queue.='<div class="hm-row"><small>'.sprintf('%02d',$i+1).'</small>'.coverTag($ch,$item).
                '<div><b>'.h($item['title']).'</b><small>'.h($by).'</small></div></div>';
        }
    }
    $off=!$id || !in_array($mode,['browser','obs'],true)?' disabled':'';
    $controls='<button type="button" data-hm-play aria-label="'.($on?'Пауза':'Воспроизвести').'" aria-pressed="'.($on?'true':'false').'"'.$off.'>'.playerIcon('imgPause').'</button>'.
        '<button type="button" data-hm-next aria-label="Следующий трек"'.$off.'>'.playerIcon('imgNext').'</button>'.
        '<input type="range" min="0" max="100" aria-label="Громкость" value="'.$volume.'"'.$off.'><output>'.$volume.'%</output>';
    $target=match($mode) {
        'browser'=>'В браузере',
        'obs'=>'Вывод в OBS',
        'handoff'=>'Переключение',
        default=>'Ожидание OBS',
    };
    return '<section class="hm-card studio-player"><div class="section-head"><h2><a href="/panel/music">Музыка</a></h2><small>'.h($target).'</small></div>'.
        '<div class="hm-track">'.($track?coverTag($ch,$track):'<span class="studio-art">'.icon('music').'</span>').
        ($track?'<strong>'.h($track['title']).'</strong>':'<a class="subtle-link" href="/panel/music">Выбрать трек →</a>').'</div>'.
        '<div data-hm="'.h($mode).'" data-id="'.$id.'">'.actionForm('music-audio',hidden('id',$id).$controls,'hm-controls').'<small role="status"></small></div></section>'.
        '<section class="hm-card studio-queue"><div class="section-head"><h2>В очереди <small>'.$count.'</small></h2>'.
        '<a class="subtle-link" href="/panel/music#music-queue">Вся очередь →</a></div>'.
        '<div class="hm-upcoming">'.($queue?:emptyText('В очереди пока нет треков.')).'</div></section>';
}
function chatPreferences(): string {
    return '<dialog id="chat-preferences" class="box chat-preferences" aria-labelledby="chat-preferences-title"><div class="section-head"><h2 id="chat-preferences-title">Настройки чата</h2><form method="dialog"><button type="submit" class="icon-button" aria-label="Закрыть">×</button></form></div><p>Выберите, что показывать в чате на сайте.</p><section><h3>Видимость сообщений</h3><label class="check preference-line"><span>Приглушать обычных зрителей</span><input id="mute-ordinary" type="checkbox" role="switch"></label><small>VIP, модераторы и владелец канала сохраняют полную яркость.</small></section><section><h3>Оформление чата</h3><label>Размер текста<select id="chat-font"><option value="14">Обычный · 14 px</option><option value="16">Средний · 16 px</option><option value="18">Крупный · 18 px</option><option value="20">Очень крупный · 20 px</option></select></label><label class="check preference-line"><span>Значки Twitch</span><input id="show-chat-badges" type="checkbox" role="switch" checked></label><label class="check preference-line"><span>Значки, ники и эффекты Chatterino+</span><input id="show-plus" type="checkbox" role="switch" checked></label><small id="plus-status" role="status"></small><label class="check preference-line"><span>Время сообщений</span><input id="show-chat-time" type="checkbox" role="switch" checked></label><label class="check preference-line"><span>Эмоции 7TV</span><input id="show-chat-7tv" type="checkbox" role="switch" checked></label></section></dialog>';
}
function recentActivity(array $u,array $ch,string $filter=''): string {
    $condition=match($filter) {
        'ban'=>"kind IN ('channel.ban','local.ban','local.timeout')",
        'subscribe'=>"kind IN ('channel.subscribe','channel.subscription.message')",
        'follow'=>"kind='channel.follow'",
        'song'=>"kind='local.song'",
        'donate'=>"kind='da.donation'",
        'reward'=>"kind='channel.channel_points_custom_reward_redemption.add'",
        default=>"kind IN ('da.donation','stream.online','stream.offline','channel.follow','channel.subscribe','channel.subscription.message','channel.ban','channel.chat.message_delete','automod.decision','local.timeout','local.ban','local.warning','local.vip','local.moderator','local.rule','local.song','channel.channel_points_custom_reward_redemption.add')",
    };
    $entries=sql("SELECT * FROM events WHERE channel_id=? AND $condition ORDER BY id DESC LIMIT 8",[$ch['id']])->fetchAll();
    if (!$entries) {
        $empty=match($filter) {
            'ban'=>'Блокировок и тайм-аутов пока нет.',
            'subscribe'=>'Подписок пока нет.',
            'follow'=>'Новых фолловеров пока нет.',
            'song'=>'Музыкальных заказов пока нет.',
            'donate'=>'Донатов пока нет.',
            'reward'=>'Использованных наград пока нет.',
            default=>'Событий пока нет.',
        };
        return '<div class="studio-empty">'.icon('bell').emptyText($empty).'</div>';
    }
    $html='';
    foreach ($entries as $entry) {
        $kind=$entry['kind'];
        $symbol=match($kind) {
            'stream.online','stream.offline'=>'twitch',
            'channel.subscribe','channel.subscription.message','channel.follow'=>'action-subscribe',
            'channel.ban','local.ban'=>'action-ban',
            'local.timeout'=>'action-mute',
            'local.song'=>'music',
            'channel.channel_points_custom_reward_redemption.add'=>'action-gift',
            'local.rule','channel.chat.message_delete','automod.decision','local.warning'=>'shield',
            default=>'bell',
        };
        $label=EVENT_NAMES[$kind]??match($kind) {
            'da.donation'=>'Донат',
            'local.rule'=>'Сработало правило',
            'channel.channel_points_custom_reward_redemption.add'=>'Награда канала',
            default=>$kind,
        };
        $data=data($entry['data']);
        $detail=$data['message']['text']??$data['reason']??$data['decision']??$data['title']??'';
        $html.='<article class="studio-event"><span>'.icon($symbol).'</span><div><strong>'.h($label).'</strong>'.
            ($entry['actor']?'<small>'.h($entry['actor']).'</small>':'').($detail?'<p>'.h($detail).'</p>':'').'</div>'.
            '<time>'.h(displayTime($entry['created'],$u['timezone'])).'</time></article>';
    }
    return $html;
}
function moderationScreen(array $u,array $ch): array {
    $main=paneTitle('Модерация','Правила чата и действия при нарушениях').'<section class="rule-panel"><h2>Режимы автомодерации</h2><p>При первом включении выберите действие и проверьте исключения.</p>';
    foreach (RULES as $key=>[$title,$desc]) {
        $rule=pref($ch,'rule.'.$key);
        $open=query('rule')===$key;
        $enabled=!empty($rule['enabled']);
        $url='/panel/moderation?rule='.$key.'#rule-'.$key;
        $main.='<article class="box mod-rule" id="rule-'.$key.'"><div class="mod-row"><div><h3>'.h($title).'</h3><p>'.h($desc).'</p></div><small>'.($enabled?'Включен':($rule||$open?'Выключен':'Нужна настройка')).'</small>';
        if (!$open) {
            $main.='<a class="button" href="'.$url.'">'.($enabled?'Изменить':'Настроить').'</a>';
        }
        $main.='</div>'.($open?ruleEditor($key,$rule):'').'</article>';
    }
    return [$main.'</section>','<section class="box content mod-feed"><h2>Журнал модерации</h2><small>Решения и нарушения</small><div id="mod-live">'.moderationInner($u,$ch).'</div></section>'];
}
function moderationInner(array $u,array $ch): string {
    $side='<h3>Сообщения на проверке</h3><p class="muted">Подтверждённые сообщения появятся в чате, отклонённые останутся скрыты.</p>';
    $holds=sql("SELECT e.* FROM events e WHERE e.channel_id=? AND e.kind='automod.message.hold' AND e.created>UTC_TIMESTAMP()-INTERVAL 30 MINUTE AND NOT EXISTS (
        SELECT 1 FROM events d WHERE d.channel_id=e.channel_id AND d.provider_id=e.provider_id AND d.kind IN ('automod.message.update','automod.decision')
    ) ORDER BY e.id DESC LIMIT 30",[$ch['id']])->fetchAll();
    if (!$holds) $side.=emptyText('Очередь пуста.');
    foreach ($holds as $e) {
        $event=data($e['data']);
        $name=h($e['actor']??'Зритель');
        $nick=$e['actor_id']?'<a data-viewer-link href="/panel/viewer?id='.h($e['actor_id']).'">'.$name.'</a>':$name;
        $side.='<article class="rail review"><header><b>'.$nick.'</b><small>'.h(substr(displayTime($e['created'],$u['timezone']),-5)).'</small></header><p>'.h($event['message']['text']??'').'</p><small>На проверке Twitch AutoMod</small><div class="actions">';
        foreach (['ALLOW'=>'Подтвердить','DENY'=>'Отклонить'] as $choice=>$label) {
            $side.=actionForm('automod',hidden('id',$e['provider_id']).hidden('choice',$choice).btn($label,$choice==='ALLOW'));
        }
        $side.='</div></article>';
    }
    $flagged=eventList($ch,0,'local.rule',0,12);
    if ($flagged) $side.='<h3>Отмечено правилами STREOPS</h3>';
    foreach ($flagged as $record) {
        $v=data($record['data']);
        $side.='<div class="rail review"><a data-viewer-link href="/panel/viewer?id='.h($record['actor_id']).'">'.h($record['actor']??'Зритель').'</a><p>'.h($v['text']??'').'</p><small>'.h(RULES[$v['rule']??''][0]??'').'</small></div>';
    }
    $events=sql("SELECT * FROM events WHERE channel_id=? AND (kind IN ('channel.ban','channel.chat.message_delete','automod.decision') OR (kind LIKE 'local.%' AND kind<>'local.rule')) ORDER BY id DESC LIMIT 20",[$ch['id']])->fetchAll();
    $side.='<h3 class="mod-history">Действия модерации</h3>';
    $zone=new DateTimeZone($u['timezone']);
    $today=new DateTimeImmutable('today',$zone);
    $previous='';
    foreach ($events as $entry) {
        $date=(new DateTimeImmutable($entry['created'],new DateTimeZone('UTC')))->setTimezone($zone)->format('d.m.Y');
        if ($date!==$previous) {
            $label=match($date){$today->format('d.m.Y')=>'Сегодня',$today->modify('-1 day')->format('d.m.Y')=>'Вчера',default=>$date};
            $side.='<small>'.h($label).'</small>';
            $previous=$date;
        }
        $side.=eventRows([$entry],$u);
    }
    return $side.($events?'':emptyText('Действий пока нет.'));
}
function ruleScreen(array $ch): string {
    $key=query('rule');
    if (!isset(RULES[$key])) throw new UserError('Правило не найдено.');
    go('/panel/moderation?rule='.$key.'#rule-'.$key);
}
function ruleEditor(string $key,array $rule): string {
    $choice=$rule['action']??'review';
    $body=hidden('rule',$key).'<div class="mod-options"><fieldset><legend>При нарушении</legend><div class="mod-choices">';
    foreach (RULE_ACTIONS as $value=>$label) {
        $body.='<label><input type="radio" name="response" value="'.$value.'" '.($choice===$value?'checked':'').'><span>'.h($label).'</span></label>';
    }
    $body.='</div>'.($key==='links'?'<small>Выберите, какие ссылки разрешены.</small>':'').'</fieldset><fieldset><legend>'.($key==='links'?'Разрешённые ссылки':'Параметры правила').'</legend>';
    if ($key==='links') foreach (LINK_OPTIONS as $value=>$label) {
        $body.='<label class="check"><input type="checkbox" name="'.$value.'" value="1" '.(in_array($value,$rule['links']??[],true)?'checked':'').'>'.h($label).'</label>';
    }
    if ($key==='words') $body.='<label>Слова и фразы через запятую<textarea name="terms" maxlength="2500">'.h($rule['terms']??'').'</textarea></label>';
    $threshold=$rule['threshold']??($key==='caps'?70:5);
    $body.=in_array($key,['caps','emotes'],true)?field($key==='caps'?'Доля заглавных букв, %':'Количество эмоций','threshold','number','min="2" max="100" value="'.(int)$threshold.'"'):hidden('threshold',$threshold);
    $body.='<details><summary>Исключения по логину</summary><label>Логины Twitch через запятую<textarea name="exceptions" maxlength="1500">'.h($rule['exceptions']??'').'</textarea></label></details></fieldset></div><div class="actions"><a class="button" href="/panel/moderation#rule-'.$key.'">Отмена</a>';
    if (!empty($rule['enabled'])) $body.='<button class="button" name="enabled" value="0">Выключить</button>';
    return actionForm('rule-save',$body.'<button class="button primary" name="enabled" value="1">'.(!empty($rule['enabled'])?'Сохранить':'Включить правило').'</button></div>','mod-editor');
}
function viewerScreen(array $u,array $ch,bool $modal=false): string {
    $target=query('id');
    if (!preg_match('/^\d{1,30}$/D',$target)) throw new UserError('Зритель не найден.');
    $identity=row("SELECT actor,data,created FROM events WHERE channel_id=? AND actor_id=? AND kind IN ('channel.chat.message','automod.message.hold') ORDER BY id DESC LIMIT 1",[$ch['id'],$target]);
    if (!$identity) throw new UserError('Нет полученных сообщений этого зрителя.');
    $event=data($identity['data']);
    $badges=array_map(static fn($badge)=>match($badge['set_id']??''){
        'broadcaster'=>'Владелец','moderator'=>'Модератор','vip'=>'VIP','subscriber'=>'Подписчик',default=>''
    },$event['badges']??[]);
    if (query('fragment')==='1' && query('before')!==''
        && query('context')!==(string)$ch['id']) throw new UserError('Канал изменился. Откройте карточку заново.');
    $before=max(0,(int)query('before'));
    $entries=sql("SELECT e.* FROM events e WHERE e.channel_id=? AND e.actor_id=? AND e.kind='channel.chat.message' AND e.id<? AND NOT EXISTS (
        SELECT 1 FROM events d WHERE d.channel_id=e.channel_id AND d.kind='channel.chat.message_delete' AND d.provider_id=e.provider_id
    ) ORDER BY e.id DESC LIMIT 41",[$ch['id'],$target,$before?:PHP_INT_MAX])->fetchAll();
    $older=count($entries)>40?(string)$entries[39]['id']:'';
    $lines='';
    if ($entries) {
        $emotes=emoteMap($ch);
        foreach (array_reverse(array_slice($entries,0,40)) as $entry) $lines.=chatLine($entry,$u,true,$emotes);
    }
    if ($modal && $before) jsonOut(['lines'=>$lines,'older'=>$older]);
    $name=$identity['actor']??'Зритель';
    $role=implode(' · ',array_filter($badges))?:'Зритель';
    $lastSeen=displayTime($identity['created'],$u['timezone']);
    $subscriber=in_array('Подписчик',$badges,true);
    $html='<article class="viewer-card'.($modal?'':' box viewer-standalone').'"><header class="section-head"><div><h2 id="viewer-title">'.renderChatBadges($event['badges']??[],(int)$ch['id']).h($name).'</h2><small>'.h($role).'</small></div>';
    if ($modal) $html.='<button type="button" class="button viewer-close" data-close-viewer aria-label="Закрыть карточку">×</button>';
    $html.='</header><div class="viewer-summary"><div class="rail"><small>Подписка</small><div>'.($subscriber?'Подписчик':'Нет данных о подписке').'</div><small>Дата начала неизвестна</small></div><div class="rail"><small>Последняя активность</small><div title="'.h($lastSeen).'">'.h(substr($lastSeen,-5)).'</div></div></div><section><h3>История сообщений</h3><div class="viewer-messages" tabindex="0" aria-label="Сообщения зрителя" data-user="'.h($target).'" data-channel="'.h($ch['id']).'" data-older="'.h($older).'">';
    $html.='<button type="button" class="button history-more"'.($older?'':' hidden').'>Загрузить более ранние</button>'.($lines?:emptyText('Нет сохранённых сообщений.')).'</div>';
    if ($target!==(string)$ch['twitch_id'] && allowed($ch,'moderation')) {
        $quick=hidden('target',$target).hidden('operation','timeout');
        foreach ([30=>'30 сек',60=>'1 мин',300=>'5 мин',600=>'10 мин',1800=>'30 мин',3600=>'1 час',21600=>'6 ч',86400=>'1 день',604800=>'7 дней',1209600=>'14 дней'] as $sec=>$label) {
            $quick.='<button class="button" type="submit" name="seconds" value="'.$sec.'">'.$label.'</button>';
        }
        $html.='<h3>Быстрый мут</h3>'.actionForm('viewer',$quick.'<output aria-live="polite"></output>','quick-mute');
    }
    $html.='</section><section><h3>События канала модерации</h3><div class="viewer-moderation">';
    $html.=eventRows(sql("SELECT * FROM events WHERE channel_id=? AND actor_id=? AND (kind='channel.ban' OR kind LIKE 'local.%') ORDER BY id DESC LIMIT ".($modal?'3':'20'),[$ch['id'],$target])->fetchAll(),$u)?:emptyText('Нет данных.');
    $html.='</div></section>';
    $operations=['timeout'=>'Выдать мут','ban'=>'Забанить','warning'=>'Дать предупреждение','vip'=>'Выдать VIP','moderator'=>'Назначить модератором'];
    $buttons='';
    foreach ($operations as $key=>$label) $buttons.='<button type="button" class="button" data-viewer-action="'.$key.'">'.h($label).'</button>';
    $options='';
    foreach ($operations+['note'=>'Заметка команды'] as $key=>$label) $options.='<option value="'.$key.'">'.h($label).'</option>';
    $html.='<div class="viewer-actions">'.$buttons.'</div><details class="viewer-form"><summary>Действия модерации</summary>'.actionForm('viewer',hidden('target',$target).
        '<label>Операция<select name="operation">'.$options.'</select></label>'.
        '<label>Причина или заметка (для мута необязательно)<input name="reason" maxlength="150"></label><label>Срок мута в секундах (до 14 дней)<input name="seconds" type="number" min="1" max="1209600"></label>'.btn('Выполнить',true),'','Выполнить выбранное действие?').'</details></article>';
    return $html;
}
require_once __DIR__.'/music_view.php';
function widgetsScreen(array $ch): string {
    $main=paneTitle('Виджеты','Источники для OBS Studio');
    unset($_SESSION['widget_once']);
    if(!allowed($ch,'owner'))return $main.'<p>Оформление и ссылки доступны владельцу канала.</p>';
    $main.=widgetEditor($ch);
    return $main.'<p><a href="/docs/obs">Инструкция для OBS →</a></p>';
}
function audienceGraph(array $series,array $dates,array $details=[]): string {
    if (!$series) return '<div class="audience-graph empty">Данные появятся после подключения подписок Twitch.</div>';
    $maximum=max(1,...array_map(static fn($values)=>max($values),$series));
    $last=max(1,count($dates)-1);
    $html='<svg class="audience-graph" viewBox="0 0 1000 160" role="img" aria-label="Динамика аудитории по дням">';
    for ($i=0;$i<5;$i++) {
        $y=12+$i*29;
        $html.='<line x1="38" x2="986" y1="'.$y.'" y2="'.$y.'"/><text x="3" y="'.($y+4).'">'.round($maximum*(4-$i)/4).'</text>';
    }
    foreach (array_values($series) as $index=>$values) {
        $points=[];
        foreach ($values as $i=>$value) $points[]=round(38+948*$i/$last,1).','.round(128-116*$value/$maximum,1);
        $html.='<polyline class="series-'.$index.'" points="'.implode(' ',$points).'"/>';
    }
    $stride=max(1,(int)ceil(count($dates)/7));
    foreach ($dates as $i=>$label) {
        if ($i%$stride!==0 && $i!==$last) continue;
        $html.='<text x="'.round(38+948*$i/$last).'" y="151" text-anchor="'.($i===0?'start':($i===$last?'end':'middle')).'">'.h($label).'</text>';
    }
    foreach ($dates as $i=>$label) {
        $x=38+948*$i/$last;
        $half=474/$last;
        $left=max(38,$x-$half); $right=min(986,$x+$half);
        $tip=$details[$i]??$label;
        $html.='<rect class="analytics-hit" x="'.$left.'" y="8" width="'.($right-$left).'" height="126" tabindex="0" role="button" aria-label="'.h($tip).'" data-stat="'.h($tip).'"><title>'.h($tip).'</title></rect>';
    }
    return $html.'</svg>';
}
function analyticsScreen(array $u,array $ch): array {
    $tz=new DateTimeZone($u['timezone']);
    [$start,$end,$period,$available]=planPeriod($u,$ch,true);
    $utc=$start->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    $events=sql("SELECT kind, created FROM events WHERE channel_id=? AND created>=? AND kind IN ('stream.online','stream.offline') ORDER BY created,id",[$ch['id'],$utc])->fetchAll();
    $samples=sql("SELECT kind,FLOOR(UNIX_TIMESTAMP(created)/900) bucket,COUNT(*) count FROM events
        WHERE channel_id=? AND created>=? AND kind IN ('channel.follow','channel.subscribe','channel.chat.message','channel.ban','local.warning','da.donation','stream.online','stream.offline') GROUP BY kind,bucket",[$ch['id'],$utc])->fetchAll();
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
    $chart=str_repeat('<span class="heat calendar-spacer" aria-hidden="true"></span>',(int)$start->format('N')-1);
    $dates=[]; $series=[]; $details=[]; $monthHeaders=''; $lastMonth=''; $offset=(int)$start->format('N')-1; $dayIndex=0;
    $months=[1=>'Янв','Фев','Мар','Апр','Май','Июн','Июл','Авг','Сен','Окт','Ноя','Дек'];
    $enabled=sql("SELECT DISTINCT kind FROM subscriptions WHERE channel_id=? AND status='enabled'",[$ch['id']])->fetchAll(PDO::FETCH_COLUMN);
    $total=['channel.chat.message'=>0,'channel.follow'=>0,'channel.subscribe'=>0];
    for ($d=$start;$d<$end;$d=$d->modify('+1 day')) {
        $next=$d->modify('+1 day'); $date=$d->format('Y-m-d'); $seconds=0; $streams=0;
        foreach ($intervals as [$s,$e]) {
            $overlap=max(0,min($next->getTimestamp(),$e)-max($d->getTimestamp(),$s));
            $seconds+=$overlap; if ($overlap>0) $streams++;
        }
        $dayCounts=$counts[$date]??[];
        $dates[]=$d->format('d.m');
        foreach ($total as $kind=>&$amount) {
            $amount+=$dayCounts[$kind]??0;
            if (in_array($kind,$enabled,true)) $series[$kind][]=$dayCounts[$kind]??0;
        }
        unset($amount);
        $shade=$seconds===0?0:($seconds>=21600?4:($seconds>=14400?3:($seconds>=7200?2:1)));
        $known=$seconds>0 || isset($dayCounts['stream.online']) || isset($dayCounts['stream.offline']);
        $duration=$seconds>0?intdiv($seconds,3600).' ч '.intdiv($seconds%3600,60).' мин':($known?'0 ч':'Нет записей об эфире');
        $tip=[$d->format('d.m.Y'),'В эфире: '.$duration,'Эфиров в записях: '.($known?$streams:'—')];
        foreach (['channel.chat.message'=>'Сообщения','channel.follow'=>'Фолловеры','channel.subscribe'=>'Подписки','channel.ban'=>'Баны / муты','local.warning'=>'Предупреждения','da.donation'=>'Донаты'] as $kind=>$label) {
            $tip[]=$label.': '.(isset($dayCounts[$kind])?(string)$dayCounts[$kind]:($known && in_array($kind,$enabled,true)?'0':'—'));
        }
        $details[]=implode("\n",$tip);
        $chart.='<button type="button" class="heat heat-'.$shade.($known?'':' heat-unknown').'" data-stat="'.h(end($details)).'" title="'.h(end($details)).'" aria-label="'.h(end($details)).'"></button>';
        $month=$d->format('Y-m'); $col=intdiv($offset+$dayIndex,7);
        if ($lastMonth!==$month && ($dayIndex===0 || $d->format('N')==='1' || $d->format('d')==='01')) {
            $monthHeaders.='<span style="grid-column:'.($col+1).'">'.h($months[(int)$d->format('n')]).'</span>';
            $lastMonth=$month;
        }
        $dayIndex++;
    }
    $weeks=(int)ceil(($offset+$dayIndex)/7);
    $chart.=str_repeat('<span class="heat calendar-spacer" aria-hidden="true"></span>',$weeks*7-$offset-$dayIndex);
    $periodButtons='<div class="actions">';
    foreach (['week'=>'7 дней','month'=>'30 дней','quarter'=>'90 дней','year'=>'12 месяцев'] as $key=>$label) {
        if (in_array($key,$available,true)) $periodButtons.='<a class="button'.($key===$period?' primary':'').'" href="/panel/analytics?period='.$key.'">'.$label.'</a>';
    }
    $periodButtons.='</div>';
    $main=paneTitle('Аналитика','Активность стримов и события аудитории').'<link rel="stylesheet" href="/assets/analytics-heat.v1.css"><script defer src="/assets/analytics-heat.v1.js"></script><section class="box content analytics-history"><div class="section-head audience-heading"><h2>Активность стримов</h2>'.$periodButtons.'</div><small>'.$start->format('d.m.Y').'–'.$end->modify('-1 day')->format('d.m.Y').' · '.h($u['timezone']).'</small><div class="analytics-calendar-scroll"><div class="analytics-calendar" style="--weeks:'.$weeks.'"><div class="analytics-months">'.$monthHeaders.'</div><div class="analytics-weekdays" aria-hidden="true"><span>Пн</span><span>Вт</span><span>Ср</span><span>Чт</span><span>Пт</span><span>Сб</span><span>Вс</span></div><div class="calendar">'.$chart.'</div></div></div><div class="analytics-legend"><small>Время в эфире:</small>';
    foreach (['0 ч','до 2 ч','2–4 ч','4–6 ч','6+ ч'] as $shade=>$label) $main.='<small><i class="heat heat-'.$shade.'"></i>'.h($label).'</small>';
    $main.='<small><i class="heat heat-unknown"></i>Нет записей</small></div><small>Наведите курсор или нажмите на день. Статистика основана на зарегистрированных событиях.</small></section><section class="box content"><div class="section-head audience-heading"><h2>Динамика аудитории</h2></div><div class="audience-series">';
    $plotted=[];
    foreach (['channel.subscribe'=>'Подписки','channel.follow'=>'Фоллоу','channel.chat.message'=>'Сообщения'] as $kind=>$label) {
        $availableSeries=$series[$kind]??[];
        if ($availableSeries) $plotted[]=$availableSeries;
        $main.='<div><strong>'.($availableSeries?$total[$kind]:'—').'</strong> <small>'.h($label).'</small></div>';
    }
    $main.='</div>'.audienceGraph($plotted,$dates,$details).'<a class="subtle-link" href="/docs/analytics">Источники показателей →</a></section>';
    $top=sql("SELECT MAX(actor) actor,COUNT(*) c FROM events WHERE channel_id=? AND kind='channel.chat.message' AND created>=? GROUP BY actor_id ORDER BY c DESC LIMIT 5",[$ch['id'],$utc])->fetchAll();
    $side='<section class="box content"><h2>Аудитория</h2><h3>Активные зрители чата</h3>';
    foreach ($top as $entry) $side.='<div class="event-row"><b>'.h($entry['actor']).'</b><small>'.h($entry['c']).'</small></div>';
    $side.=($top?'':emptyText('Нет данных.')).'<h3>События</h3>';
    foreach (['channel.chat.message'=>'Все сообщения','channel.ban'=>'Все баны','channel.subscribe'=>'Все подписки','channel.follow'=>'Все фоллоу'] as $kind=>$label) $side.='<a class="button full" href="/panel/events?kind='.h($kind).'&amp;period='.h($period).'">'.h($label).' →</a>';
    return [$main,$side.'</section>'];
}
require_once __DIR__.'/highlights.php';
function miscScreen(array $u,array $ch): string {
    $tab=query('tab');$main=paneTitle('Прочее','Дополнительные инструменты').'<nav class="tabs"><a class="button'.($tab===''?' primary':'').'" href="/panel/misc">Модули</a><a class="button'.($tab==='clips'?' primary':'').'" href="/panel/misc?tab=clips">Нарезки</a></nav>';
    if($tab==='clips')return $main.highlightsScreen($u,$ch);
    if($tab==='telegram')return $main.announcementsScreen($u,$ch);
    $linked=telegramLinked($ch,pref($ch,'telegram'));$active=$linked&&empty(pref($ch,'telegram-pause')['paused']);
    return $main.'<section class="box content"><div class="event-row"><div><b>Telegram-бот · сообщения</b><small>'.($active?'Анонсы включены':($linked?'Приостановлено':'Не подключён')).'</small></div><div class="actions">'.($linked?actionForm('telegram-toggle',hidden('enable',$active?'0':'1').btn($active?'Выключить':'Включить',!$active)):'<a class="button primary" href="/panel/misc?tab=telegram">Включить</a>').'<a class="button" aria-label="Настройки Telegram" title="Настройки Telegram" href="/panel/misc?tab=telegram">'.studioIcon('settings').'</a></div></div><div class="event-row"><div><b>Автоматические нарезки</b><small>OBS · анализ звука и движения</small></div><a class="button" href="/panel/misc?tab=clips">Настроить</a></div></section>';
}
function announcementsScreen(array $u,array $ch): string {
        $draft=pref($ch,'telegram-draft')+telegramDefaults();
        $stream=data($ch['stream_json']??null);
        $example=['{channel}'=>$ch['twitch_login']?:'Ваш канал','{title}'=>$stream['title']??'Вечерний стрим','{category}'=>$stream['game_name']??'Общение','{stream_url}'=>$ch['twitch_login']?'https://www.twitch.tv/'.$ch['twitch_login']:'https://www.twitch.tv/'];
        $tg=pref($ch,'telegram');$linked=telegramLinked($ch,$tg);
        $challenge=pref($ch,'telegram-challenge');
        $main='<link rel="stylesheet" href="/assets/announce.v1.css"><script defer src="/assets/announce.v1.js"></script><section class="box content telegram-draft"><h2>Telegram · анонсы эфира</h2><p>'.($linked?'Готово: '.(empty(pref($ch,'telegram-pause')['paused'])?'анонсы включены.':'анонсы приостановлены.'):'Подключите канал в Telegram — текст и кнопка уже настроены.').'</p>';
        $account=telegramAccount($ch);
        $main.='<div class="event-row"><div><b>Telegram-аккаунт</b><small>'.($account?'Привязан · '.h(($account['username']??'')!==''?'@'.$account['username']:($account['display_name']?:'Telegram')):'Не привязан · сначала откройте бота через Start').'</small></div><div class="actions">'.(telegramBotId()!==''?actionForm('telegram-bot-link',btn($account?'Открыть бота':'Start в Telegram',true)):'<small>Бот недоступен</small>').($account?actionForm('telegram-account-unlink',btn('Отвязать аккаунт'),'','Отвязать Telegram-аккаунт? Анонсы в подключённом канале останутся активными.'):'').'</div></div>';
        $main.='<p><small>'.($account?'Управляйте привязкой канала, анонсами и предпросмотром в меню бота.':'Ссылка Start действует 5 минут и только один раз. После привязки появится меню «Добавить канал».').'</small></p>';
        if ($linked) {
            $main.='<div class="event-row"><b>Канал '.h($tg['title']??$tg['target']).'</b>'.actionForm('telegram-toggle',hidden('enable',empty(pref($ch,'telegram-pause')['paused'])?'0':'1').btn(empty(pref($ch,'telegram-pause')['paused'])?'Пауза':'Включить',!empty(pref($ch,'telegram-pause')['paused']))).actionForm('telegram-disconnect',btn('Отключить'),'','Отключить автоматические анонсы?').'</div>';
            $last=row("SELECT status,created FROM provider_jobs WHERE channel_id=? AND kind='telegram' AND JSON_UNQUOTE(JSON_EXTRACT(data,'$.binding'))=? ORDER BY id DESC LIMIT 1",[$ch['id'],$tg['binding']]);
            if ($last) $main.='<p>Последняя отправка: '.h(match($last['status']){'done'=>'опубликовано','pending'=>'ожидает обработки','dispatching'=>'результат ещё не подтверждён','failed'=>'не подтверждено или отклонено','ignored'=>'пропущено',default=>'не отправлено'}).' · '.h(displayTime($last['created'],$u['timezone'])).'</p>';
        }
        elseif (!empty($tg['target'])) $main.='<p>Требуется заново подтвердить права на канал. До подтверждения отправка приостановлена.</p>'.actionForm('telegram-disconnect',btn('Удалить прежнее подключение'));
        if (telegramBotId()==='' || !$ch['twitch_id'] || plan($ch)==='start') $main.='<p>'.h(!$ch['twitch_id']?'Сначала подключите Twitch.':(plan($ch)==='start'?'Анонсы доступны на тарифах Плюс и Про.':'Подключение временно недоступно.')).'</p>';
        else {
            if(!$linked)$main.='<div class="event-row"><div><b>Канал пока не добавлен</b><small>В личном меню Telegram нажмите «Добавить канал» и подтвердите права публикации.</small></div></div>';
            $main.='<details><summary>Ручное подключение (запасной способ)'.'</summary><p>Создайте код, назначьте бота администратором Telegram-канала с правом публикации и добавьте код отдельной строкой в описание канала. Код действителен 15 минут.</p>'.
                actionForm('telegram-code',btn('Создать код привязки'));
            if (($challenge['expires']??0)>time()) $main.='<p>Бот: <b>@'.h($challenge['username']).'</b></p><label>Код для описания канала<input readonly value="'.h($challenge['code']).'"></label>'.
                actionForm('telegram-connect','<label>Числовой ID канала<input name="target" placeholder="-100…" value="'.h($tg['target']??'').'" maxlength="20" required></label>'.btn('Проверить и подключить',true),'stack');
            $main.='</details>';
        }
        $main.='<div class="event-row"><div><b>Шаблон анонса</b><small>Название, категория и ссылка Twitch подставляются автоматически.</small></div>'.actionForm('telegram-reset-template',btn('Готовый шаблон'),'','Заменить пользовательский текст и оформление?').'</div>';
        $main.=
            '<div class="telegram-grid">'.actionForm('telegram-draft','<label>Текст анонса<textarea name="message" rows="6" maxlength="1800" required>'.h($draft['message']).'</textarea></label><p>Переменные <code>{channel}</code> <code>{title}</code> <code>{category}</code> <code>{stream_url}</code></p>'.
            '<fieldset><legend>Кнопка публикации</legend><label><input type="checkbox" name="button_on" value="1"'.($draft['button_on']?' checked':'').'> Добавить кнопку</label><label>Текст кнопки<input name="button" value="'.h($draft['button']).'" maxlength="48"></label><label>Ссылка кнопки (необязательно)<input type="url" name="button_url" placeholder="По умолчанию — эфир Twitch" value="'.h($draft['button_url']).'" maxlength="1500"></label><label>Стиль<select name="button_style">'.implode('',array_map(static fn($v,$label)=>'<option value="'.h($v).'"'.($v===$draft['button_style']?' selected':'').'>'.h($label).'</option>',['','primary','success','danger'],['Стандартный','Синий','Зелёный','Красный'])).'</select></label><label>ID премиум-эмодзи кнопки (необязательно)<input name="button_icon" inputmode="numeric" pattern="[0-9]{1,20}" value="'.h($draft['button_icon']).'" maxlength="20"></label></fieldset>'.
            '<fieldset><legend>Изображение</legend><label>Источник<select name="photo_mode">'.implode('',array_map(static fn($v,$label)=>'<option value="'.h($v).'"'.($v===$draft['photo_mode']?' selected':'').'>'.h($label).'</option>',['none','stream','url'],['Без изображения','Превью трансляции Twitch','Своя картинка по HTTPS-ссылке'])).'</select></label><label>Прямая ссылка на изображение<input type="url" name="photo_url" value="'.h($draft['photo_url']).'" maxlength="1500" placeholder="https://…/image.jpg"></label><small>С изображением текст шаблона — до 850 символов.</small></fieldset><p><small>Кастомный эмодзи в тексте: <code>[[emoji:ID]]</code>. Для канала нужны права Telegram на премиум-эмодзи; если они недоступны, бот использует обычный значок ✨.</small></p>'.btn('Сохранить анонс',true),'stack telegram-draft-form').
            '<div class="telegram-card" data-sample="'.h(j($example)).'"><small>Предпросмотр · пример данных</small><div class="telegram-preview-photo" id="telegram-preview-photo" hidden></div><p id="telegram-preview-text">'.h(strtr($draft['message'],$example)).'</p><span id="telegram-preview-button">'.h($draft['button']).' ↗</span></div></div></section>';
        return $main;
}
function settingsScreen(array $u,array $ch): string {
    $tabs=['check'=>'Проверка','security'=>'Безопасность','integrations'=>'Интеграции','finance'=>'Финансы','alerts'=>'Уведомления'];
    $tab=query('tab')?:'check';
    if (!isset($tabs[$tab])) $tab='security';
    $main=paneTitle('Настройки','Управление аккаунтом STREOPS').'<nav class="tabs" aria-label="Настройки">';
    foreach ($tabs as $key=>$label) $main.='<a class="button'.($tab===$key?' primary':'').'" href="/panel/settings?tab='.$key.'">'.h($label).'</a>';
    $main.='</nav><section class="box content"><h2>'.h($tabs[$tab]).'</h2>';
    if ($tab==='check') {
        if (query('fragment')==='1') jsonOut(['html'=>streamChecks($ch),'channel'=>(string)$ch['id']]);
        $main.='<div id="stream-checks" data-channel="'.h($ch['id']).'">'.streamChecks($ch).'</div><p id="check-notice" role="status"></p><div class="actions"><button type="button" class="button" id="refresh-checks">Проверить сейчас</button><a class="button" href="/docs">Инструкции</a></div>';
    }
    if ($tab==='integrations') {
        $status=$ch['twitch_id']?'@'.$ch['twitch_login']:('Канал, чат и события трансляции');
        $count=(int)row("SELECT COUNT(DISTINCT kind) c FROM subscriptions WHERE channel_id=? AND status='enabled'",[$ch['id']])['c'];
        $main.='<div class="event-row"><div><b>Twitch</b><small>'.h($status).'</small><small>'.h(twitchReady()?($ch['twitch_id']?($count?'Канал подключён':'Ожидаем события канала'):'Готов к авторизации'):'Подключение временно недоступно').'</small></div><div class="actions">'.
            (twitchReady()?actionForm('twitch-connect',btn($ch['twitch_id']?'Повторить авторизацию':'Подключить',true)):'<a class="button" href="/docs/twitch">Инструкция</a>').
            ($ch['twitch_id']?actionForm('twitch-disconnect',btn('Отключить'),'','Отозвать доступ Twitch и удалить историю Twitch и ссылки виджетов?'):'').'</div></div>';
        $main.='<div class="event-row"><div><b>OBS Studio</b><small>Источники для виджетов на стриме</small></div><a class="button" href="/panel/widgets">Виджеты</a></div>';
        $main.=daCard($ch);
        foreach (['discord'=>'Discord'] as $provider=>$name) {
            if(providerCredential($provider)==='')continue;
            $target=pref($ch,$provider)['target']??'';
            $main.='<div class="event-row"><div><b>'.$name.'</b><small>'.h($target?:'Анонсы начала эфира').'</small></div><small>'.h(providerCredential($provider)===''?'Требуется ключ бота':($target?'Канал настроен':'Готов к настройке')).'</small></div>';
            if (providerCredential($provider)!=='') {
                $main.='<details><summary>Настроить '.$name.'</summary>'.actionForm('announce',hidden('provider',$provider).
                    '<label>ID канала или чата<input name="target" value="'.h($target).'" maxlength="24"></label>'.
                    '<p>Пустой ID отключает анонсы. Отправка доступна на тарифах Плюс и Про.</p>'.btn('Проверить и сохранить',true),'stack').'</details>';
            }
        }
        if(providerCredential('faceit')!==''){
        $faceit=pref($ch,'faceit');
        $main.='<div class="event-row"><div><b>FACEIT</b><small>'.h($faceit['nickname']??'Профиль игрока и статистика матчей').'</small></div><small>'.h(providerCredential('faceit')===''?'Требуется ключ API':(isset($faceit['nickname'])?'Elo '.($faceit['elo']??'—').' · Матчи '.($faceit['matches']??'—'):'Готов к настройке')).'</small></div>';
        if (providerCredential('faceit')!=='') $main.='<details><summary>Настроить FACEIT</summary>'.actionForm('faceit',
            '<label>Никнейм<input name="nickname" value="'.h($faceit['nickname']??'').'" maxlength="32"></label><p>Пустой никнейм отключает профиль.</p>'.btn('Проверить и сохранить',true),'stack').'</details>';
        }
    }
    if ($tab==='finance') {
        $main.='<p>Ваш тариф — <strong>Про</strong>. Сейчас он доступен всем пользователям.</p><p>Приём оплаты и выплаты закрыты до подключения утверждённого провайдера и публикации условий.</p><div class="metrics three"><div class="rail"><small>Баланс для оплаты</small><strong>—</strong></div><div class="rail"><small>Доступно к выводу</small><strong>—</strong></div><div class="rail"><small>Бонусы</small><strong>—</strong></div></div><div class="actions"><a class="button" href="/plans">Тарифы</a><a class="button" href="/panel/invites">Промокоды и приглашения</a></div>';
    }
    if ($tab==='alerts') {
        $main.='<p>Системные уведомления доступны в кабинете. Email используется для операций с аккаунтом.</p><a class="button" href="/panel/notifications">Центр уведомлений</a>';
    }
    if ($tab==='security') {
        $main.=accountSecurity($u);
        $zones='';
        foreach (DateTimeZone::listIdentifiers() as $zone) $zones.='<option'.($zone===$u['timezone']?' selected':'').'>'.h($zone).'</option>';
        $main.='<div class="event-row"><div><b>Вход через Twitch</b><small>'.($u['totp']?'Дополнительный код STREOPS включён':'Защита входа управляется в Twitch').'</small></div></div>';
        $main.='<details><summary>Часовой пояс · '.h($u['timezone']).'</summary>'.actionForm('timezone','<label>Часовой пояс<select name="timezone">'.$zones.'</select></label><button id="local-timezone" class="button" type="button" hidden>Подставить часовой пояс устройства</button>'.btn('Сохранить'),'stack').'</details>';
        $main.='<h3>Действующие сессии</h3><p>Здесь показаны только авторизации с доступной серверной сессией. Закрытие вкладки не завершает вход — используйте кнопку «Выйти».</p>';
        $sessions=sql('SELECT id,created,last_seen FROM sessions WHERE user_id=? AND last_seen>? AND created>? ORDER BY last_seen DESC LIMIT 100',[$u['id'],future(-2592000),future(-7776000)])->fetchAll();
        $other=(int)(row('SELECT COUNT(*) c FROM sessions WHERE user_id=? AND id<>?',[$u['id'],$_SESSION['sid']])['c']??0);
        if ($other>0) $main.=actionForm('sessions-other',btn('Завершить все другие сессии'),'','Выйти из STREOPS на всех других устройствах?');
        $unverified=0;
        foreach ($sessions as $entry) {
            $current=hash_equals($_SESSION['sid'],$entry['id']);
            $meta=$current?['device'=>sessionDevice((string)($_SERVER['HTTP_USER_AGENT']??''))]:sessionInfo($entry['id'],(int)$u['id']);
            if (!$meta) {$unverified++;continue;}
            $status=$current?'Это устройство':($entry['last_seen']>future(-600)?'Недавно активна':'Авторизация сохранена');
            $main.='<div class="event-row"><div><b>'.h($meta['device']).' · '.h($status).'</b><small>Вход: '.h(displayTime($entry['created'],$u['timezone'])).' · Последняя активность: '.h(displayTime($entry['last_seen'],$u['timezone'])).'</small></div>'.($current?actionForm('logout',btn('Выйти')):actionForm('session-revoke',hidden('id',$entry['id']).btn('Завершить'),'','Завершить эту сессию?')).'</div>';
        }
        if ($unverified) $main.='<p><small>Неподтверждённые или устаревшие записи: '.h($unverified).'. Они не показываются как действующие. Чтобы отозвать все старые авторизации, используйте кнопку выше.</small></p>';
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
    $titles=['/panel'=>'Главная','/panel/moderation'=>'Модерация','/panel/rules'=>'Правила','/panel/viewer'=>'Зритель','/panel/analytics'=>'Аналитика','/panel/music'=>'Музыка','/panel/widgets'=>'Виджеты','/panel/announcements'=>'Прочее','/panel/misc'=>'Прочее','/panel/ads'=>'Реклама','/panel/settings'=>'Настройки','/panel/notifications'=>'Уведомления','/panel/events'=>'События','/panel/invites'=>'Промокоды и приглашения','/panel/team'=>'Команда'];
    switch ($path) {
        case '/panel': [$main,$aside]=homeScreen($u,$ch); break;
        case '/panel/moderation': [$main,$aside]=moderationScreen($u,$ch); break;
        case '/panel/analytics': [$main,$aside]=analyticsScreen($u,$ch); break;
        case '/panel/music': [$main,$aside]=musicScreen($ch); break;
        case '/panel/widgets': $main=widgetsScreen($ch); break;
        case '/panel/announcements': go('/panel/misc?tab=telegram');
        case '/panel/misc': $main=miscScreen($u,$ch); break;
        case '/panel/team': $main=teamScreen($u,$ch); break;
        case '/panel/settings': $main=settingsScreen($u,$ch); break;
        case '/panel/notifications': $main=notificationsScreen($u); break;
        case '/panel/events': $main=eventsScreen($u,$ch); break;
        case '/panel/rules': $main=ruleScreen($ch); break;
        case '/panel/viewer': $main=viewerScreen($u,$ch); break;
        case '/panel/ads': $main=paneTitle('Реклама','Инструменты канала').'<section class="box content"><p>Рекламные операции недоступны.</p></section>'; break;
        case '/panel/invites': $main=paneTitle('Промокоды и приглашения','Предложения STREOPS').'<section class="box content"><p>Активация промокодов и выдача приглашений откроются после утверждения правил.</p><a class="button" href="/legal/invites">Правила приглашений</a></section>'; break;
        default: missingPage(true);
    }
    if ($error) $main='<p class="error" role="alert">'.h($error).'</p>'.$main;
    shell($u,$path,$titles[$path]??'Страница не найдена',$main,$aside);
}
