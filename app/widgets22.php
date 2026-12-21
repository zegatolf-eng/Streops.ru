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
function studioFields(string $kind):array {
    if($kind==='chat')return [CHAT_RANGES,CHAT_SELECT,CHAT_FLAGS,CHAT_COLORS];
    $ranges=array_intersect_key(CHAT_RANGES,array_flip(['size','alpha','radius','stroke','gap']));
    $ranges['padding']=[0,48,'Отступ, px'];
    $flags=['label'=>'Подпись','hideIdle'=>$kind==='track'?'Скрывать без музыки':'Скрывать вне эфира'];
    if($kind==='track'){
        $ranges['art']=[28,160,'Обложка, px'];
        $flags+=['cover'=>'Обложка','bars'=>'Значок музыки'];
    }else $flags+=['dot'=>'Индикатор','title'=>'Название эфира','viewers'=>'Зрители','timer'=>'Длительность','game'=>'Категория'];
    $select=CHAT_SELECT+['layout'=>['row'=>'В строку','stack'=>'Столбцом'],'align'=>['start'=>'Слева','center'=>'По центру','end'=>'Справа']];
    return [$ranges,$select,$flags,['nick'=>'Акцент']+CHAT_COLORS];
}
function studioThemes(string $kind):array {
    if($kind==='chat')return chatThemes();
    $base=['layout'=>'row','align'=>'start','art'=>58,'padding'=>15,'label'=>1,'hideIdle'=>0,'cover'=>1,'bars'=>1,'dot'=>1,'title'=>1,'viewers'=>1,'timer'=>1,'game'=>0];
    $fields=array_merge(...studioFields($kind));
    $themes=[];
    foreach(chatThemes() as $name=>$d){
        $extra=match($name){
            'Прозрачный'=>['padding'=>4,'nick'=>'#ffffff'],
            'Лаванда'=>['layout'=>'stack','art'=>100,'game'=>1],
            'Терминал'=>['cover'=>0,'padding'=>9,'game'=>1],
            'Снег'=>['align'=>'center','layout'=>'stack','art'=>86],
            'Неон'=>['game'=>1,'gap'=>12],
            'Компактный'=>['label'=>(int)($kind==='stream'),'art'=>34,'padding'=>6,'gap'=>6,'title'=>0],
            default=>['gap'=>12]
        };
        $themes[$name]=array_intersect_key($extra+$base+$d,$fields);
    }
    return $themes;
}
function studioState(array $ch,string $kind):array {
    $s=pref($ch,'studio-'.$kind);
    if(!$s && $kind==='chat' && ($old=pref($ch,'chat-design')))$s=['active'=>'custom','custom'=>$old];
    return $s+['active'=>'Студия','custom'=>[],'rev'=>0];
}
function studioDesign(array $ch,string $kind):array {
    $s=studioState($ch,$kind);$themes=studioThemes($kind);
    return $themes[$s['active']]??($s['custom']+$themes['Студия']);
}
function chatDesign(array $ch):array {return studioDesign($ch,'chat');}
function saveWidgetStyle(array $ch):never {
    requirePermission($ch,'owner');
    $kind=post('kind');$pick=post('preset');
    if(!isset(WIDGETS[$kind]))throw new UserError('Откройте виджет заново.');
    $themes=studioThemes($kind);
    $d=[];
    if($pick==='custom'){
        [$ranges,$select,$flags,$colors]=studioFields($kind);
        foreach($ranges as $k=>[$a,$b]){
            $n=filter_var(post($k),FILTER_VALIDATE_INT);
            if($n===false || $n<$a || $n>$b)throw new UserError('Проверьте размеры оформления.');
            $d[$k]=$n;
        }
        foreach($colors as $k=>$label){
            if(!preg_match('/^#[a-f0-9]{6}$/iD',post($k)))throw new UserError('Проверьте цвет.');
            $d[$k]=post($k);
        }
        foreach($select as $k=>$opts){
            if(!isset($opts[post($k)]))throw new UserError('Проверьте вариант оформления.');
            $d[$k]=post($k);
        }
        foreach($flags as $k=>$label)$d[$k]=(int)(post($k)==='1');
        if($kind==='stream' && !$d['label'] && !$d['title'])throw new UserError('Оставьте статус или название эфира.');
    }elseif(!isset($themes[$pick]))throw new UserError('Выберите шаблон.');
    atomic(function()use($ch,$kind,$pick,$d){
        row('SELECT id FROM channels WHERE id=? FOR UPDATE',[$ch['id']]);
        $s=studioState($ch,$kind);
        if(post('rev')!==(string)$s['rev'])throw new UserError('Оформление уже изменилось. Обновите страницу.');
        if($pick==='custom')$s['custom']=$d;
        $s['active']=$pick;
        $s['rev']++;
        setPref($ch,'studio-'.$kind,$s);
    });
    flash('Оформление применено. Ссылка OBS остаётся прежней.');
    go('/panel/widgets?kind='.$kind.($pick==='custom'?'&mode=custom':''));
}
function studioBlock(string $kind,array $d,array $data,string $art='',string $offline='Вне эфира'):string {
    $music=$kind==='track';
    $live=!empty($data);
    $label=$music?($live?'Сейчас играет':'Очередь пуста'):($live?'В эфире':$offline);
    $title=$data['title']??'';
    $stats='';
    if(!$music && $live){
        if(!empty($data['game_name']))$stats.='<span data-part="game">'.h($data['game_name']).'</span>';
        if(isset($data['viewer_count']))$stats.='<span data-part="viewers">Зрители · '.(int)$data['viewer_count'].'</span>';
        if(!empty($data['started_at']) && ($ts=strtotime($data['started_at']))){
            $t=max(0,time()-$ts);
            $stats.='<span data-part="timer" data-elapsed="'.$t.'">'.sprintf('%02d:%02d:%02d',intdiv($t,3600),intdiv($t,60)%60,$t%60).'</span>';
        }
    }
    return '<div class="studioCard '.($music?'obs-track':'obs-stream').'" data-studio="'.h(j($d)).'" data-idle="'.(int)!$live.'">'.
        ($art?'<div data-part="cover">'.$art.'</div>':'').'<div class="studioCopy"><div class="studioTag"><i data-part="'.($music?'bars':'dot').'"></i><span data-part="label">'.h($label).'</span></div>'.
        ($title!==''?'<strong data-part="title">'.h($title).'</strong>':'').($stats?'<div class="studioStats">'.$stats.'</div>':'').'</div></div>';
}
function widgetEditor(array $ch):string {
    $kind=isset(WIDGETS[query('kind')])?query('kind'):'chat';
    $s=studioState($ch,$kind);$themes=studioThemes($kind);
    $custom=query('mode')==='custom';
    $name=isset($themes[query('theme')])?query('theme'):(isset($themes[$s['active']])?$s['active']:'Студия');
    $base='/panel/widgets?kind='.$kind;
    $d=$custom && !isset($themes[query('theme')]) && $s['custom']?$s['custom']+$themes['Студия']:$themes[$name];
    [$ranges,$select,$flags,$colors]=studioFields($kind);
    $out='<section class="box content widget22"><nav class="tabs23" aria-label="Виджет">';
    foreach(['chat'=>'Чат','track'=>'Музыка','stream'=>'Статус трансляции'] as $k=>$label)
        $out.='<a href="/panel/widgets?kind='.$k.'"'.($k===$kind?' aria-current="page"':'').'>'.$label.'</a>';
    $out.='</nav>'.widgetLinkTools($ch,$kind).'<div class="modes23"><a href="'.$base.'"'.(!$custom?' aria-current="page"':'').'>Шаблоны</a><a href="'.$base.'&amp;mode=custom"'.($custom?' aria-current="page"':'').'>Кастомизация</a><small>В OBS · '.h($s['active']==='custom'?'Свой стиль':$s['active']).'</small></div>';
    $meta=hidden('kind',$kind).hidden('preset',$custom?'custom':$name).hidden('rev',$s['rev']);
    $preview='<div class="preview22"><small>Предпросмотр · пример</small>';
    if($kind==='chat'){
        $preview.='<div class="chat22" id="sample22" data-preview="'.h(j($d)).'">';
        foreach([['moderator','Nova','Всем привет!','#8af1dc'],['vip','pixel_soul','Что за трек играет?','#eaa8ff'],['broadcaster','Streops','Добавил в очередь ♫','#ffd778']] as [$badge,$user,$text,$color])
            $preview.='<div class="chat-line" data-nick22="'.$color.'"><small>20:15</small> '.renderChatBadges([['set_id'=>$badge,'id'=>'1']],0).'<b>'.$user.'</b><p>'.$text.'</p></div>';
        $preview.='</div>';
    }else{
        $preview.= $kind==='track'?studioBlock($kind,$d,['title'=>'Northline — Night Drive'],'<img alt="" src="/assets/music/note-d99c28a867.webp">'):
            studioBlock($kind,$d,['title'=>'Вечерний стрим','viewer_count'=>128,'game_name'=>'Общение','started_at'=>gmdate('c',time()-4530)]);
    }
    $preview.='</div>';
    if(!$custom){
        $out.='<div class="design22">'.$preview.'<div><h3>Готовые стили</h3><div class="presets22">';
        foreach($themes as $n=>$v)$out.='<a class="button" href="'.$base.'&amp;theme='.rawurlencode($n).'"'.($name===$n?' aria-current="true"':'').'>'.h($n).'</a>';
        $out.='</div><p>Выбор меняет только предпросмотр. Для правок создайте свою копию.</p><div class="actions">';
        if($s['active']!==$name)$out.=actionForm('widget-style',$meta.btn('Применить шаблон',true));
        $out.='<a class="button" href="'.$base.'&amp;mode=custom&amp;theme='.rawurlencode($name).'">Настроить копию</a></div></div></div>';
        return $out.'</section>';
    }
    $t=$meta.'<div class="design22">'.$preview.'<div class="fields22">';
    foreach($colors as $k=>$label)$t.='<label>'.$label.'<input type="color" name="'.$k.'" value="'.h($d[$k]).'"></label>';
    foreach($select as $k=>$opts){
        $t.='<label>'.(['font'=>'Шрифт','edge'=>'Вид рамки','layout'=>'Композиция','align'=>'Выравнивание'][$k]).'<select name="'.$k.'">';
        foreach($opts as $v=>$label)$t.='<option value="'.$v.'"'.($v===$d[$k]?' selected':'').'>'.$label.'</option>';
        $t.='</select></label>';
    }
    foreach($ranges as $k=>[$a,$b,$label])$t.='<label>'.$label.'<input name="'.$k.'" type="number" min="'.$a.'" max="'.$b.'" required value="'.(int)$d[$k].'"></label>';
    foreach($flags as $k=>$label)$t.='<label class="check"><input type="checkbox" name="'.$k.'" value="1"'.($d[$k]?' checked':'').'>'.$label.'</label>';
    $t.='</div></div><div class="actions">'.btn('Сохранить оформление',true).'<button type="reset" class="button">Отменить изменения</button></div>';
    return $out.'<p>Для этого виджета хранится один свой стиль. Сохранение заменит его и обновит OBS. Готовые шаблоны останутся прежними.</p>'.actionForm('widget-style',$t,'editor22').'</section>';
}

function storeWidgetLink(array $ch,string $kind,string $raw):void {
    setPref($ch,'obs-link-'.$kind,['key'=>seal($raw)]);
}
function rememberWidgetLink(array $ch,string $hash):void {
    // Migrate only an authenticated source, without changing its address or playback state.
    $raw=basename((string)parse_url($_SERVER['REQUEST_URI']??'',PHP_URL_PATH));
    if(!preg_match('/^[a-f0-9]{64}$/D',$raw)||!hash_equals($hash,hash('sha256',$raw)))return;
    try{
        atomic(function()use($ch,$hash,$raw){
            $w=row('SELECT hash FROM widgets WHERE channel_id=? AND kind=? FOR UPDATE',[$ch['id'],$ch['kind']]);
            if($w && $w['hash']===$hash && !pref($ch,'obs-link-'.$ch['kind']))storeWidgetLink($ch,$ch['kind'],$raw);
        });
    }catch(Throwable){error_log('STREOPS: widget link migration unavailable');}
}
function changeWidgetLink(array $ch,string $action):never {
    requirePermission($ch,'owner');
    $kind=post('kind');
    if(!isset(WIDGETS[$kind]))throw new UserError('Неизвестный виджет.');
    atomic(function()use($ch,$kind,$action){
        $cid=$ch['id'];
        row('SELECT id FROM channels WHERE id=? FOR UPDATE',[$cid]);
        $w=row('SELECT hash FROM widgets WHERE channel_id=? AND kind=? FOR UPDATE',[$cid,$kind]);
        if(post('expected')!==($w['hash']??'') || ($w && post('confirm')!=='yes'))
            throw new UserError('Ссылка изменилась или действие не подтверждено. Обновите страницу виджетов.');
        if($action==='widget-revoke'){
            sql('DELETE FROM widgets WHERE channel_id=? AND kind=?',[$cid,$kind]);
            sql('DELETE FROM preferences WHERE channel_id=? AND name=?',[$cid,'obs-link-'.$kind]);
        }else{
            $raw=token();
            sql('INSERT INTO widgets VALUES (?,?,?) ON DUPLICATE KEY UPDATE hash=VALUES(hash)',[$cid,$kind,hash('sha256',$raw)]);
            storeWidgetLink($ch,$kind,$raw);
        }
    });
    flash($action==='widget-revoke'?'Ссылка отозвана.':'Ссылка готова. Скопируйте её в источник «Браузер» в OBS.');
    go('/panel/widgets?kind='.$kind.(post('mode')==='custom'?'&mode=custom':''));
}
function widgetLinkTools(array $ch,string $kind):string {
    if(!allowed($ch,'owner'))return '';
    $w=row('SELECT hash FROM widgets WHERE channel_id=? AND kind=?',[$ch['id'],$kind]);
    $fields=hidden('kind',$kind).hidden('expected',$w['hash']??'').hidden('mode',query('mode')==='custom'?'custom':'');
    $url='';
    if($w && ($key=pref($ch,'obs-link-'.$kind)['key']??'')){
        try{
            $raw=unseal($key);
            if(hash_equals($w['hash'],hash('sha256',$raw)))$url=appUrl().'/widget/'.$raw;
        }catch(Throwable){error_log('STREOPS: widget link unavailable');}
    }
    $status=$w?'Ссылка действует':'Для источника «Браузер»';
    if($w && $kind==='track' && musicOutput($ch)['connected'])$status.=' · OBS подключён';
    $body='<div class="obsLinks"><div><b>Ссылка OBS · '.h(WIDGETS[$kind]).'</b><small>'.h($status).'</small></div>';
    if(!$w)return $body.actionForm('widget',$fields.btn('Создать ссылку',true)).'</div>';
    if($url){
        $body.='<div class="actions"><button type="button" class="button primary" id="obsCopy">Скопировать ссылку</button><a class="button" target="_blank" rel="noopener noreferrer" href="'.h($url).'">Открыть виджет</a></div>'.
            '<details id="obsAddress"><summary>Показать ссылку</summary><input type="text" aria-label="Ссылка для OBS" readonly autocomplete="off" value="'.h($url).'"><small>Не показывайте адрес в эфире.</small></details><small role="status" id="obsCopyStatus"></small>';
    }else{
        $body.='<p>Старая ссылка по-прежнему работает. Запустите источник в OBS и обновите эту страницу через несколько секунд, чтобы скопировать адрес.</p>';
    }
    $body.='<details class="obsReplace"><summary>Создать новую ссылку или отозвать текущую</summary><p>Текущая ссылка перестанет работать во всех сценах. Для смены оформления заменять её не нужно.</p><div class="actions">';
    foreach(['widget'=>'Создать новую ссылку','widget-revoke'=>'Отозвать ссылку'] as $action=>$title)
        $body.=actionForm($action,$fields.hidden('confirm','yes').btn($title),'',$title.'? Старый адрес отключится сразу.');
    return $body.'</div></details></div>';
}
