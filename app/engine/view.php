<?php
declare(strict_types=1);
function waveFields(array $profile): string {
    $s=$profile['wave']+WAVE_DEFAULT;
    $select=static function(string $key,string $label,array $options) use ($s): string {
        $html='<label>'.$label.'<select name="wave['.$key.']">';
        foreach ($options as $value=>$caption) {
            $html.='<option value="'.h($value).'"'.($s[$key]===$value?' selected':'').'>'.h($caption).'</option>';
        }
        return $html.'</select></label>';
    };
    $list=static fn(string $key,string $label,string $example): string =>
        '<label><span>'.$label.'</span><input name="wave['.$key.']" maxlength="1600" placeholder="'.$example.
        '" value="'.h(implode(', ',$s[$key])).'"></label>';
    $levels=[-1=>'Меньше',0=>'Авто',1=>'Больше'];
    $html='<streops-wave class="wave-settings">'.
        '<fieldset><legend>Режим и язык</legend><div class="wave-fields"><div>'.
        $select('mode','Что слушать',WAVE_MODES).
        '<label><span data-wave-seed>Исполнитель или песня для радио</span><input name="wave[seed]" maxlength="120" value="'.h($s['seed']).'" placeholder="Название без ссылки"></label></div><div>'.
        $select('language','Язык песен',WAVE_LANG).
        $list('languages','Коды языков через запятую','ru, en').
        '</div></div></fieldset>'.
        '<fieldset><legend>Состав подборки</legend><div class="wave-fields">'.
        $select('focus','Исполнители',['balanced'=>'Баланс','artist'=>'Больше любимых','similar'=>'Больше похожих']).
        $select('favoriteHours','Повтор избранного',[12=>'Через 12 ч',24=>'Через сутки',48=>'Через двое суток',168=>'Через неделю']).
        $select('popular','Хиты',$levels).$select('fresh','Свежие релизы',$levels).
        '<label class="wave-range">Уровень открытий <output>'.(int)$s['discovery'].'</output>'.
        '<input type="range" name="wave[discovery]" min="0" max="100" value="'.(int)$s['discovery'].'">'.
        '<small><span>Больше знакомого</span><span>Больше нового</span></small></label></div></fieldset>'.
        '<fieldset><legend>Фильтры</legend><div class="wave-fields">'.
        $list('blocked','Исключить исполнителей','Имена через запятую').
        $list('excluded','Исключить жанры','pop, rock');
    foreach (['clean'=>'Скрыть песни с пометкой Explicit','remixes'=>'Разрешить проверенные официальные ремиксы'] as $key=>$label) {
        $html.='<label class="check"><input type="checkbox" name="wave['.$key.']" value="1"'.($s[$key]?' checked':'').'>'.$label.'</label>';
    }
    return $html.'</div></fieldset></streops-wave>';
}
function waveControls(array $track): string {
    $html='<details class="wave-feedback"><summary>Изменить рекомендации</summary>'.
        '<p>После выбора волна перейдёт к следующей песне или попробует найти другую версию.</p><div class="actions wave-reactions">';
    foreach (WAVE_RESPONSES as $kind=>$label)
        $html.=actionForm('song-favorite',hidden('id',$track['id']).hidden('reaction',$kind).btn($label));
    return $html.'</div></details>';
}
function wavePrivacy(array $ch): string {
    $rules=pref($ch,'wave-feedback');
    $html='<details class="wave-feedback"><summary>Скрытые песни и история · '.count($rules).'</summary>';
    if (!$rules) $html.='<p>Ограничений для отдельных песен пока нет.</p>';
    foreach ($rules as $id=>$row) {
        $html.='<div class="event-row"><b>'.h($row['title']).'<small>'.h(WAVE_RESPONSES[$row['kind']]??'').'</small></b>'.
            actionForm('song-favorite',hidden('reaction','undo').hidden('key',$id).btn('Отменить')).'</div>';
    }
    $html.='<p>Исключённых исполнителей можно вернуть в разделе «Мои вкусы» → «Волна» → «Фильтры».</p><div class="actions">';
    foreach (['erase'=>'Очистить историю','reset'=>'Сбросить музыкальный профиль'] as $k=>$label)
        $html.=actionForm('wave-clear',hidden('operation',$k).btn($label),'',$label.'? '.($k==='reset'?'Избранное, оценки, настройки и история будут удалены. ':'').'Это действие необратимо.');
    return $html.'</div></details>';
}
