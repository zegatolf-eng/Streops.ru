<?php
declare(strict_types=1);

require_once __DIR__.'/soundcloud.php';

function libraryPath(array $ch,string $id): string {
    if (!preg_match('/^m[a-f0-9]{11}$/D',$id)) throw new UserError('Неверный код записи.');
    return ROOT.'/var/audio-'.(int)$ch['id'].'-'.$id.'.mp3';
}
function libraryOrder(array $ch,string $query,string $hint='',?array $limits=null): array {
    if (str_starts_with($query,'library:')) {
        $id=substr($query,8);
        $items=pref($ch,'library');
        if (!isset($items[$id]) || !is_file(libraryPath($ch,$id))) throw new UserError('Запись удалена из фонотеки.');
        return [$query,$id,$items[$id]];
    }
    $mode=sourceMode($ch);
    if (preg_match('~^(?:https?://)?(?:(?:m|www)\.)?soundcloud\.com/~i',$query)) return soundOrder($query,0,$limits);
    if ($mode==='soundcloud' && !($hint!=='' && str_starts_with($query,'https://www.youtube.com/'))) return soundOrder($query,$limits['minutes']??0,$limits);
    if ($mode==='youtube') return resolveSongOrder($query,$hint,$limits);
    $q=mb_strtolower(trim($query));
    if ($q==='') throw new UserError('Введите название.');
    $matches=[];
    foreach (pref($ch,'library') as $id=>$name) {
        $key=mb_strtolower($name);
        if ($key===$q) return libraryOrder($ch,'library:'.$id);
        if (str_contains($key,$q)) $matches[]=$id;
    }
    if (count($matches)!==1) throw new UserError('Уточните название из фонотеки канала.');
    return libraryOrder($ch,'library:'.$matches[0]);
}
function libraryManage(array $ch): never {
    $op=post('op');
    if ($op==='mode') {
        if (!in_array(post('source'),['library','youtube','soundcloud'],true)) throw new UserError('Выберите источник музыки.');
        setPref($ch,'library-mode',['enabled'=>post('source')==='library','source'=>post('source')]);
        $auto=mixOptions($ch);
        if ($auto['enabled'] && $auto['activeUntil']>time()) mixRefill($ch,true);
        go('/panel/music');
    }
    if ($op==='upload') {
        if (!class_exists('finfo')) throw new UserError('Включите расширение PHP fileinfo в настройках хостинга.');
        $file=$_FILES['audio']??[];
        $title=post('title')?:pathinfo((string)($file['name']??''),PATHINFO_FILENAME);
        if (empty($file['tmp_name']) || $file['error']!==UPLOAD_ERR_OK || $file['size']>20971520 ||
            !is_uploaded_file($file['tmp_name']) || (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name'])!=='audio/mpeg')
            throw new UserError('Загрузите MP3 до 20 МБ. Проверьте также лимит PHP на хостинге.');
        if (trim($title)==='' || mb_strlen($title)>160) throw new UserError('Название должно содержать от 1 до 160 символов.');
        $id='m'.substr(bin2hex(random_bytes(6)),0,11);
        $path=libraryPath($ch,$id);
        if (!move_uploaded_file($file['tmp_name'],$path)) throw new UserError('Нет места или прав записи в var.');
        try {
            atomic(function() use($ch,$id,$title) {
                row('SELECT id FROM channels WHERE id=? FOR UPDATE',[$ch['id']]);
                $items=pref($ch,'library');
                if (count($items)>=100 || in_array(mb_strtolower(trim($title)),array_map('mb_strtolower',$items),true))
                    throw new UserError('Название уже занято или достигнут лимит 100 треков.');
                $items[$id]=trim($title);
                setPref($ch,'library',$items);
            });
        } catch (Throwable $e) { unlink($path); throw $e; }
        flash('Трек сохранён. Откройте фонотеку и нажмите «В очередь».');
    } elseif ($op==='delete') {
        $id=post('key');
        $path=libraryPath($ch,$id);
        atomic(function() use($ch,$id) {
            row('SELECT id FROM channels WHERE id=? FOR UPDATE',[$ch['id']]);
            if (row("SELECT id FROM tracks WHERE channel_id=? AND url=? AND status IN ('playing','queued')",[$ch['id'],'library:'.$id])) throw new UserError('Сначала уберите трек из очереди и остановите воспроизведение.');
            $items=pref($ch,'library');
            unset($items[$id]);
            setPref($ch,'library',$items);
            setPref($ch,'song-favorites',array_values(array_diff(pref($ch,'song-favorites'),['library:'.$id])));
        });
        if (is_file($path)) unlink($path);
    }
    go('/panel/music');
}
function libraryStream(array $ch): never {
    $id=query('audio');
    $path=libraryPath($ch,$id);
    if (!isset(pref($ch,'library')[$id]) || !is_file($path)) { http_response_code(404); exit; }
    if (session_status()===PHP_SESSION_ACTIVE) session_write_close();
    $size=filesize($path);
    $start=0; $end=$size-1;
    header('Content-Type: audio/mpeg');
    header('X-Content-Type-Options: nosniff');
    header('Accept-Ranges: bytes');
    if (isset($_SERVER['HTTP_RANGE'])) {
        if (!preg_match('/^bytes=(\d+)-(\d*)$/D',$_SERVER['HTTP_RANGE'],$m) ||
            ($start=(int)$m[1])>= $size || ($end=$m[2]===''?$end:min($end,(int)$m[2]))<$start) {
            header("Content-Range: bytes */$size"); http_response_code(416); exit;
        }
        http_response_code(206);
        header("Content-Range: bytes $start-$end/$size");
    }
    $left=$end-$start+1;
    header("Content-Length: $left");
    $fp=fopen($path,'rb');
    fseek($fp,$start);
    while ($left>0 && !connection_aborted() && ($block=fread($fp,min(65536,$left)))!==false && $block!=='') {
        echo $block; $left-=strlen($block);
    }
    fclose($fp); exit;
}
function songMedia(array $track,string $client=''): string {
    if (songLabel($track)==='SoundCloud') {
        return '<iframe title="SoundCloud" data-sc="'.h(soundUrl($track['url'])).'" data-song="'.h($track['id']).'" referrerpolicy="strict-origin" allow="autoplay"></iframe><div class="audio-status" role="status"></div>';
    }
    if (!str_starts_with($track['url'],'library:')) return youtubeFrame($track['video_id'],$client!==''?(string)$track['id']:null);
    $src='?audio='.$track['video_id'].($client!==''?'&client='.$client:'');
    return '<audio preload="metadata" data-song="'.h($track['id']).'" src="'.h($src).'"></audio><small class="audio-status" role="status"></small>';
}
function libraryControls(array $ch): string {
    $items=pref($ch,'library');
    $upload=actionForm('library',hidden('op','upload').'<label>Название<input name="title" maxlength="160" placeholder="Исполнитель — песня"></label><label>MP3 · до 20 МБ, лимит PHP '.h(ini_get('upload_max_filesize')).'<input name="audio" type="file" accept=".mp3,audio/mpeg" required></label>'.btn('Загрузить',true),'stack');
    $list=str_replace('<form method=', '<form enctype="multipart/form-data" method=', $upload);
    foreach ($items as $id=>$title) {
        $list.='<div class="event-row"><b>'.h($title).'</b>'.actionForm('track-add',hidden('query','library:'.$id).btn('В очередь')).actionForm('library',hidden('op','delete').hidden('key',$id).btn('Удалить'),'','Удалить запись из фонотеки?').'</div>';
    }
    $mode=sourceMode($ch);
    $buttons='';
    foreach (['youtube'=>'YouTube','soundcloud'=>'SoundCloud','library'=>'Мои MP3'] as $key=>$label) {
        $buttons.=actionForm('library',hidden('op','mode').hidden('source',$key).'<button class="button" aria-pressed="'.($mode===$key?'true':'false').'">'.$label.'</button>');
    }
    $hint=match ($mode) {
        'soundcloud'=>soundReady()?'Название песни или ссылка SoundCloud':'Вставьте ссылку SoundCloud на трек. Для поиска по названию нужны ключи API.',
        'library'=>'Введите название загруженного MP3',
        default=>'Название песни или ссылка на видео',
    };
    return '<section class="box library-bar"><div class="source-tabs">'.$buttons.'<button class="button" data-open-dialog="library-dialog">Фонотека · '.count($items).'</button></div>'.
        actionForm('track-add','<input required name="query" maxlength="700" aria-label="Название или ссылка" placeholder="Исполнитель, трек или ссылка">'.btn('В очередь',true),'studio-search').
        '<p>'.h($hint).' · Выбор источника применяется к новым заказам.</p></section>'.
        musicDialog('library-dialog','Моя фонотека','<p>Загружайте только записи, которые можно использовать в эфире. Файлы занимают место на хостинге.</p>'.$list);
}
