<?php
declare(strict_types=1);

require_once __DIR__.'/soundcloud.php';
require_once __DIR__.'/covers.php';
require_once __DIR__.'/listening.php';
require_once __DIR__.'/catalogs.php';

function libraryPath(array $ch,string $id): string {
    if (!preg_match('/^m[a-f0-9]{11}$/D',$id)) throw new UserError('Неверный код записи.');
    return ROOT.'/var/audio-'.(int)$ch['id'].'-'.$id.'.mp3';
}
function libraryOrder(array $ch,string $query,string $hint='',?array $limits=null): array {
    $query=trim($query);
    if ($query==='' || mb_strlen($query)>700) throw new UserError('Введите название или ссылку длиной до 700 символов.');
    if (str_starts_with($query,'jamendo:')) {
        if ($limits!==null) throw new UserError('Выберите запись из источника заказов канала.');
        $item=jamendoTrack(substr($query,8));
        return [$query,'jm'.substr(hash('sha256',$query),0,10),$item['artist'].' — '.$item['song']];
    }
    if (str_starts_with($query,'audius:')) {
        if ($limits!==null) throw new UserError('Выберите запись из источника заказов канала.');
        return audiusOrder($query);
    }
    if (str_starts_with($query,'library:')) {
        $id=substr($query,8);
        $items=pref($ch,'library');
        if (!isset($items[$id]) || !is_file(libraryPath($ch,$id))) throw new UserError('Запись удалена из фонотеки.');
        return [$query,$id,$items[$id]];
    }
    $mode=sourceMode($ch);
    if (preg_match('~^(?:https?://)?(?:(?:m|www)\.)?soundcloud\.com/~i',$query)) {
        throw new UserError('Введите исполнителя и название песни.');
    }
    if (preg_match('~^(?:www\.|[a-z0-9.-]+\.[a-z]{2,}/)~i',$query)) $query='https://'.$query;
    if (preg_match('~^https?://~i',$query)) {
        if (!$hint && $mode==='audius') $hint=externalSongTitle($query);
        if (!$hint || str_starts_with($hint,'YouTube · ')) throw new UserError('Нужна аудиоверсия. Введите название песни.');
        $query=$hint;
    }
    if ($mode==='audius') {
        $songs=onlineSongs($query,$limits['minutes']??0);
        if (!$songs) throw new UserError('Нет доступных записей. Уточните исполнителя и название.');
        return audiusOrder(array_key_first($songs));
    }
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
        if (!in_array(post('source'),['library','audius'],true)) throw new UserError('Выберите источник музыки.');
        setPref($ch,'library-mode',['enabled'=>post('source')==='library','source'=>post('source')]);
        $auto=mixOptions($ch);
        if ($auto['enabled'] && $auto['activeUntil']>time()) mixRefill($ch,true);
        go('/panel/music');
    }
    if ($op==='unlink') {
        atomic(function() use ($ch) {
            row('SELECT id FROM channels WHERE id=? FOR UPDATE',[$ch['id']]);
            $bindings=pref($ch,'song-editions');
            unset($bindings[post('key')]);
            setPref($ch,'song-editions',$bindings);
        });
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

        limit('audio-upload:'.$ch['id'],12,300);
        if (!is_string($file['name']??null) || strtolower(pathinfo($file['name'],PATHINFO_EXTENSION))!=='mp3' ||
            !is_string($file['tmp_name']??null) || empty($file['tmp_name']) || $file['error']!==UPLOAD_ERR_OK || $file['size']>20971520 ||
            !is_uploaded_file($file['tmp_name']) || filesize($file['tmp_name'])!==$file['size'] || (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name'])!=='audio/mpeg')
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
            setPref($ch,'song-editions',array_filter(pref($ch,'song-editions'),fn($item)=>$item['url']!=='library:'.$id));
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
    if (preg_match('/^yt:([a-zA-Z0-9_-]{11})$/D',$track['url'],$m))
        return '<div class="yt-stage" data-song="'.(int)$track['id'].'" data-video="'.$m[1].'"></div><small class="audio-status" role="status"></small>';
    if (str_starts_with($track['url'],'jamendo:')) {
        $src='?jamendo='.substr($track['url'],8).($client!==''?'&client='.$client:'');
    } elseif (str_starts_with($track['url'],'audius:')) {
        $src=audiusSource($track['url']);
        if ($src==='') return '';
    } elseif (!str_starts_with($track['url'],'library:')) return '';
    else $src=($client===''?'/panel/music':'').'?audio='.$track['video_id'].($client!==''?'&client='.$client:'');
    return '<audio preload="metadata" data-song="'.h($track['id']).'" src="'.h($src).'"></audio><small class="audio-status" role="status"></small>';
}
function libraryControls(array $ch): string {
    $search=actionForm('track-add','<input name="query" type="search" required autocomplete="off" maxlength="700" aria-label="Исполнитель, трек или ссылка" placeholder="Название песни или ссылка">'.hidden('intent','now').btn('Слушать',true),'studio-search unified-search');
    return '<section class="box library-bar"><div class="source-tabs"><button type="button" class="button" data-scope="all" aria-pressed="true">Треки</button><button type="button" class="button" data-scope="artists" aria-pressed="false">Исполнители</button></div>'.
        $search.'<small role="status" class="search-note"></small><div id="ru-results"></div></section>';
}
// Only the first approved order may be preloaded by the active widget.
function nextAudioOrder(array $ch): ?array {
    return row("SELECT id,url,video_id FROM tracks WHERE channel_id=? AND status='queued' AND video_id IS NOT NULL ORDER BY position,id LIMIT 1",[$ch['id']]);
}
function fadePlan(array $ch,?array $current,?array $next,string $client=''): string {
    $settings=songOptions($ch);
    $seconds=(int)($settings['fade']??4);
    if (str_starts_with($current['url']??'','yt:') && empty($settings['yt_fade'])) $seconds=4;
    $compatible=fn($t)=>$t && preg_match('/^(library|audius|jamendo):/D',$t['url']);
    $eligible=$seconds && $compatible($current) && $compatible($next);
    $src='';
    if ($eligible) {
        $src=match(explode(':',$next['url'])[0]){
            'audius'=>audiusSource($next['url']),
            'jamendo'=>'?jamendo='.substr($next['url'],8).($client?'&client='.$client:''),
            default=>($client===''?'/panel/music':'').'?audio='.$next['video_id'].($client?'&client='.$client:'')
        };
    }
    return '<span hidden class="fade-plan" data-seconds="'.$seconds.'" data-next="'.h($eligible?$next['id']:'').'" data-src="'.h($src).'"></span>';
}
function catalogResults(array $ch,string $term): never {
    $term=trim($term);
    if ((mb_strlen($term)<2 && query('scope')!=='artists') || mb_strlen($term)>90) jsonOut(['error'=>'Введите от 2 до 90 символов.']);
    if (session_status()===PHP_SESSION_ACTIVE) session_write_close();
    $scope=query('scope');
    limit('catalog:'.(in_array($scope,['streams','deezer','jamendo'],true)?$scope.':':'local:').$ch['id'],40,60);
    $aliases=artistNames($term);
    if ($scope==='artists') artistPages($term);
    $byName=[]; $rows=[]; $exact=[]; $editions=[];
    $hint=''; $artists=[];
    $term=$aliases[0];
    if (!in_array($scope,['mp3','full'],true)) try {
        $file=ROOT.'/var/catalog-ru3-'.(int)$ch['id'].'.json';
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
                $items[]=[(int)$item['trackId'],$item['artistName'].' — '.$item['trackName'],$art,(int)round(($item['trackTimeMillis']??0)/1000)];
            }
            unset($cache[$key]);
            $cache[$key]=['time'=>time(),'items'=>$items];
            file_put_contents($file,j(array_slice($cache,-24,null,true)),LOCK_EX);
        }
        foreach ($cache[$key]['items'] as [$id,$title,$art,$seconds]) {
            $name=explode(' — ',$title,2)[0];
            if (mb_strlen($name)<=64 && !isset($artists[$name])) $artists[$name]=['name'=>$name,'cover'=>$art];
            $saved=$editions['am:'.$id]??null;
            if ($saved && audioTrack($saved)) {
                $rows[str_starts_with($saved['url'],'library:')?substr($saved['url'],8):$id]=[$saved['url'],$saved['title'],$art];
                continue;
            }
            $local=$byName[songKey($title)]??null;
            $rows[$local??$id]=[$local?'library:'.$local:'am:'.$id,$local?$library[$local]:$title,$art,$seconds];
        }
    } catch (UserError $e) { $hint='Поиск Apple временно недоступен. Нажмите «Слушать» для поиска на YouTube.'; }
    if (query('artists')==='1') jsonOut(['artists'=>array_slice(array_values($artists),0,6)]);
    $artistCard=''; $html=''; $more='';
    if ($artists) {
        $first=reset($artists);
        foreach ($artists as $candidate) if (artistKey($candidate['name'])===artistKey($term)) { $first=$candidate; break; }
        $artistCard='<article class="found-artist"><img width="48" height="48" alt="" src="'.h($first['cover']?:'/assets/music/note-d99c28a867.webp').'" data-image-fallback="/assets/music/note-d99c28a867.webp"><b>'.h($first['name']).'</b><button class="button" type="button" data-taste="'.h($first['name']).'">В мои вкусы</button></article>';
    }
    foreach ($rows as $item) {
        [$url,$title,$art]=$item;
        [$name,$artist]=trackParts(['url'=>$url,'title'=>$title]);
        if (audioTrack(['url'=>$url])) {
            $label=str_starts_with($url,'library:')?'Моя фонотека':'Выбранная версия · '.songLabel(['url'=>$url]);
            $html.=listeningRow($url,$name,$artist,coverSource($ch,['url'=>$url]),$label);
        } else {
            $more.=listeningRow($url,$name,$artist,$art?:'/assets/music/note-d99c28a867.webp','YouTube',false,$item[3]??0);
        }
    }
    jsonOut(['html'=>$html,'more'=>$more,'card'=>$artistCard,'count'=>count($rows),'hint'=>$hint,'exact'=>$exact]);
}
