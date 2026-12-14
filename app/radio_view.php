<?php
declare(strict_types=1);

function mixDialog(array $ch): string {
    $p=mixProfile($ch);
    $first=!$p['onboarded'];
    $dialog='<dialog class="box song-dialog" id="mix-dialog" aria-labelledby="mix-title"'.($first?' data-welcome':'').'>';
    $dialog.='<header><div><span class="mix-kicker">STREOPS / МУЗЫКА</span><h2 id="mix-title">Что вам нравится?</h2></div>'.
        ($first?actionForm('mix-later',btn('Позже')):'<form method="dialog">'.btn('Закрыть').'</form>').'</header>';
    $dialog.='<p>Отметьте артистов и жанры. Нажимайте на сердце в плеере, чтобы чаще слышать похожую музыку.</p>';
    $form='<fieldset><legend>Исполнители</legend><div class="mix-chips">';
    foreach (MIX_ARTISTS as $artist) {
        $form.='<label><input type="checkbox" name="artists[]" value="'.h($artist).'"'.(in_array($artist,$p['artists'],true)?' checked':'').'><span>'.h($artist).'</span></label>';
    }
    $extra=implode(', ',array_diff($p['artists'],MIX_ARTISTS));
    $form.='</div><label class="mix-extra">Другие исполнители через запятую<input name="extra" maxlength="1320" placeholder="Например, Сплин, Daft Punk" value="'.h($extra).'"></label></fieldset>';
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
    $form.='<label class="check"><input type="checkbox" name="enabled" value="1"'.(mixOptions($ch)['enabled']?' checked':'').'> Автовоспроизведение после заказов</label>'.
        '<small>Если очередь пуста, при включении музыка начнётся сразу. Для поиска выбранному сервису передаётся имя исполнителя или жанр.</small>'.btn('Сохранить выбор',true);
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
        actionForm('mix-preview',btn('Обновить подборку')).'</header>';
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
