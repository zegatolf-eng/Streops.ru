<?php
declare(strict_types=1);
function waveFields(array $profile): string {
    $s=$profile['wave'];
    $html='<details class="wave-settings"><summary>Настроить волну · '.h(WAVE_MODES[$s['mode']]).'</summary><div class="wave-fields">';
    $options=['mode'=>['Режим',WAVE_MODES],'language'=>['Язык',WAVE_LANG],
        'focus'=>['Исполнители',['balanced'=>'Баланс','artist'=>'Больше любимых','similar'=>'Больше похожих']],
        'popular'=>['Хиты',[-1=>'Меньше',0=>'Авто',1=>'Больше']],
        'fresh'=>['Свежие релизы',[-1=>'Меньше',0=>'Авто',1=>'Больше']],
        'favoriteHours'=>['Повтор избранного',[12=>'Через 12 ч',24=>'Через сутки',48=>'Через двое суток',168=>'Через неделю']]];
    foreach ($options as $k=>[$label,$values]) {
        $html.='<label>'.$label.'<select name="wave['.$k.']">';
        foreach ($values as $value=>$caption) $html.='<option value="'.h($value).'"'.($s[$k]===$value?' selected':'').'>'.h($caption).'</option>';
        $html.='</select></label>';
    }
    foreach (['seed'=>'Исполнитель или песня для радио','languages'=>'Коды языков через запятую · ru, en','blocked'=>'Исключить артистов через запятую','excluded'=>'Исключить жанры · pop, rock'] as $k=>$label)
        $html.='<label>'.$label.'<input name="wave['.$k.']" value="'.h(is_array($s[$k])?implode(', ',$s[$k]):$s[$k]).'"></label>';
    $html.='<label>Уровень открытий · 0–100<input type="number" name="wave[discovery]" min="0" max="100" value="'.$s['discovery'].'"></label>';
    foreach (['clean'=>'Скрыть песни с пометкой Explicit','remixes'=>'Разрешить проверенные официальные ремиксы'] as $k=>$label)
        $html.='<label class="check"><input type="checkbox" name="wave['.$k.']" value="1"'.($s[$k]?' checked':'').'>'.$label.'</label>';
    return $html.'</div></details>';
}
function waveControls(array $track): string {
    $html='<details class="wave-feedback"><summary>Изменить рекомендации</summary><div class="actions">';
    foreach (WAVE_RESPONSES as $kind=>$label)
        $html.=actionForm('song-favorite',hidden('id',$track['id']).hidden('reaction',$kind).btn($label));
    return $html.'</div></details>';
}
function wavePrivacy(array $ch): string {
    $html='<details class="wave-feedback"><summary>Скрытые песни и история</summary>';
    foreach (pref($ch,'wave-feedback') as $id=>$row)
        $html.='<div class="event-row"><b>'.h($row['title']).'</b>'.actionForm('song-favorite',hidden('reaction','undo').hidden('key',$id).btn('Вернуть')).'</div>';
    foreach (['erase'=>'Очистить историю','reset'=>'Сбросить музыкальный профиль'] as $k=>$label)
        $html.=actionForm('wave-clear',hidden('operation',$k).btn($label),'',$label.'? Это действие необратимо.');
    return $html.'</details>';
}
