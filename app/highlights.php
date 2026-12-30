<?php
declare(strict_types=1);
function highlightsSettings(array $ch): array {
    $v=pref($ch,'highlights');
    return ['enabled'=>!empty($v['enabled']),'duration'=>in_array($v['duration']??null,[15,30,45],true)?$v['duration']:30,'sensitivity'=>in_array($v['sensitivity']??null,['high','balanced','low'],true)?$v['sensitivity']:'balanced'];
}
function highlightsDir(array $ch): string {
    $id=(int)$ch['id'];if($id<1)throw new RuntimeException('Invalid channel');
    return ROOT.'/var/highlights/'.$id;
}
function highlightsFiles(array $ch): array {
    $list=pref($ch,'highlight-files')['items']??[];
    return is_array($list)?array_values(array_filter($list,static fn($r)=>is_array($r)&&preg_match('/^[a-f0-9]{32}$/D',(string)($r['id']??'')))):[];
}
function highlightsAuth(string $header): ?array {
    if(!preg_match('/^Bearer ([1-9][0-9]{0,18})\.([a-f0-9]{64})$/D',$header,$m))return null;
    $ch=row('SELECT id,owner_id FROM channels WHERE id=?',[$m[1]]);
    if(!$ch)return null;
    $saved=pref($ch,'highlight-token')['hash']??'';
    return is_string($saved)&&hash_equals($saved,hash('sha256',$m[2]))?$ch:null;
}
function highlightsAction(array $ch,string $action): never {
    requirePermission($ch,'owner');
    if($action==='highlights-settings'){
        $duration=(int)post('duration');$sensitivity=post('sensitivity');
        if(!in_array($duration,[15,30,45],true)||!in_array($sensitivity,['high','balanced','low'],true))throw new UserError('Недопустимые параметры нарезки.');
        setPref($ch,'highlights',['enabled'=>post('enabled')==='1','duration'=>$duration,'sensitivity'=>$sensitivity]);
        flash('Настройки нарезок сохранены.');
    }elseif($action==='highlights-token'){
        $secret=token();setPref($ch,'highlight-token',['hash'=>hash('sha256',$secret)]);
        $_SESSION['highlight_token_once']=['channel'=>(int)$ch['id'],'token'=>$ch['id'].'.'.$secret];flash('Новый ключ создан. Старый больше не работает.');
    }elseif($action==='highlights-revoke'){
        setPref($ch,'highlight-token',[]);unset($_SESSION['highlight_token_once']);flash('Помощник отключён.');
    }elseif($action==='highlights-delete'){
        $id=post('id');if(!preg_match('/^[a-f0-9]{32}$/D',$id))throw new UserError('Нарезка не найдена.');
        atomic(function()use($ch,$id){
            row('SELECT id FROM channels WHERE id=? FOR UPDATE',[$ch['id']]);
            $files=highlightsFiles($ch);$new=array_values(array_filter($files,static fn($f)=>$f['id']!==$id));
            if(count($files)===count($new))throw new UserError('Нарезка не найдена.');
            setPref($ch,'highlight-files',['items'=>$new]);
        });
        $path=highlightsDir($ch).'/'.$id.'.mp4';if(is_file($path)&&!is_link($path))@unlink($path);
        flash('Нарезка удалена из кабинета; локальный файл не затронут.');
    }
    go('/panel/misc?tab=clips');
}
function highlightsApi(string $method): never {
    $ip=$_SERVER['REMOTE_ADDR']??'unknown';limit('highlights:ip:'.$ip,40,60);
    $header=(string)($_SERVER['HTTP_X_STREOPS_KEY']??$_SERVER['HTTP_AUTHORIZATION']??$_SERVER['REDIRECT_HTTP_AUTHORIZATION']??'');
    $ch=highlightsAuth($header);if(!$ch)jsonOut(['error'=>'Invalid helper key'],401);
    $settings=highlightsSettings($ch);if(!$settings['enabled'])jsonOut(['enabled'=>false],403);
    if($method==='GET')jsonOut($settings);
    if($method!=='POST')jsonOut(['error'=>'Method not allowed'],405);
    limit('highlights:upload:'.$ch['id'],12,3600);
    $file=$_FILES['video']??null;
    if(!is_array($file)||($file['error']??null)!==UPLOAD_ERR_OK||!is_uploaded_file($file['tmp_name'])||$file['size']<32||$file['size']>20*1024*1024||filesize($file['tmp_name'])!==$file['size'])jsonOut(['error'=>'MP4 up to 20 MB required'],422);
    $meta=(new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    $head=file_get_contents($file['tmp_name'],false,null,0,12);
    if($meta!=='video/mp4'||substr((string)$head,4,4)!=='ftyp')jsonOut(['error'=>'Invalid MP4'],422);
    $id=bin2hex(random_bytes(16));$path=highlightsDir($ch);$hash=hash_file('sha256',$file['tmp_name']);
    try{
        $result=atomic(function()use($ch,$header,$file,$id,$path,$hash){
            row('SELECT id FROM channels WHERE id=? FOR UPDATE',[$ch['id']]);
            if(!highlightsAuth($header)||!highlightsSettings($ch)['enabled'])throw new UserError('Helper revoked');
            $files=highlightsFiles($ch);
            foreach($files as $item)if(($item['hash']??'')===$hash)return ['id'=>$item['id'],'duplicate'=>true];
            if(count($files)>=10||array_sum(array_column($files,'bytes'))+$file['size']>100*1024*1024)throw new UserError('Clip storage full. Download or remove previous clips.');
            if((!is_dir($path)&&!@mkdir($path,0700,true)&&!is_dir($path))||is_link($path)||!is_writable($path))throw new RuntimeException('Storage unavailable');
            if(($free=disk_free_space($path))!==false && $free<200*1024*1024+$file['size'])throw new UserError('Server storage temporarily unavailable. Local clip retained.');
            if(!move_uploaded_file($file['tmp_name'],$path.'/'.$id.'.mp4'))throw new RuntimeException('Save failed');
            chmod($path.'/'.$id.'.mp4',0600);
            $files[]=['id'=>$id,'hash'=>$hash,'bytes'=>(int)$file['size'],'created'=>now(),'score'=>min(100,max(0,(int)post('score')))];
            setPref($ch,'highlight-files',['items'=>$files]);return ['id'=>$id,'duplicate'=>false];
        });
    }catch(UserError $e){jsonOut(['error'=>$e->getMessage()],409);}
    catch(Throwable $e){if(is_file($path.'/'.$id.'.mp4'))@unlink($path.'/'.$id.'.mp4');throw $e;}
    jsonOut($result,201);
}
function highlightsDownload(array $ch): never {
    requirePermission($ch,'owner');$id=query('id');
    if(!preg_match('/^[a-f0-9]{32}$/D',$id)||!in_array($id,array_column(highlightsFiles($ch),'id'),true))jsonOut(['error'=>'Not found'],404);
    $p=highlightsDir($ch).'/'.$id.'.mp4';
    if(!is_file($p)||is_link($p))jsonOut(['error'=>'Not found'],404);
    session_write_close();header('Content-Type: video/mp4');header('Content-Disposition: attachment; filename="streops-'.$id.'.mp4"');header('Content-Length: '.filesize($p));readfile($p);exit;
}
function highlightsScreen(array $u,array $ch): string {
    $v=highlightsSettings($ch);$token=pref($ch,'highlight-token')['hash']??'';
    $once=$_SESSION['highlight_token_once']??null;unset($_SESSION['highlight_token_once']);
    $main='<section class="box content"><div class="section-head"><h2>Автоматические нарезки</h2><small>'.($v['enabled']?'Включено':'Выключено').'</small></div><p>Помощник на компьютере анализирует звук и движение в буфере повтора OBS, сохраняет MP4 во время эфира и может отправлять готовые ролики сюда. Зрители и чат не нужны.</p>'.
      actionForm('highlights-settings','<label><input type="checkbox" name="enabled" value="1"'.($v['enabled']?' checked':'').'> Включить нарезки</label><label>Длительность<select name="duration">'.implode('',array_map(static fn($n)=>'<option value="'.$n.'"'.($n===$v['duration']?' selected':'').'>'.$n.' сек.</option>',[15,30,45])).'</select></label><label>Чувствительность<select name="sensitivity">'.implode('',array_map(static fn($k,$label)=>'<option value="'.$k.'"'.($k===$v['sensitivity']?' selected':'').'>'.$label.'</option>',['low','balanced','high'],['Только яркие пики','Сбалансированная','Больше моментов'])).'</select></label>'.btn('Сохранить',true),'stack').
      '<h3>Подключение OBS</h3><p>OBS 28+, Python 3 и FFmpeg. В OBS включите сервер WebSocket с паролем и буфер повтора на 120 секунд. Скачайте помощник: его нужно запускать на компьютере, где работает OBS.</p><div class="actions"><a class="button" href="/assets/streops-highlights.py" download>Скачать помощник</a><a class="button" href="/assets/streops-highlights-guide.txt" download>Инструкция</a>'.actionForm('highlights-token',btn($token?'Заменить ключ':'Создать ключ'),'','Создать новый ключ помощника?').($token?actionForm('highlights-revoke',btn('Отозвать ключ'),'','Отключить помощник?'):'').'</div>';
    if(is_array($once)&&($once['channel']??null)===(int)$ch['id'])$main.='<label>Ключ помощника (показывается один раз)<input readonly value="'.h($once['token']).'"></label>';
    $main.='<p><small>Хранилище: 10 нарезок, до 20 МБ каждая, максимум 100 МБ. Автоматической публикации в соцсетях нет.</small></p></section><section class="box content"><h2>Мои нарезки</h2>';
    $files=array_reverse(highlightsFiles($ch));
    foreach($files as $item)$main.='<div class="event-row"><div><b>Нарезка · '.h(displayTime($item['created'],$u['timezone'])).'</b><small>'.number_format($item['bytes']/1048576,1).' МБ · интенсивность '.(int)$item['score'].'/100</small></div><div class="actions"><a class="button" href="/panel/highlights/download?id='.h($item['id']).'">Скачать MP4</a>'.actionForm('highlights-delete',hidden('id',$item['id']).btn('Удалить'),'','Удалить копию с сайта?').'</div></div>';
    if(!$files)$main.='<p>Готовых роликов пока нет. Запустите помощник во время эфира.</p>';
    return $main.'</section><section class="box content"><h2>Редактор нарезок</h2><p>Откройте скачанный ролик или собственную запись. Обрезка, текст и экспорт выполняются на вашем устройстве.</p><div id="highlight-editor"><label>Видео<input id="hl-file" type="file" accept="video/mp4,video/webm,video/*"></label><video id="hl-video" controls playsinline hidden></video><canvas id="hl-canvas" hidden></canvas><div class="actions"><label>Начало, сек.<input id="hl-start" type="number" min="0" step=".1" value="0"></label><label>Конец, сек.<input id="hl-end" type="number" min="0" step=".1" value="30"></label><label>Формат<select id="hl-format"><option value="landscape">16:9</option><option value="portrait">9:16</option><option value="square">1:1</option></select></label></div><label>Надпись снизу<input id="hl-caption" maxlength="160" placeholder="Например: Вот это момент!"></label><div class="actions"><button type="button" class="button" id="hl-preview" disabled>Предпросмотр</button><button type="button" class="button primary" id="hl-export" disabled>Экспортировать видео</button></div><p id="hl-status" role="status"></p></div></section><link rel="stylesheet" href="/assets/highlights.v1.css"><script defer src="/assets/highlights.v1.js"></script>';
}
