<?php
declare(strict_types=1);

function artistPicker(array $ch,array $profile): string {
    $charts=artistCharts();
    $ai=similarArtists($ch,$profile);
    $artists=[];
    $add=function(string $group,array $item) use (&$artists) {
        $key=mb_strtolower($item['name']);
        $artists[$key]??=['name'=>$item['name'],'groups'=>[],'selected'=>false];
        $artists[$key]['groups'][$group]=$item;
        if ($group==='mine') $artists[$key]['selected']=true;
    };
    foreach ($charts as $id=>$list) foreach ($list['items'] as $item) $add($id,$item);
    foreach (MIX_ARTISTS as $name) $add('more',['name'=>$name]);
    foreach ($ai as $name) $add('ai',['name'=>$name]);
    foreach ($profile['artists'] as $name) $add('mine',['name'=>$name]);
    $tabs=['ru'=>'Россия','us'=>'США','more'=>'Ещё'];
    if ($ai) $tabs['ai']='От ИИ';
    $tabs['mine']='Мои';
    $out='<fieldset class="artist-picker"><legend>Исполнители</legend><div class="artist-toolbar"><div role="group" aria-label="Список исполнителей">';
    foreach ($tabs as $id=>$tab) {
        $caption=isset($charts[$id])?ARTIST_FEEDS[$id][1].' · Топ песен · '.gmdate('d.m.Y',$charts[$id]['updated']).' · Номер на карточке — место песни':
            ['more'=>'Ещё исполнители для вашей подборки','ai'=>'Похожие исполнители из вашей ИИ-подборки','mine'=>'Вы выбрали этих исполнителей'][$id];
        $out.='<button data-artists="'.$id.'" data-caption="'.h($caption).'" type="button" aria-pressed="'.($id==='ru'?'true':'false').'">'.h($tab).
            ($id==='mine'?' <span data-artist-count>'.count($profile['artists']).'</span>':'').'</button>';
    }
    $out.='</div><div class="artist-find"><input type="search" aria-label="Поиск и добавление исполнителя" name="extra" autocomplete="off" maxlength="1320" placeholder="Найти или добавить…"><button type="button" data-artist-add hidden>Добавить</button></div></div>'.
        '<div class="artist-caption" aria-live="polite">'.h(ARTIST_FEEDS['ru'][1]).' · Топ песен · '.gmdate('d.m.Y',$charts['ru']['updated']).' · Номер на карточке — место песни</div>'.
        '<div class="artist-grid">';
    foreach ($artists as $entry) {
        $groups=$entry['groups'];
        $first=reset($groups);
        $name=$entry['name'];
        $out.='<label class="artist-card" data-groups="'.h(implode(' ',array_keys($groups))).'"'.(isset($groups['ru'])?'':' hidden').
            ' title="'.h($name).'"><input type="checkbox" name="artists[]" value="'.h($name).'"'.($entry['selected']?' checked':'').'>'.
            '<span class="artist-poster"><i aria-hidden="true">'.h(mb_strtoupper(mb_substr($name,0,1))).'</i>';
        foreach ($groups as $region=>$item) {
            if (!isset($item['track'])) continue;
            $out.='<span class="artist-record" data-region="'.$region.'"'.($item===$first?'':' hidden').'>';
            if (!empty($item['cover'])) $out.='<img loading="lazy" decoding="async" referrerpolicy="no-referrer" alt="" width="300" height="300" src="'.h($item['cover']).'">';
            $out.='<span class="artist-rank">#'.(int)$item['rank'].'</span></span>';
        }
        $out.='<span class="artist-label"><b>'.h($name).'</b>';
        foreach ($groups as $region=>$item) {
            if (isset($item['track'])) $out.='<span data-region="'.$region.'"'.($item===$first?'':' hidden').'>'.h($item['track']).'</span>';
        }
        $out.='</span></span></label>';
    }
    return $out.'</div><div class="artist-empty" hidden></div><div class="artist-notice" role="status"></div></fieldset>';
}
function mixAiPanel(array $ch,array $profile): string {
    $opt=pref($ch,'mix-ai');
    $names=similarArtists($ch,$profile);
    $link='<a href="/panel/settings?tab=integrations#mix-ai">'.($opt?'Настройки ИИ':'Подключить ИИ').'</a>';
    if (!$opt) return '<div class="artist-ai"><small>Найти похожих исполнителей с помощью ИИ</small>'.$link.'</div>';
    $used=mixAiUsed($ch);
    $out='<div class="artist-ai"><div><b>Похожие исполнители</b><small>'.mixAiName($opt).' · '.$used.' из '.$opt['limit'].' попыток сегодня · '.$link.'</small></div>';
    if (!$profile['artists'] && !$profile['genres']) $out.='<small>Сначала сохраните артистов или жанры в «Моих вкусах».</small>';
    elseif ($used>=$opt['limit']) $out.='<small>Следующая попытка в 00:00 UTC</small>';
    else $out.=actionForm('mix-ai',hidden('provider',$opt['provider']??'openai').btn('Подобрать с ИИ'),'','Отправить артистов, жанры и режим подбора в '.mixAiName($opt).'? Один платный запрос с вашего баланса API.');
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
    foreach (MIX_HOURS as $h) $form.='<option value="'.$h.'"'.($p['hours']===$h?' selected':'').'>'.$h.' ч</option>';
    $form.='</select></label></div>';
    $mode=sourceMode($ch);
    if ($mode==='library') $form.='<small>Сейчас выбраны ваши MP3. Для точного подбора называйте файлы «Исполнитель — Название».</small>';
    elseif (!mixOnline($mode)) $form.='<small>У выбранного сервиса нет ключа поиска. В миксе доступны только ваши избранные треки этого сервиса. Можно переключиться на «Мои MP3».</small>';
    if ($hidden=count(pref($ch,'mix-hidden'))) {
        $form.='<label class="check"><input type="checkbox" name="restore" value="1"> Вернуть скрытые треки ('.$hidden.')</label>';
    }
    $form.='<small>Для поиска передаём музыкальному сервису исполнителя или жанр. При пустой очереди автоподбор начнёт воспроизведение сразу.</small>'.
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
    $out='<section id="mix-strip" class="box mix-strip'.($active?' mix-on':'').'"><div class="mix-symbol" aria-hidden="true"><i></i><i></i><i></i><i></i><i></i></div>'.
        '<div class="mix-description"><b>Мой микс</b><small>'.h($caption).'</small></div>'.
        actionForm('song-auto',hidden('enabled',$active?'0':'1').'<button class="button mix-toggle" role="switch" aria-checked="'.($active?'true':'false').'"><span>Автовоспроизведение</span><i></i></button>').
        '<button type="button" class="button" data-open-dialog="mix-dialog">Мои вкусы</button>';
    if ($active && !$current) $out.=actionForm('mix-refresh',btn('Подобрать трек'));
    if ($isMix) $out.=actionForm('mix-hide',hidden('id',$current['id']).btn('Скрыть и пропустить'));
    return $out.'</section>';
}
function mixSuggestions(array $ch): string {
    $items=mixWeighted($ch);
    $profile=mixProfile($ch);
    $msg=MIX_STYLES[$profile['style']].' · без повторов '.$profile['hours'].' ч';
    $out='<section id="mix-picks" class="box mix-picks"><header><div><h2>Для вас</h2><small>'.h($msg).'</small></div>'.
        actionForm('mix-preview',btn('Обновить подборку')).'</header>'.mixAiPanel($ch,$profile);
    if (!$items) {
        $msg=!$profile['onboarded']?'Отметьте любимых исполнителей в разделе «Мои вкусы».':mixEmpty($ch);
        return $out.'<p>'.h($msg).'</p></section>';
    }
    $out.='<div class="mix-cards">';
    for ($i=0;$i<3 && $items;$i++) {
        $pick=mixDraw($items);
        $out.='<article><small>'.h($pick['why']).'</small><b>'.h($pick['title']).'</b>'.
            actionForm('track-add',hidden('url',$pick['url']).hidden('title',$pick['title']).btn('В очередь')).'</article>';
        unset($items[$pick['url']]);
        $artist=mixArtist($pick['title']);
        foreach ($items as $url=>$other) {
            if (mixIdentity($other['title'])===mixIdentity($pick['title'])) unset($items[$url]);
            elseif ($artist!=='' && mixArtist($other['title'])===$artist) $items[$url]['weight']*=.1;
        }
    }
    return $out.'</div></section>';
}
