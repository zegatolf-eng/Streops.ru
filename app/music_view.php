<?php
declare(strict_types=1);

require_once __DIR__.'/radio_view.php';

function youtubeFrame(string $video,?string $song=null): string {
    if (!preg_match('/^[a-zA-Z0-9_-]{11}$/D',$video)) return '';
    return '<iframe title="YouTube" data-youtube="'.h($video).'"'.($song===null?'':' data-song="'.h($song).'"').' referrerpolicy="strict-origin" allow="autoplay; encrypted-media; fullscreen; picture-in-picture" allowfullscreen></iframe><div class="youtube-status" role="status" hidden></div>';
}
function musicGlyph(string $key): string {
    return '<img src="/assets/music/'.$key.'.svg" alt="">';
}
function musicDialog(string $id,string $title,string $content): string {
    return '<dialog class="box song-dialog" id="'.$id.'" aria-label="'.h($title).'"><header><h2>'.h($title).'</h2><form method="dialog"><button class="button">Закрыть</button></form></header>'.$content.'</dialog>';
}
function musicContent(array $ch): string {
    $items=sql("SELECT * FROM tracks WHERE channel_id=? AND status IN ('queued','playing') ORDER BY position,id LIMIT 101",[$ch['id']])->fetchAll();
    $current=null; $queue=[]; $next=null;
    foreach ($items as $item) {
        if ($item['status']==='playing') $current=$item;
        else { $queue[]=$item; if (!$next && $item['video_id']) $next=$item; }
    }
    $output=musicOutput($ch);
    $mix=mixOptions($ch);
    $browser=$output['mode']==='browser';
    $id=$current['id']??0;
    if ($output['mode']==='handoff') $output['report']='Переключение…';
    $control=static fn($key,$label,$off=false)=>'<button type="button" class="button song-icon" data-player="'.$key.'" aria-label="'.$label.'" title="'.$label.'"'.($off?' disabled':'').'>'.musicGlyph($key).'</button>';
    $title=$current['title']??'Очередь пуста';
    $main='<section id="music-player" data-channel="'.h($ch['id']).'" class="box song-player" data-route="'.$output['mode'].'" data-track="'.h($id).'-'.h($current['video_id']??'').'-'.$output['mode'].'"><div class="song-cover"><span aria-hidden="true">♫</span><b>'.($current?songLabel($current):'STREOPS').'</b></div><div class="song-deck"><small data-playback>'.(!$id?'Нет трека':($browser?'Загрузка':($output['mode']==='offline'?'Вывод остановлен':((string)$output['song']===(string)$id?h($output['report']):'Ожидание OBS')))).'</small><header><h2>'.h($title).'</h2>';
    if ($current) $main.=actionForm('song-favorite',hidden('id',$id).'<button class="button song-icon" aria-label="Избранное" aria-pressed="'.(in_array($current['url'],pref($ch,'song-favorites'),true)?'true':'false').'">'.musicGlyph('img7').'</button>');
    $main.='<div class="song-output">'.actionForm('music-output',hidden('mode','browser').'<button class="button" aria-pressed="'.($browser?'true':'false').'">Браузер</button>').actionForm('music-output',hidden('mode','obs').'<button class="button" aria-pressed="'.($output['mode']==='obs'?'true':'false').'"'.($output['connected']?'':' disabled').'>В эфир · OBS</button>').'</div></header><small>'.($current?songLabel($current):'Добавьте трек или выберите его в очереди').'</small><div class="song-seek">'.$control('imgBack','Назад на 10 секунд',!$id || !$browser).'<output data-clock>0:00</output><input type="range" min="0" max="100" value="0" aria-label="Позиция трека" data-seek disabled><output data-length>0:00</output>'.$control('imgForward','Вперёд на 10 секунд',!$id || !$browser).'</div><div class="song-transport">'.$control('imgPrev','В начало трека',!$id || !$browser).$control('imgPause','Воспроизведение или пауза',!$id || !$browser);
    $main.=$id?actionForm('track-change',hidden('id',$id).hidden('operation','skip').'<button class="button song-icon" aria-label="Остановить">'.musicGlyph('imgStop').'</button>'):$control('imgStop','Остановить',true);
    if ($id && ($next || $mix['enabled'])) {
        $main.=actionForm('mix-next',hidden('id',$id).'<button class="button song-icon" aria-label="Следующий трек">'.musicGlyph('imgNext').'</button>');
    } elseif ($next) {
        $main.=actionForm('track-change',hidden('id',$next['id']).hidden('operation','play').'<button class="button song-icon" aria-label="Начать очередь">'.musicGlyph('imgNext').'</button>');
    } else $main.=$control('imgNext','Следующий трек',true);
    $main.='<div class="song-volume">'.$control('imgSound','Включить или выключить звук',!$id).'<input type="range" min="0" max="100" value="75" aria-label="Громкость" data-volume'.(!$id?' disabled':'').'></div></div></div>';
    if ($output['mode']==='obs') {
        $audio=pref($ch,'music-audio')+['volume'=>75,'quiet'=>false];
        $main.=actionForm('music-audio',hidden('volume',$audio['volume']).hidden('quiet',$audio['quiet']?'1':'0'),'music-audio');
    }
    if ($browser && $current && $current['video_id']) {
        $main.='<button type="button" class="button song-start" hidden>▶ Включить трек</button>';
        $main.=songMedia($current).actionForm('song-ended',hidden('id',$id).hidden('failed',0),'song-ended');
    }
    if ($current && songLabel($current)==='YouTube') {
        $query=soundReady() && !str_starts_with($title,'YouTube · ')?$title:'';
        $main.='<details class="switch-sc"><summary>Не работает YouTube? Перейти на SoundCloud</summary>'.actionForm('sound-replace',hidden('id',$id).'<input required name="query" aria-label="Замена на SoundCloud" placeholder="Ссылка SoundCloud или название" value="'.h($query).'">'.btn('Заменить трек'),'studio-search').'</details>';
    }
    $main.='<small class="song-route-note">'.($output['mode']==='handoff'?'Ожидаем остановки OBS. ': '').($output['mode']==='offline'?'Связь с OBS потеряна. Выберите браузер или подключите виджет заново. ':'').($output['connected']?'Виджет OBS подключён.':'Для вывода в OBS откройте <a href="/panel/widgets">виджет «Текущий трек»</a> в источнике «Браузер».').'</small></section>'.mixBar($ch,$mix,$current).'<section class="box song-queue" id="music-queue"><header><h2>Очередь заказов</h2><small>'.count($queue).'</small></header>';
    foreach ($queue as $i=>$item) {
        $main.='<article><small>'.sprintf('%02d',$i+1).'</small><b>'.h($item['title']).'</b><small>'.($item['requester_id']?'Зритель '.h($item['requester_id']):'Владелец').'</small><small>'.($item['video_id']?songLabel($item):'На проверке').'</small><div class="actions">';
        if (!$item['video_id']) {
            if (str_starts_with($item['url'],'https://www.youtube.com/watch?v=') || str_starts_with($item['url'],'https://soundcloud.com/')) {
                $main.='<a class="button" href="'.h($item['url']).'" target="_blank" rel="noopener noreferrer">Послушать</a>'.actionForm('track-source',hidden('id',$item['id']).hidden('url',$item['url']).btn('Одобрить'));
            } else $main.='<details><summary class="button">Проверить</summary><p>Для встроенного плеера добавьте версию трека на YouTube.</p>'.actionForm('track-source',hidden('id',$item['id']).field('Ссылка YouTube','url','url','maxlength="700"').btn('Сохранить источник',true)).'</details>';
        }
        foreach (['up'=>'↑','down'=>'↓','skip'=>'Пропустить','play'=>'Включить'] as $op=>$label) {
            if ($op==='play' && !$item['video_id']) continue;
            $startOnUp=$op==='up' && !$i && !$current && $item['video_id'] && !$item['requester_id'];
            if ($startOnUp) $label='↑ Запустить';
            $main.=actionForm('track-change',hidden('id',$item['id']).hidden('operation',$op).'<button class="button" aria-label="'.h(($startOnUp?'Запустить':['up'=>'Поднять','down'=>'Опустить','play'=>'Воспроизвести','skip'=>'Пропустить'][$op]).' · '.$item['title']).'"'.(($op==='up' && !$i && !$startOnUp)||($op==='down' && $i===count($queue)-1)?' disabled':'').'>'.$label.'</button>');
        }
        $main.='</div></article>';
    }
    return $main.($queue?'':emptyText('В очереди пока нет треков.')).'</section>';
}
function musicScreen(array $ch): array {
    if (query('audio')!=='') libraryStream($ch);
    if (query('picks')==='1') jsonOut(['html'=>mixSuggestions($ch),'channel'=>(string)$ch['id']]);
    $opts=songOptions($ch);
    $main=paneTitle('Музыка','Заказы зрителей и воспроизведение в эфире').libraryControls($ch).'<div id="song-feedback" role="status"></div>'.musicContent($ch).mixSuggestions($ch).mixDialog($ch);
    $side='<section class="box song-side"><h2>Заказы зрителей</h2><nav>';
    foreach (['song-add'=>'Добавить заказ','song-settings'=>'Настройки заказов','song-history'=>'История заказов','song-favorites'=>'Избранные треки'] as $id=>$label) $side.='<button class="button" data-open-dialog="'.$id.'">'.$label.'</button>';
    $side.='</nav>';
    $methods=['Баллы канала'=>$opts['reward']?'Награда подключена':'Награда не настроена','Команда в чате'=>$opts['chat']?'!song название или ссылка':'Выключена'];
    foreach ($methods as $name=>$desc) $side.='<div class="rail"><b>'.$name.'</b><small>'.$desc.'</small></div>';
    $side.='<h3>Музыка с компьютера</h3><p>Показывайте название песни из Яндекс Музыки через текстовый источник OBS.</p><a class="button" href="https://github.com/zegatolf-eng/Streops.ru/releases/tag/v1.4.0" target="_blank" rel="noopener noreferrer">Помощник Windows</a><h3>Проверка источников</h3><p>Автопроверка применяется к заказам зрителей. Первый трек владельца в пустой очереди запускается сразу.</p><p>Фонотека принимает заказы только из загруженных MP3. Лимиты YouTube к ним не применяются.</p><h3>Ограничения</h3><p>Поиск SoundCloud и проверка YouTube до '.h($opts['minutes']).' минут · YouTube от '.h($opts['views']).' просмотров · заказов на зрителя: '.h($opts['limit']).'.</p></section>';
    $side.=musicDialog('song-add','Добавить заказ',actionForm('track-add',field('Название или ссылка на трек','query','text','maxlength="700" placeholder="Исполнитель — название или ссылка"').'<p>Для поиска по названию выберите источник вверху страницы. В режиме MP3 укажите название из фонотеки. В пустой очереди заказ владельца включится сразу.</p>'.btn('Добавить заказ',true),'stack'));
    $settings='<h3>Способы заказа</h3><label>Баллы канала<input name="reward" placeholder="ID награды Twitch" maxlength="36" value="'.h($opts['reward']).'"></label><label class="check"><input type="checkbox" name="chat" value="1"'.($opts['chat']?' checked':'').'> Команда чата !song</label><h3>Ограничения треков</h3><div class="song-limits">';
    foreach (['minutes'=>['Макс. длина, мин',1,60],'views'=>['Мин. просмотров YouTube',0,1000000000],'cooldown'=>['Пауза, секунд',0,3600],'limit'=>['Заказов на зрителя',1,20]] as $key=>[$label,$min,$max]) $settings.=field($label,$key,'number','min="'.$min.'" max="'.$max.'" value="'.h($opts[$key]).'"');
    $settings.='</div><label class="check"><input type="checkbox" name="autocheck" value="1"'.($opts['autocheck']?' checked':'').'> Автозапуск проверенной музыки зрителей</label><p>Поиск сравнивает названия, описания и музыкальные категории. Для игр ищем OST. Видео без ключа YouTube и прямые ссылки SoundCloud требуют одобрения. При выключенной опции внешние заказы ждут проверки. Свои MP3 и заказы владельца можно запускать сразу.</p>';
    foreach (['duplicates'=>'Блокировать повторы в текущей очереди','review'=>'Проверять ссылки Яндекс Музыки из чата вручную'] as $name=>$label) {
        $settings.='<label class="check"><input type="checkbox" name="'.$name.'" value="1"'.($opts[$name]?' checked':'').'>'.$label.'</label>';
    }
    $settings.='<h3>Источники и вывод звука</h3><p>MP3, SoundCloud и YouTube воспроизводятся в браузере. Для вывода в OBS добавьте ссылку виджета «Текущий трек» как источник «Браузер», затем выберите «В эфир · OBS».</p>'.btn('Сохранить',true);
    $side.=musicDialog('song-settings','Настройки заказов',actionForm('song-options',$settings,'stack'));
    $history='';
    foreach (sql("SELECT title,status FROM tracks WHERE channel_id=? AND status IN ('played','skipped') ORDER BY id DESC LIMIT 20",[$ch['id']]) as $item) $history.='<div class="event-row"><b>'.h($item['title']).'</b><small>'.($item['status']==='played'?'Воспроизводился':'Пропущен').'</small></div>';
    $side.=musicDialog('song-history','История заказов',$history?:emptyText('История пуста.'));
    $fav='';
    foreach (pref($ch,'song-favorites') as $url) {
        $item=row('SELECT title FROM tracks WHERE channel_id=? AND url=? ORDER BY id DESC LIMIT 1',[$ch['id'],$url]);
        if ($item) $fav.='<div class="event-row"><b>'.h($item['title']).'</b>'.actionForm('track-add',hidden('title',$item['title']).hidden('url',$url).btn('В очередь')).'</div>';
    }
    return [$main,$side.musicDialog('song-favorites','Избранные треки',$fav?:emptyText('Нажмите сердце у играющего трека.'))];
}
