<?php
declare(strict_types=1);

require_once __DIR__.'/radio_view.php';

function musicGlyph(string $key): string {
    return '<img src="/assets/music/'.$key.'.svg" alt="">';
}
function playerIcon(string $key): string {
    $paths=[
        'imgPrev'=>'<path d="M5 5v14"/><path fill="currentColor" stroke="none" d="M19 4 7 12l12 8z"/>',
        'imgNext'=>'<path d="M19 5v14"/><path fill="currentColor" stroke="none" d="m5 4 12 8-12 8z"/>',
        'imgBack'=>'<path d="M4 10a8.6 8.6 0 1 1 .8 6M4 4v6h6"/>',
        'imgForward'=>'<path d="M20 10a8.6 8.6 0 1 0-.8 6M20 4v6h-6"/>',
        'imgPause'=>'<path class="a-play" fill="currentColor" stroke="none" d="M6 3.9a1 1 0 0 1 1.55-.84L21 11.16a1 1 0 0 1 0 1.68L7.55 20.94A1 1 0 0 1 6 20z"/><path class="a-pause" stroke-width="4" d="M8 5v14M16 5v14"/>',
        'imgSound'=>'<path d="M3 9h4l5-4v14l-5-4H3z"/><path class="a-loud" d="M15.5 8.5a5 5 0 0 1 0 7M18.5 5a10 10 0 0 1 0 14"/><path class="a-muted" d="m16 10 5 5m0-5-5 5"/>',
        'imgStop'=>'<rect x="5" y="5" width="14" height="14" rx="2" fill="currentColor" stroke="none"/>',
        'dislike'=>'<circle cx="12" cy="12" r="9"/><path d="M8 12h8"/>',
        'love'=>'<path d="M20.5 5.8a5.4 5.4 0 0 0-7.7 0l-.8.8-.8-.8a5.45 5.45 0 0 0-7.7 7.7L12 21l8.5-7.5a5.4 5.4 0 0 0 0-7.7Z"/>',
    ];
    $seconds=in_array($key,['imgBack','imgForward'],true)?'<text x="12" y="16" stroke="none" fill="currentColor" font-size="8" text-anchor="middle" font-weight="700">10</text>':'';
    return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'.$paths[$key].$seconds.'</svg>';
}
function musicDialog(string $id,string $title,string $content): string {
    return '<dialog class="box song-dialog" id="'.$id.'" aria-label="'.h($title).'"><header><h2>'.h($title).'</h2><form method="dialog"><button class="button">Закрыть</button></form></header>'.$content.'</dialog>';
}
function deckButton(string $key,string $label,bool $off=false,bool $submit=false,string $attrs=''): string {
    return '<button type="'.($submit?'submit':'button').'" class="button song-icon" '.($submit?'':'data-player="'.$key.'" ').'aria-label="'.h($label).'" title="'.h($label).'"'.($off?' disabled':'').$attrs.'>'.playerIcon($key).'</button>';
}
function audioDeck(array $ch,?array $current,?array $next,array $mix): string {
    $output=musicOutput($ch);
    $mode=$output['mode'];
    $browser=$mode==='browser';
    $id=(int)($current['id']??0);
    $usable=$id && ($browser || $mode==='obs');
    $seen=$mode==='obs'?pref($ch,'music-widget-seen'):[];
    if ((int)($seen['song']??0)!==$id) $seen=[];
    $title='Выберите трек'; $artist='Найдите песню ниже или вставьте ссылку';
    if ($current) [$title,$artist]=trackParts($current);
    elseif ($next) { $title='Очередь готова'; $artist='Далее · '.$next['title']; }
    $status=match($mode) {
        'handoff'=>'Переключение…','offline'=>'Нет связи с OBS',
        'obs'=>$id?($seen?$output['report']:'Ожидание OBS'):'Нет трека',
        default=>$id?'Загрузка':'Нет трека',
    };
    $main='<section id="music-player" aria-label="Аудиоплеер" data-channel="'.h($ch['id']).'" class="box song-player" data-route="'.$mode.'" data-track="'.$id.'-'.h($current['video_id']??($next['id']??'')).'-'.$mode.'" data-id="'.$id.'"><div class="song-deck">'.
        '<header class="deck-top"><div class="deck-state" data-position="'.h($seen['position']??0).'" data-duration="'.h($seen['duration']??0).'" data-state="'.h($seen['state']??'').'"><span data-playback>'.h($status).'</span>'.($id?'<span class="deck-source">'.songLabel($current).'</span>':'').'</div>'.
        '<div class="song-output" role="group" aria-label="Куда выводить звук">'.actionForm('music-output',hidden('mode','browser').'<button class="button" aria-pressed="'.($browser?'true':'false').'">Браузер</button>').
        actionForm('music-output',hidden('mode','obs').'<button class="button" aria-pressed="'.($mode==='obs'?'true':'false').'"'.($output['connected']?'':' disabled title="Подключите виджет «Текущий трек»"').'>В эфир · OBS</button>').'</div></header>'.
        '<div class="deck-art">'.coverTag($ch,$current??$next??[],'',true).'</div>'.
        '<div class="deck-meta"><div><h2>'.h($title).'</h2><p>'.h($artist?:($current?songLabel($current):'')).'</p></div>';
    $negative=pref($ch,'song-dislikes');
    if ($id) {
        $down=isset($negative[$current['url']]);
        $main.='<div class="track-reactions">'.
            actionForm('song-favorite',hidden('id',$id).hidden('url',$current['url']).hidden('reaction',$down?'restore':'dislike').
                deckButton('dislike',$down?'Снять дизлайк':'Не нравится',false,true,' aria-pressed="'.($down?'true':'false').'"')).
            actionForm('song-favorite',hidden('id',$id).deckButton('love','Избранное',false,true,' aria-pressed="'.(in_array($current['url'],pref($ch,'song-favorites'),true)?'true':'false').'"')).'</div>';
    }
    $main.='</div><div class="song-seek"><output data-clock>0:00</output><input type="range" min="0" max="100" step="0.1" value="0" aria-label="Позиция трека" data-seek disabled><output data-length>–:––</output></div><div class="song-transport">'.
        deckButton('imgPrev','В начало трека',!$usable).deckButton('imgBack','Назад на 10 секунд',!$usable);
    if (!$id && $next) {
        $main.=actionForm('track-change',hidden('id',$next['id']).hidden('operation','play').deckButton('imgPause','Начать очередь',false,true,' data-start-queue'));
    } else $main.=deckButton('imgPause','Воспроизвести',!$usable);
    $main.=deckButton('imgForward','Вперёд на 10 секунд',!$usable);
    $main.='<div class="deck-next">'.($id && ($next || $mix['enabled'])?
        actionForm('mix-next',hidden('id',$id).deckButton('imgNext','Следующий трек',false,true)):
        deckButton('imgNext','Следующий трек',true)).'</div>';
    $main.=$id?actionForm('track-change',hidden('id',$id).hidden('operation','skip').deckButton('imgStop','Остановить',false,true)):deckButton('imgStop','Остановить',true);
    $main.='</div><div class="song-volume">'.deckButton('imgSound','Выключить звук',!$usable).'<input type="range" min="0" max="100" value="75" aria-label="Громкость" data-volume'.(!$usable?' disabled':'').'><output data-percent>75%</output></div></div>';
    if ($mode==='obs') {
        $audio=pref($ch,'music-audio')+['volume'=>75,'quiet'=>false];
        $main.=actionForm('music-audio',hidden('volume',$audio['volume']).hidden('quiet',$audio['quiet']?'1':'0').hidden('id',$id),'music-audio');
    }
    if ($browser && $id) {
        $main.='<button type="button" class="button song-start" hidden>Включить трек</button>'.
            songMedia($current).actionForm('song-ended',hidden('id',$id).hidden('video',$current['video_id']).hidden('failed',0),'song-ended');
    }
    $note=match($mode) {
        'handoff'=>'Ожидаем остановки OBS…','offline'=>'Виджет отключился. Выберите браузер или заново подключите OBS.',
        'obs'=>'Звук идёт только в OBS. Команды могут занимать несколько секунд.',
        default=>$output['connected']?'OBS подключён. Сейчас звук идёт в браузере.':'Для эфира подключите <a href="/panel/widgets">виджет «Текущий трек»</a> в OBS.',
    };
    return $main.fadePlan($ch,$current,$next).'<small class="song-route-note">'.$note.'</small></section>';
}
function musicContent(array $ch,bool $withLibrary=false): string {
    $items=sql("SELECT * FROM tracks WHERE channel_id=? AND status IN ('queued','playing') ORDER BY position,id LIMIT 101",[$ch['id']])->fetchAll();
    $current=null; $queue=[]; $next=null;
    foreach ($items as $item) {
        if ($item['status']==='playing' && audioTrack($item)) $current=$item;
        else { $queue[]=$item; if (!$next && $item['video_id'] && audioTrack($item)) $next=$item; }
    }
    $mix=mixOptions($ch);
    $main=audioDeck($ch,$current,$next,$mix);
    if ($withLibrary) $main.=libraryControls($ch).'<div id="song-feedback" role="status"></div>';
    $main.=mixBar($ch,$mix,$current).'<section class="box song-queue" id="music-queue"><header><h2>Очередь заказов</h2><small aria-label="Количество заказов">'.count($queue).'</small></header>';
    foreach ($queue as $i=>$item) {
        $rejected=str_starts_with($item['url'],'yt:') && ytVerdict(substr($item['url'],3))===false;
        $ready=!$rejected && $item['video_id'] && audioTrack($item);
        [$name,$artist]=trackParts($item);
        $main.='<article>'.coverTag($ch,$item).'<div class="queue-info"><b>'.h($name).'</b><small>'.h(implode(' · ',array_filter([$artist,$item['requester_id']?'Зритель '.$item['requester_id']:'Владелец',$ready?songLabel($item):($rejected?'Нужна другая версия':'На проверке')]))).'</small></div><div class="actions">';
        if (!$ready) {
            if (!$rejected && str_starts_with($item['url'],'yt:')) {
                $main.=actionForm('track-source',hidden('id',$item['id']).hidden('url',$item['url']).btn('Одобрить'));
            } else {
                $suggest=!str_starts_with($item['title'],'YouTube · ')?$item['title']:'';
                $main.='<details><summary class="button">Найти на YouTube</summary><p>Укажите название из выбранного источника.</p>'.
                    actionForm('track-source',hidden('id',$item['id']).'<input name="url" required maxlength="700" aria-label="Аудиоверсия" placeholder="Трек или ссылка" value="'.h($suggest).'">'.btn('Заменить',true),'stack').'</details>';
            }
        }
        foreach (['up'=>'↑','down'=>'↓','skip'=>'Пропустить','play'=>'Включить'] as $op=>$label) {
            if ($op==='play' && !$ready) continue;
            $startOnUp=$op==='up' && !$i && !$current && $ready && !$item['requester_id'];
            if ($startOnUp) $label='↑ Запустить';
            $main.=actionForm('track-change',hidden('id',$item['id']).hidden('operation',$op).'<button class="button" data-queue-action="'.$op.'" aria-label="'.h(($startOnUp?'Запустить':['up'=>'Поднять','down'=>'Опустить','play'=>'Воспроизвести','skip'=>'Пропустить'][$op]).' · '.$item['title']).'"'.(($op==='up' && !$i && !$startOnUp)||($op==='down' && $i===count($queue)-1)?' disabled':'').'>'.$label.'</button>');
        }
        $main.='</div></article>';
    }
    return $main.($queue?'':'<div class="silver-empty"><span>Очередь пуста</span><button class="button" type="button" data-open-dialog="song-add">+ Добавить трек</button></div>').'</section>';
}
function musicScreen(array $ch): array {
    if (query('engine')!=='') waveRead($ch,query('engine'));
    if (query('jamendo')!=='') jamendoStream($ch);

    if (query('song-name')!=='') resolveEdition($ch,query('song-name'));
    if (query('catalog-search')!=='') catalogResults($ch,query('catalog-search'));
    if (query('audio')!=='') libraryStream($ch);
    if (query('cover')!=='') libraryCover($ch,query('cover'));
    if (query('picks')==='1') jsonOut(['html'=>mixSuggestions($ch),'channel'=>(string)$ch['id']]);
    ytReviewSaved($ch);
    if (row("SELECT id FROM tracks WHERE channel_id=? AND ".unavailableOrders()." LIMIT 1",[$ch['id']])) {
        atomic(function() use ($ch) {
            row('SELECT id FROM channels WHERE id=? FOR UPDATE',[$ch['id']]);
            reviewVideoOrders($ch);
        });
    }
    $opts=songOptions($ch);
    $main='<header class="music-head"><h1>Музыка</h1><div role="group" aria-label="Медиатека">'.
        '<button type="button" class="button" data-open-dialog="song-favorites">Избранное</button>'.
        '<button type="button" class="button" data-open-dialog="song-history">История</button>'.
        '<button type="button" class="button" data-open-dialog="library-dialog">Мои MP3</button></div></header>'.musicContent($ch,true).mixSuggestions($ch).mixDialog($ch);
    $taste=mixProfile($ch);
    $side='<section class="box taste-links"><h2>Моя музыка</h2>';
    foreach (['artists'=>['Исполнители',count($taste['artists']).' из 20'],'genres'=>['Жанры',count($taste['genres']).' выбрано'],'wave'=>['Автоподбор',mixOptions($ch)['enabled']?'Включён':'Выключен']] as $pane=>[$title,$value]) {
        $side.='<button type="button" data-open-dialog="mix-dialog" data-mix-pane="'.$pane.'">'.h($title).'<small>'.h($value).' ›</small></button>';
    }
    $side.='</section><section class="box song-side"><h2>Заказы зрителей</h2><nav aria-label="Управление заказами">';
    foreach (['song-add'=>'Добавить заказ','song-settings'=>'Правила заказов'] as $id=>$label) $side.='<button class="button" data-open-dialog="'.$id.'">'.$label.'</button>';
    $side.='</nav>';
    $methods=['Баллы канала'=>$opts['reward']?'Награда подключена':'Награда не настроена','Команда в чате'=>$opts['chat']?'!song название или ссылка':'Выключена'];
    $side.='<dl class="order-methods">';
    foreach ($methods as $name=>$value) $side.='<div><dt>'.h($name).'</dt><dd>'.h($value).'</dd></div>';
    $side.='</dl><p>В поиске нажмите «Слушать», чтобы включить трек с YouTube, или «+», чтобы добавить его в очередь.</p></section>';
    $settings='<h3>Способы заказа</h3><label>ID награды за баллы Twitch<input name="reward" placeholder="ID награды Twitch" maxlength="36" value="'.h($opts['reward']).'"></label><label class="check"><input type="checkbox" name="chat" value="1"'.($opts['chat']?' checked':'').'> Команда чата !song</label><h3>Лимиты для зрителей</h3><div class="song-limits">';
    foreach (['minutes'=>['Макс. длина, мин',1,60],'cooldown'=>['Между заказами, сек.',0,3600],'limit'=>['Заказов на зрителя',1,20]] as $key=>[$label,$min,$max]) $settings.=field($label,$key,'number','min="'.$min.'" max="'.$max.'" value="'.h($opts[$key]).'"');
    $settings.='</div><label class="check"><input type="checkbox" name="autocheck" value="1"'.($opts['autocheck']?' checked':'').'> Автоматически включать проверенные заказы</label><p>Выключите, чтобы подтверждать заказы зрителей вручную. Свои треки можно запускать сразу.</p>';
    foreach (['duplicates'=>'Блокировать повторы в текущей очереди','review'=>'Проверять ссылки Яндекс Музыки из чата вручную'] as $name=>$label) {
        $settings.='<label class="check"><input type="checkbox" name="'.$name.'" value="1"'.($opts[$name]?' checked':'').'>'.$label.'</label>';
    }
    $seconds=empty($opts['yt_fade'])?4:(int)$opts['fade'];
    $settings.='<h3>Воспроизведение</h3><label>Плавный переход<select name="fade">';
    foreach ([0,2,4,6,8] as $length) $settings.='<option value="'.$length.'"'.($length===$seconds?' selected':'').'>'.($length?$length.' сек.':'Выключен').'</option>';
    $settings.='</select></label><small>Громкость плавно снижается в конце трека и нарастает в начале следующего. Загрузка видео может занять время.</small>';
    $settings.='<h3>YouTube</h3><p>Видео воспроизводится в браузере или в подключённом виджете OBS. Выберите один выход. Для поиска по названию нужен YouTube Data API v3.</p>'.btn('Сохранить',true);
    $side.=musicDialog('song-settings','Настройки заказов',actionForm('song-options',$settings,'stack'));
    $files='<p>Загрузите свои треки для непрерывного воспроизведения во всех разделах сайта. MP3 до 20 МБ.</p>';
    $files.=str_replace('<form method=', '<form enctype="multipart/form-data" method=',actionForm('library',
        hidden('op','upload').'<label>Файл MP3<input type="file" name="audio" accept=".mp3,audio/mpeg" required></label><label>Исполнитель и песня<input name="title" maxlength="160" placeholder="Из тегов файла"></label>'.btn('Загрузить',true),'stack'));
    foreach (array_reverse(pref($ch,'library'),true) as $key=>$name) {
        $url='library:'.$key;
        $files.='<div class="event-row">'.coverTag($ch,['url'=>$url]).'<b>'.h($name).'</b>'.
            actionForm('track-add',hidden('url',$url).'<button class="button" name="intent" value="now">Слушать</button><button class="button" name="intent" value="queue">В очередь</button>').
            actionForm('library',hidden('op','delete').hidden('key',$key).btn('Удалить'),'','Удалить файл из фонотеки?').'</div>';
    }
    $side.=musicDialog('library-dialog','Мои MP3',$files);
    $history='';
    foreach (sql("SELECT title,url,status FROM tracks WHERE channel_id=? AND status IN ('played','skipped') ORDER BY id DESC LIMIT 20",[$ch['id']]) as $item) $history.='<div class="event-row">'.coverTag($ch,$item).'<b>'.h($item['title']).'</b><small>'.($item['status']==='played'?'Воспроизводился':'Пропущен').'</small></div>';
    $side.=musicDialog('song-history','История заказов',$history?:emptyText('История пуста.'));
    $fav='';
    $savedTitles=pref($ch,'wave-liked');
    foreach (pref($ch,'song-favorites') as $url) {
        $item=row('SELECT title,url FROM tracks WHERE channel_id=? AND url=? ORDER BY id DESC LIMIT 1',[$ch['id'],$url]);
        if (!$item && isset($savedTitles[$url])) $item=['url'=>$url,'title'=>$savedTitles[$url]];
        $fav.='<div class="event-row">'.($item?coverTag($ch,$item):'').'<b>'.h($item['title']??'Недоступная запись').'</b>';
        if ($item && !str_starts_with($url,'yt:')) {
            $fav.='<button type="button" class="button" data-find-favorite="'.h($url).'">Найти версию</button>';
        } elseif ($item) {
            $fav.=audioTrack($item)?actionForm('track-add',hidden('title',$item['title']).hidden('url',$url).btn('В очередь')):actionForm('track-add',hidden('query',$item['title']).btn('Найти аудиоверсию'));
        }
        $fav.=actionForm('song-favorite',hidden('reaction','remove').hidden('url',$url).btn('Убрать')).'</div>';
    }
    $fav=$fav?:emptyText('Нажмите сердце у играющего трека.');
    $negative=pref($ch,'song-dislikes');
    if ($negative) {
        $fav.='<h3>Не нравится</h3><small>Эти записи исключены из микса. Похожие песни будут попадаться реже.</small>';
        foreach (array_reverse($negative,true) as $url=>$title)
            $fav.='<div class="event-row"><b>'.h($title).'</b>'.actionForm('song-favorite',hidden('reaction','restore').hidden('url',$url).btn('Снять дизлайк')).'</div>';
    }
    $fav.=wavePrivacy($ch);
    return [$main,$side.musicDialog('song-favorites','Избранные треки',$fav)];
}
