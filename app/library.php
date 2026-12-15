<?php
declare(strict_types=1);

require_once __DIR__.'/soundcloud.php';
require_once __DIR__.'/covers.php';

function libraryPath(array $ch,string $id): string {
    if (!preg_match('/^m[a-f0-9]{11}$/D',$id)) throw new UserError('Неверный код записи.');
    return ROOT.'/var/audio-'.(int)$ch['id'].'-'.$id.'.mp3';
}
function libraryOrder(array $ch,string $query,string $hint='',?array $limits=null): array {
    $query=trim($query);
    if ($query==='' || mb_strlen($query)>700) throw new UserError('Введите название или ссылку длиной до 700 символов.');
    if (str_starts_with($query,'library:')) {
        $id=substr($query,8);
        $items=pref($ch,'library');
        if (!isset($items[$id]) || !is_file(libraryPath($ch,$id))) throw new UserError('Запись удалена из фонотеки.');
        return [$query,$id,$items[$id]];
    }
    $mode=sourceMode($ch);
    if (preg_match('~^(?:https?://)?(?:(?:m|www)\.)?soundcloud\.com/~i',$query)) return soundOrder($query,0,$limits);
    if (preg_match('~^(?:www\.|[a-z0-9.-]+\.[a-z]{2,}/)~i',$query)) $query='https://'.$query;
    if (preg_match('~^https?://~i',$query)) {
        if (!$hint && $mode==='soundcloud' && soundReady()) $hint=externalSongTitle($query);
        if (!$hint || str_starts_with($hint,'YouTube · ')) throw new UserError('Нужна аудиоверсия. Введите название из фонотеки или ссылку на трек SoundCloud.');
        $query=$hint;
    }
    if ($mode==='soundcloud') return soundOrder($query,$limits['minutes']??0,$limits);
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
        if (!in_array(post('source'),['library','soundcloud'],true)) throw new UserError('Выберите источник музыки.');
        setPref($ch,'library-mode',['enabled'=>post('source')==='library','source'=>post('source')]);
        $auto=mixOptions($ch);
        if ($auto['enabled'] && $auto['activeUntil']>time()) mixRefill($ch,true);
        go('/panel/music');
    }
    if ($op==='cover') {
        $id=post('key');
        $path=libraryPath($ch,$id);
        $bytes=coverUpload();
        if (!$bytes || !isset(pref($ch,'library')[$id]) || !is_file($path)) throw new UserError('Укажите обложку для существующей записи.');
        storeCover($path.'.cover',$bytes);
        go('/panel/music');
    }
    if ($op==='upload') {
        if (!class_exists('finfo')) throw new UserError('Включите расширение PHP fileinfo в настройках хостинга.');
        $file=$_FILES['audio']??[];

        if (empty($file['tmp_name']) || $file['error']!==UPLOAD_ERR_OK || $file['size']>20971520 ||
            !is_uploaded_file($file['tmp_name']) || (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name'])!=='audio/mpeg')
            throw new UserError('Загрузите MP3 до 20 МБ. Проверьте также лимит PHP на хостинге.');
        $tags=mp3Tags($file['tmp_name']);
        $cover=coverUpload()??$tags['image'];
        $detected=$tags['title']!==''?($tags['artist']!==''?$tags['artist'].' — ':'').$tags['title']:'';
        $title=post('title')?:($detected?:pathinfo((string)$file['name'],PATHINFO_FILENAME));
        if (trim($title)==='' || mb_strlen($title)>160) throw new UserError('Название должно содержать от 1 до 160 символов.');
        $id='m'.substr(bin2hex(random_bytes(6)),0,11);
        $path=libraryPath($ch,$id);
        if (!move_uploaded_file($file['tmp_name'],$path)) throw new UserError('Нет места или прав записи в var.');
        try {
            storeCover($path.'.cover',$cover);
            atomic(function() use($ch,$id,$title) {
                row('SELECT id FROM channels WHERE id=? FOR UPDATE',[$ch['id']]);
                $items=pref($ch,'library');
                if (count($items)>=100 || in_array(mb_strtolower(trim($title)),array_map('mb_strtolower',$items),true))
                    throw new UserError('Название уже занято или достигнут лимит 100 треков.');
                $items[$id]=trim($title);
                setPref($ch,'library',$items);
            });
        } catch (Throwable $e) { unlink($path); @unlink($path.'.cover'); throw $e; }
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
        if (is_file($path.'.cover')) unlink($path.'.cover');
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
        return ($client===''?'<details class="sc-provider"><summary>Открыть плеер SoundCloud</summary>':'').'<iframe title="SoundCloud" data-sc="'.h(soundUrl($track['url'])).'" data-song="'.h($track['id']).'" referrerpolicy="strict-origin" allow="autoplay; encrypted-media"></iframe>'.($client===''?'</details>':'').'<div class="audio-status" role="status"></div>';
    }
    if (!str_starts_with($track['url'],'library:')) return '';
    $src='?audio='.$track['video_id'].($client!==''?'&client='.$client:'');
    return '<audio preload="metadata" data-song="'.h($track['id']).'" src="'.h($src).'"></audio><small class="audio-status" role="status"></small>';
}
function libraryControls(array $ch): string {
    $items=pref($ch,'library');
    $cover='<label>Обложка · необязательно<input name="artwork" type="file" accept="image/jpeg,image/png,image/webp"></label>';
    $upload=actionForm('library',hidden('op','upload').'<label>MP3 · до 20 МБ, лимит PHP '.h(ini_get('upload_max_filesize')).'<input name="audio" type="file" accept=".mp3,audio/mpeg" required></label><label>Исполнитель и название<input name="title" maxlength="160" placeholder="Из тегов MP3 или имени файла"></label>'.$cover.btn('Загрузить',true),'stack');
    $list=$upload;
    foreach (array_reverse($items,true) as $id=>$title) {
        $list.='<div class="event-row">'.coverTag($ch,['url'=>'library:'.$id]).'<b>'.h($title).'</b>'.actionForm('track-add',hidden('query','library:'.$id).btn('В очередь')).
            '<details><summary class="button">Обложка</summary>'.actionForm('library',hidden('op','cover').hidden('key',$id).'<label>JPG, PNG или WebP до 4 МБ<input type="file" required name="artwork" accept="image/jpeg,image/png,image/webp"></label>'.btn('Сохранить'),'stack').'</details>'.
            actionForm('library',hidden('op','delete').hidden('key',$id).btn('Удалить'),'','Удалить запись из фонотеки?').'</div>';
    }
    $list=str_replace('<form method=', '<form enctype="multipart/form-data" method=', $list);
    $mode=sourceMode($ch);
    $buttons='';
    foreach (['library'=>'Мои MP3','soundcloud'=>'SoundCloud'] as $key=>$label) {
        $buttons.=actionForm('library',hidden('op','mode').hidden('source',$key).'<button class="button" aria-pressed="'.($mode===$key?'true':'false').'">'.$label.'</button>');
    }
    $hint=$mode==='library'?'Выберите песню из фонотеки или загрузите MP3.':(soundReady()?'Введите название песни или вставьте ссылку SoundCloud.':'Для заказа достаточно публичной ссылки SoundCloud. Поиск по названию требует ключей сервиса.');
    $search=$mode==='library'?'<input list="library-titles" name="query" aria-label="Название трека" placeholder="Найти трек в фонотеке" required><datalist id="library-titles">':'<input required name="query" maxlength="700" aria-label="Название или ссылка" placeholder="'.(soundReady()?'Исполнитель, трек или ссылка':'Ссылка на трек SoundCloud').'">';
    if ($mode==='library') {
        foreach ($items as $title) $search.='<option value="'.h($title).'"></option>';
        $search.='</datalist>';
    }
    return '<section class="box library-bar"><div class="source-tabs">'.$buttons.'<button type="button" class="button" data-open-dialog="catalog-dialog">Поиск по России</button><button type="button" class="button" data-open-dialog="library-dialog">Фонотека · '.count($items).'</button></div>'.
        actionForm('track-add',$search.btn('В очередь',true),'studio-search').'<p>'.h($hint).'</p></section>'.
        musicDialog('catalog-dialog','Музыка · Россия','<form class="studio-search" id="ru-search"><input type="search" required minlength="2" maxlength="90" aria-label="Артист или трек" placeholder="Дора, Монеточка, Кино…" name="term"><button class="button primary">Найти</button></form><p>Поиск в фонотеке и российском каталоге Apple. Для воспроизведения добавьте свой MP3 или вставьте в плеер публичную ссылку SoundCloud.</p><small role="status"></small><div id="ru-results"></div>').
        musicDialog('library-dialog','Моя фонотека','<p>Используйте записи, разрешённые для эфира. Если не выбрана картинка, возьмём обложку из MP3.</p>'.$list);
}

// Only the first approved order may be preloaded by the active widget.
function nextAudioOrder(array $ch): ?array {
    return row("SELECT id,url,video_id FROM tracks WHERE channel_id=? AND status='queued' AND video_id IS NOT NULL ORDER BY position,id LIMIT 1",[$ch['id']]);
}
function fadePlan(array $ch,?array $current,?array $next,string $client=''): string {
    $seconds=(int)(songOptions($ch)['fade']??4);
    $eligible=$seconds && $current && $next && str_starts_with($current['url'],'library:') && str_starts_with($next['url'],'library:');
    $src=$eligible?'?audio='.$next['video_id'].($client?'&client='.$client:''):'';
    return '<span hidden class="fade-plan" data-seconds="'.$seconds.'" data-next="'.h($eligible?$next['id']:'').'" data-src="'.h($src).'"></span>';
}
function catalogResults(array $ch,string $term): never {
    $term=trim($term);
    if (mb_strlen($term)<2 || mb_strlen($term)>90) jsonOut(['error'=>'Введите от 2 до 90 символов.']);
    if (session_status()===PHP_SESSION_ACTIVE) session_write_close();
    limit('catalog:'.$ch['id'],20,60);
    $library=pref($ch,'library');
    $byName=[]; $rows=[];
    foreach ($library as $key=>$title) {
        $byName[mixText($title)]=$key;
        if (mb_stripos($title,$term)!==false) $rows[$key]=['library:'.$key,$title,'',''];
    }
    $hint='';
    try {
        $file=ROOT.'/var/catalog-ru-'.(int)$ch['id'].'.json';
        $cache=is_file($file)?data(file_get_contents($file)):[];
        $key=hash('sha256',mb_strtolower($term));
        if (($cache[$key]['time']??0)<time()-3600) {
            limit('catalog:itunes',18,60);
            [$status,$body]=songLookup('https://itunes.apple.com/search',['term'=>$term,'country'=>'ru','entity'=>'song','limit'=>15]);
            if ($status!==200 || !isset($body['results'])) throw new UserError('Каталог недоступен');
            $items=[];
            foreach ($body['results'] as $item) {
                if (empty($item['artistName']) || empty($item['trackName']) || empty($item['trackId'])) continue;
                $art=$item['artworkUrl100']??'';
                if (!preg_match('~^https://[a-z0-9-]+\.mzstatic\.com/~i',$art)) $art='';
                $link=$item['trackViewUrl']??'';
                $artist=$item['artistViewUrl']??'';
                if (!str_starts_with($link,'https://music.apple.com/')) continue;
                if (!str_starts_with($artist,'https://music.apple.com/')) $artist='';
                $items[]=[(int)$item['trackId'],$item['artistName'].' — '.$item['trackName'],$art,$link,$artist];
            }
            unset($cache[$key]);
            $cache[$key]=['time'=>time(),'items'=>$items];
            file_put_contents($file,j(array_slice($cache,-24,null,true)),LOCK_EX);
        }
        foreach ($cache[$key]['items'] as [$id,$title,$art,$link,$artist]) {
            $local=$byName[mixText($title)]??null;
            $rows[$local??$id]=[$local?'library:'.$local:$link,$title,$art,$artist];
        }
    } catch (UserError $e) { $hint='Поиск Apple временно недоступен. Показаны совпадения из фонотеки.'; }
    $html='';
    foreach ($rows as [$url,$title,$art,$artist]) {
        $local=str_starts_with($url,'library:');
        $pic=$art?:coverSource($ch,['url'=>$url]);
        $html.='<article><img src="'.h($pic).'" alt="" width="48" height="48" loading="lazy" data-image-fallback="/assets/music/record.svg"><b>'.h($title).'</b><div>';
        if ($local) $html.=actionForm('track-add',hidden('query',$url).btn('В очередь · MP3',true));
        else {
            $html.='<a target="_blank" rel="noopener noreferrer" href="'.h($url).'">Apple Music ↗</a>';
            $html.='<a target="_blank" rel="noopener noreferrer" href="https://music.yandex.ru/search?text='.rawurlencode(str_replace(' — ',' ',$title)).'">Яндекс Музыка ↗</a>';
            if (soundReady() && sourceMode($ch)==='soundcloud') $html.=actionForm('track-add',hidden('query',$title).btn('Найти в SoundCloud и добавить'));
            else $html.='<a target="_blank" rel="noopener noreferrer" href="https://soundcloud.com/search/sounds?q='.rawurlencode($title).'">Поиск SoundCloud ↗</a>';
        }
        if ($artist) $html.='<a target="_blank" rel="noopener noreferrer" href="'.h($artist).'">Страница артиста ↗</a>';
        $html.='</div></article>';
    }
    jsonOut(['html'=>$html,'hint'=>$hint?:($html?'':'Ничего не найдено. Уточните имя или название.')]);
}
