<?php
declare(strict_types=1);

function artistPicker(array $ch,array $profile): string {
    $charts=artistCharts();
    $ai=similarArtists($ch,$profile);
    $tabs=['catalog'=>'Русские','ru'=>'Чарт РФ','us'=>'Чарт США','more'=>'Ещё'];
    if ($ai) $tabs['ai']='От ИИ';
    $tabs['mine']='Мои';
    // The full directory is a cacheable asset. The first page also works if it fails to load.
    $pool=['catalog'=>array_slice(artistDirectory(),0,18),'more'=>MIX_ARTISTS,'ai'=>$ai];
    foreach ($charts as $id=>$list) $pool[$id]=$list['items'];
    $out='<streops-artists class="artist-picker" data-luna="'.(int)(octavEnabled($ch) && (int)$ch['owner_id']===(int)($_SESSION['uid']??0)).'" data-pool="'.h(j($pool)).'"><div class="artist-toolbar">'.
        '<div role="group" aria-label="Список исполнителей">';
    foreach ($tabs as $id=>$tab) {
        $caption=isset($charts[$id])?ARTIST_FEEDS[$id][1].' · Топ песен · '.gmdate('d.m.Y',$charts[$id]['updated']).' · Номер на карточке — место песни':
            ['catalog'=>'Русскоязычная музыка','more'=>'Ещё исполнители для вашей подборки','ai'=>'Похожие исполнители из вашей ИИ-подборки','mine'=>'Вы выбрали этих исполнителей'][$id];
        $out.='<button data-artists="'.$id.'" data-caption="'.h($caption).'" type="button" aria-pressed="'.($id==='catalog'?'true':'false').'">'.h($tab).
            ($id==='mine'?' <span data-artist-count>'.count($profile['artists']).'</span>':'').'</button>';
    }
    $out.='</div><div class="artist-find"><input type="search" aria-label="Поиск и добавление исполнителя" name="extra" autocomplete="off" maxlength="1320" placeholder="Дора, Монеточка, Морген…"><button type="button" data-artist-add hidden>Добавить</button></div></div>'.
        '<div class="artist-caption" aria-live="polite">Загружаем исполнителей…</div>'.
        '<div class="artist-grid" role="group" aria-label="Исполнители"></div><div class="artist-empty" hidden></div>'.
        '<div class="artist-notice" role="status"></div><div data-artist-values hidden>';
    foreach ($profile['artists'] as $name) $out.=hidden('artists[]',$name);
    return $out.'</div></streops-artists>';
}
function mixAiPanel(array $ch,array $profile): string {
    $opt=mixAiOptions($ch);
    $names=similarArtists($ch,$profile);
    $link='<a href="/panel/settings?tab=integrations#mix-ai">'.($opt?'Настройки ИИ':'Подключить ИИ').'</a>';
    if (!$opt) return '<div class="artist-ai"><small>Найти похожих исполнителей с помощью ИИ</small>'.$link.'</div>';
    $used=mixAiUsed($ch);
    $octav=octavEnabled($ch);
    $out='<div class="artist-ai"><b>Похожие исполнители</b>';
    $summary=pref($ch,'mix-ai-picks')['summary']??'';
    if ($names && $summary) $out.='<small>'.h($summary).'</small>';
    $feedback=$octav?pref($ch,'mix-feedback'):[];
    if (!empty($profile['ai_feedback']) && !empty($feedback['pending']) && $feedback['pending']<=time())
        $out.='<div hidden>'.actionForm('mix-sync',hidden('batch',$feedback['revision']),'mix-sync').'</div>';
    if (!$profile['artists'] && !$profile['genres'] && !($octav && (pref($ch,'song-favorites') || !empty($feedback['recent'])))) $out.='<small>Сначала сохраните артистов или жанры в «Моих вкусах».</small>';
    elseif (!$octav && $used>=$opt['limit']) $out.='<small>Новая подборка будет доступна завтра</small>';
    else $out.=actionForm('mix-ai',hidden('provider',$opt['provider']??'openai').hidden('send_feedback','1').btn($names?'Обновить с ИИ':'Подобрать с ИИ'),'','Отправить вкусы и, для OctavAPI, все избранные песни, до 60 последних дизлайков, недавние реакции и прошлые рекомендации в '.mixAiName($opt).'? '.(!empty($opt['shared'])?'Запрос оплатит STREOPS.':'Один платный запрос с вашего баланса API.'));
    if ($names) $out.='<div class="artist-results"><span>'.h(implode(' · ',$names)).'</span><button type="button" class="button" data-open-dialog="mix-dialog" data-show-ai>Выбрать артистов</button></div>';
    return $out.'</div>';
}

function mixDialog(array $ch): string {
    $p=mixProfile($ch);
    $first=!$p['onboarded'];
    $dialog='<dialog class="box song-dialog" id="mix-dialog" aria-labelledby="mix-title"'.($first?' data-welcome':'').'>';
    $dialog.='<header><div><span class="mix-kicker">STREOPS / МУЗЫКА</span><h2 id="mix-title">Что вам нравится?</h2></div>'.
        ($first?actionForm('mix-later',btn('Позже')):'<form method="dialog">'.btn('Закрыть').'</form>').'</header>';
    $dialog.='<p>Выберите до 20 артистов и любые жанры. Своих можно добавить через поиск.</p>';
    $form=artistPicker($ch,$p);
    $form.='<fieldset><legend>Жанры</legend><div class="mix-chips">';
    foreach (MIX_GENRES as $id=>$name) {
        $form.='<label><input type="checkbox" name="genres[]" value="'.h($id).'"'.(in_array($id,$p['genres'],true)?' checked':'').'><span>'.h($name).'</span></label>';
    }
    $form.='</div></fieldset><div class="mix-options"><label>Подборка<select name="style">';
    foreach (MIX_STYLES as $id=>$name) $form.='<option value="'.$id.'"'.($id===$p['style']?' selected':'').'>'.h($name).'</option>';
    $form.='</select></label><label>Не повторять треки<select name="hours">';
    foreach ([24,72] as $h) $form.='<option value="'.$h.'"'.($p['hours']===$h?' selected':'').'>'.$h.' ч</option>';
    $form.='</select></label></div>';

    if ($hidden=count(pref($ch,'mix-hidden'))) {
        $form.='<label class="check"><input type="checkbox" name="restore" value="1"> Вернуть скрытые треки ('.$hidden.')</label>';
    }
    if (octavEnabled($ch)) $form.='<label class="check"><input type="checkbox" name="ai_feedback" value="1"'.(($p['ai_feedback']??false)?' checked':'').'> Обновлять рекомендации автоматически</label><small>OctavAPI учитывает вкусы, избранное, дизлайки и историю прослушиваний. Запросы оплачиваются с баланса API.</small>';
    $form.=waveFields($p).
        '<div class="artist-save"><label class="check"><input type="checkbox" name="enabled" value="1"'.(mixOptions($ch)['enabled']?' checked':'').'> Автоподбор после заказов</label>'.
        '<span data-artist-summary>Выбрано '.count($p['artists']).' из 20</span>'.btn('Сохранить выбор',true).'</div>';
    return $dialog.actionForm('mix-profile',$form,'mix-form').'</dialog>';
}
function mixBar(array $ch,array $state,?array $current): string {
    $active=$state['enabled'];
    $isMix=$current && (int)$current['id']===(int)$state['song'];
    $caption=$active?'После заказов подберём трек под ваши вкусы.':'После заказов плеер остановится.';
    if ($isMix) $caption=$state['why'].($active?'':' · Автоподбор выключен');
    elseif (!$current && $state['message']!=='') $caption=$state['message'];
    $out='<section id="mix-strip" data-feedback="'.mixFeedbackStamp($ch).'" class="box mix-strip'.($active?' mix-on':'').'"><div class="mix-symbol" aria-hidden="true"><i></i><i></i><i></i><i></i><i></i></div>'.
        '<div class="mix-description"><b>Мой микс</b><small>'.h($caption).'</small></div>'.
        actionForm('song-auto',hidden('enabled',$active?'0':'1').'<button class="button mix-toggle" role="switch" aria-checked="'.($active?'true':'false').'"><span>Автовоспроизведение</span><i></i></button>').
        '<button type="button" class="button" data-open-dialog="mix-dialog">Мои вкусы</button>';
    if ($active && !$current) $out.=actionForm('mix-refresh',btn('Подобрать трек'));
    if ($isMix) $out.=actionForm('mix-hide',hidden('id',$current['id']).btn('Скрыть и пропустить'));
    return $out.'</section><div id="wave-live" class="wave-live">'.($current?waveControls($current):'').'</div>';
}
function mixSuggestions(array $ch): string {
    $items=mixWeighted($ch);
    $profile=mixProfile($ch);
    $msg=WAVE_MODES[$profile['wave']['mode']];
    $out='<section id="mix-picks" data-feedback="'.mixFeedbackStamp($ch).'" class="box mix-picks"><header><div><h2>Для вас</h2><small>'.h($msg).'</small></div>'.
        actionForm('mix-preview',btn('Обновить подборку')).'</header>'.mixAiPanel($ch,$profile);
    if (!$items) {
        $msg=!$profile['onboarded']?'Отметьте любимых исполнителей в разделе «Мои вкусы».':mixEmpty($ch);
        return $out.'<p>'.h($msg).'</p></section>';
    }
    $shown=pref($ch,'wave-shown');
    $fresh=array_filter($items,fn($t)=>($shown[$t['key']]??0)<time()-1800);
    $cards=array_slice($fresh+$items,0,3,true);
    $out.='<div class="mix-cards">';
    foreach ($cards as $pick) {
        $shown[$pick['key']]=time();
        $out.=waveCard($ch,$pick);
    }
    $out.='</div>';
    asort($shown);
    setPref($ch,'wave-shown',array_slice($shown,-200,null,true));
    $sections=['artist'=>'На основе любимых исполнителей','similar'=>'Откройте новых исполнителей','like'=>'Похоже на любимые песни','chart'=>'Популярное по вашему вкусу','release'=>'Новинки для вас','favorite'=>'Вы давно не слушали','explore'=>'Возможно, вам понравится'];
    foreach ($sections as $source=>$label) {
        $group=array_filter(array_diff_key($items,$cards),fn($t)=>$t['source']===$source);
        if (!$group) continue;
        $out.='<details class="wave-group"><summary>'.h($label).'</summary><div class="mix-cards">';
        foreach ($group as $item) $out.=waveCard($ch,$item);
        $out.='</div></details>';
    }
    return $out.'</section>';
}
function waveCard(array $ch,array $pick): string {
    return '<article>'.coverTag($ch,$pick).'<small>'.h($pick['why']).'</small><b>'.h($pick['title']).'</b>'.
        actionForm('track-add',hidden('url',$pick['url']).hidden('title',$pick['title']).btn('В очередь')).'</article>';
}
