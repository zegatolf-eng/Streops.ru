<?php
declare(strict_types=1);
function chatThemes():array {
    $base=['bg'=>'#101014','fg'=>'#ffffff','nick'=>'#ffffff','border'=>'#52525b','size'=>18,'alpha'=>80,'radius'=>14,'stroke'=>1,'gap'=>7,'badgeSize'=>20,'font'=>'sans','edge'=>'full','badges'=>1,'names'=>1,'native'=>0,'clock'=>0,'inline'=>0,'shadow'=>0,'lines'=>12];
    $out=[];
    foreach([
        'Студия'=>[],
        'Прозрачный'=>['alpha'=>0,'stroke'=>0,'shadow'=>1,'native'=>1,'inline'=>1],
        'Лаванда'=>['bg'=>'#190f31','nick'=>'#d6baff','border'=>'#ac76ff','edge'=>'left','radius'=>8,'stroke'=>4],
        'Терминал'=>['font'=>'mono','nick'=>'#75ffac','fg'=>'#d8ffe6','clock'=>1,'radius'=>0,'stroke'=>0,'inline'=>1,'gap'=>1],
        'Снег'=>['bg'=>'#f4f4f4','fg'=>'#181818','nick'=>'#4a25a4','alpha'=>95,'radius'=>22,'stroke'=>0],
        'Неон'=>['bg'=>'#07191b','nick'=>'#7ffff4','border'=>'#18cec9','stroke'=>2,'radius'=>16,'alpha'=>90],
        'Компактный'=>['size'=>15,'badgeSize'=>16,'native'=>1,'inline'=>1,'gap'=>2,'radius'=>5,'stroke'=>0,'lines'=>20],
    ] as $name=>$theme)$out[$name]=$theme+$base;
    return $out;
}
const CHAT_RANGES=['size'=>[12,42,'Текст, px'],'alpha'=>[0,100,'Фон, %'],'radius'=>[0,36,'Скругление'],'stroke'=>[0,6,'Рамка, px'],'gap'=>[0,24,'Интервал'],'badgeSize'=>[12,40,'Значки, px'],'lines'=>[1,50,'Сообщений']];
const CHAT_FLAGS=['badges'=>'Значки Twitch','names'=>'Никнеймы','native'=>'Цвет ника из Twitch','clock'=>'Время','inline'=>'Текст рядом с ником','shadow'=>'Тень текста'];
const CHAT_COLORS=['bg'=>'Фон','fg'=>'Текст','nick'=>'Ник','border'=>'Рамка'];
const CHAT_SELECT=['font'=>['sans'=>'Обычный','mono'=>'Моноширинный','serif'=>'С засечками'],'edge'=>['full'=>'По контуру','left'=>'Слева','bottom'=>'Снизу']];
function chatDesign(array $ch):array {
    return pref($ch,'chat-design')+chatThemes()['Студия'];
}
function saveWidgetStyle(array $ch):never {
    requirePermission($ch,'owner');
    $d=[];
    foreach(CHAT_RANGES as $k=>[$a,$b]){
        $n=filter_var(post($k),FILTER_VALIDATE_INT);
        if($n===false || $n<$a || $n>$b)throw new UserError('Проверьте размер оформления.');
        $d[$k]=$n;
    }
    foreach(CHAT_COLORS as $k=>$label){
        if(!preg_match('/^#[a-f0-9]{6}$/iD',post($k)))throw new UserError('Проверьте выбранный цвет.');
        $d[$k]=post($k);
    }
    foreach(CHAT_SELECT as $k=>$opts){
        if(!isset($opts[post($k)]))throw new UserError('Выберите вариант оформления.');
        $d[$k]=post($k);
    }
    foreach(CHAT_FLAGS as $k=>$label)$d[$k]=(int)(post($k)==='1');
    setPref($ch,'chat-design',$d);
    flash('Оформление сохранено. OBS получит изменения автоматически.');
    go('/panel/widgets');
}
function widgetEditor(array $ch):string {
    $d=chatDesign($ch);
    $themes=chatThemes();
    $t='<div class="presets22">';
    foreach($themes as $name=>$value)$t.='<button type="button" class="button" data-theme22="'.h(j($value)).'">'.h($name).'</button>';
    $t.='</div><div class="design22"><div class="preview22"><small>Предпросмотр · пример чата</small><div class="chat22" id="sample22">';
    foreach([['moderator','Nova','Всем привет!','#8af1dc'],['vip','pixel_soul','Что за трек играет?','#eaa8ff'],['broadcaster','Streops','Добавил в очередь ♫','#ffd778']] as [$badge,$name,$text,$color]){
        $t.='<div class="chat-line" data-nick22="'.$color.'"><small>20:15</small> '.renderChatBadges([['set_id'=>$badge,'id'=>'1']],0).'<b>'.$name.'</b><p>'.$text.'</p></div>';
    }
    $t.='</div></div><div class="fields22">';
    foreach(CHAT_COLORS as $k=>$label)$t.='<label>'.$label.'<input type="color" name="'.$k.'" value="'.h($d[$k]).'"></label>';
    foreach(CHAT_SELECT as $k=>$opts){
        $t.='<label>'.($k==='font'?'Шрифт':'Вид рамки').'<select name="'.$k.'">';
        foreach($opts as $v=>$label)$t.='<option value="'.$v.'"'.($v===$d[$k]?' selected':'').'>'.$label.'</option>';
        $t.='</select></label>';
    }
    foreach(CHAT_RANGES as $k=>[$a,$b,$label])$t.='<label>'.$label.'<input name="'.$k.'" type="number" min="'.$a.'" max="'.$b.'" required value="'.(int)$d[$k].'"></label>';
    foreach(CHAT_FLAGS as $k=>$label)$t.='<label class="check"><input type="checkbox" name="'.$k.'" value="1"'.($d[$k]?' checked':'').'>'.$label.'</label>';
    $t.='</div></div><div class="actions">'.btn('Сохранить оформление',true).'<button type="reset" class="button">Отменить изменения</button></div>';
    return '<section class="box content widget22"><h2>Оформление чата</h2><p>Выберите готовый стиль или настройте свой. Ссылка OBS останется прежней.</p>'.actionForm('widget-style',$t,'editor22').'</section>';
}
