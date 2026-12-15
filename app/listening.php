<?php
declare(strict_types=1);

// The public catalog stores identifiers and display metadata only. Audio is streamed
// directly by the browser, never copied to the hosting account.
function audiusRequest(string $path): array {
    if (!function_exists('curl_init')) throw new UserError('Для онлайн-поиска нужен PHP cURL.');
    $url='https://api.audius.co/v1/tracks/'.$path.(str_contains($path,'?')?'&':'?').'app_name=STREOPS';
    $req=curl_init($url);
    curl_setopt_array($req,[CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_RETURNTRANSFER=>true,
        CURLOPT_CONNECTTIMEOUT=>2,CURLOPT_TIMEOUT=>5,CURLOPT_MAXFILESIZE=>2097152,
        CURLOPT_USERAGENT=>'STREOPS/1.10 (+https://streops.ru)',CURLOPT_HTTPHEADER=>['Accept: application/json']]);
    $body=curl_exec($req);
    $code=(int)curl_getinfo($req,CURLINFO_RESPONSE_CODE);
    $result=is_string($body)?json_decode($body,true):null;
    if ($code!==200 || !is_array($result['data']??null)) throw new UserError($code===429?'Лимит поиска достигнут. Попробуйте через минуту.':'Онлайн-каталог временно недоступен.');
    return $result['data'];
}
function audiusItem(array $raw): ?array {
    $id=$raw['id']??'';
    $duration=(int)($raw['duration']??0);
    if (!is_string($id) || !preg_match('/^[a-zA-Z0-9]{3,16}$/D',$id) ||
        empty($raw['is_streamable']) || empty($raw['is_available']) || empty($raw['access']['stream']) ||
        !empty($raw['is_delete']) || !empty($raw['is_unlisted']) || !empty($raw['is_scheduled_release']) ||
        !empty($raw['is_stream_gated']) || !empty($raw['stream_conditions']) || !empty($raw['stem_of']) ||
        $duration<1 || $duration>86400) return null;
    $artist=trim((string)($raw['user']['name']??''));
    $song=trim((string)($raw['title']??''));
    if (!$artist || !$song || nonSong($song)) return null;
    $cover=$raw['cover_art_sizes']??'';
    if (!is_string($cover) || !preg_match('/^[a-zA-Z0-9]{20,90}$/D',$cover)) $cover='';
    return ['id'=>$id,'artist'=>mb_substr($artist,0,64),'song'=>mb_substr($song,0,92),
        'duration'=>$duration,'cover'=>$cover];
}
function audiusImage(string $cid): string {
    return preg_match('/^[a-zA-Z0-9]{20,90}$/D',$cid)?'https://creatornode.audius.co/content/'.$cid.'/480x480.jpg':'/assets/music/record.svg';
}
function audiusCache(string $id): string {
    return ROOT.'/var/audius-'.substr(hash('sha256',$id),0,1).'.json';
}
function audiusRead(string $id): ?array {
    $path=audiusCache($id);
    $f=@fopen($path,'r');
    if (!$f) return null;
    try {
        if (!flock($f,LOCK_SH)) return null;
        $entries=data(stream_get_contents($f));
        return $entries[$id]??null;
    } finally {fclose($f);}
}
function cacheAudius(array $items): void {
    $groups=[];
    foreach ($items as $item) $groups[audiusCache($item['id'])][]=$item;
    foreach ($groups as $path=>$group) {
        $f=@fopen($path,'c+');
        if (!$f) continue;
        try {
            if (!flock($f,LOCK_EX)) continue;
            $entries=data(stream_get_contents($f));
            foreach ($group as $item) {
                unset($entries[$item['id']]);
                $entries[$item['id']]=['time'=>time(),'item'=>$item];
            }
            rewind($f);ftruncate($f,0);
            fwrite($f,j(array_slice($entries,-256,null,true)));
        } finally {fclose($f);}
    }
}
function audiusOrder(string $url): array {
    if (!preg_match('/^audius:([a-zA-Z0-9]{3,16})$/D',$url,$m)) throw new UserError('Некорректный идентификатор песни.');
    $id=$m[1]; $entry=audiusRead($id);
    if (($entry['time']??0)>time()-900) $item=$entry['item'];
    else {
        $item=audiusItem(audiusRequest($id));
        if (!$item || $item['id']!==$id) throw new UserError('Запись недоступна для воспроизведения.');
        cacheAudius([$item]);
    }
    return [$url,'au'.substr(hash('sha256',$url),0,10),$item['artist'].' — '.$item['song']];
}
function audiusSource(string $url): string {
    if (!preg_match('/^audius:([a-zA-Z0-9]{3,16})$/D',$url,$m)) return '';
    return 'https://api.audius.co/v1/tracks/'.$m[1].'/stream?app_name=STREOPS';
}
function matchesMusic(string $title,array $aliases): bool {
    $name=' '.str_replace('ё','е',mixText($title)).' ';
    foreach ($aliases as $alias) {
        $needle=str_replace('ё','е',mixText($alias));
        if (!$needle) continue;
        if (str_contains($name,' '.$needle.' ')) return true;
        $words=explode(' ',$needle);
        if (count($words)>1 && !array_diff($words,explode(' ',trim($name)))) return true;
    }
    return false;
}
function findStreams(string $term,array $aliases): array {
    $path=ROOT.'/var/stream-search-'.substr(hash('sha256',mb_strtolower($term)),0,1).'.json';
    $key=hash('sha256',mb_strtolower($term));
    $cache=is_file($path)?data(file_get_contents($path)):[];
    if (($cache[$key]['time']??0)>time()-600) return $cache[$key]['items'];
    limit('audius:search',60,60);
    try {
        $rows=audiusRequest('search?'.http_build_query(['query'=>$term,'limit'=>30]));
    } catch (UserError $e) {
        // Fall back to recent metadata only. audiusOrder rechecks playback permissions.
        if (($cache[$key]['time']??0)>time()-86400 && !empty($cache[$key]['items'])) return $cache[$key]['items'];
        throw $e;
    }
    $items=[]; $seen=[];
    foreach ($rows as $raw) {
        if (!is_array($raw) || !($item=audiusItem($raw))) continue;
        $name=$item['artist'].' '.$item['song'];
        if (!matchesMusic($name,$aliases) || isset($seen[mixText($name)])) continue;
        $seen[mixText($name)]=true;
        $items[]=$item;
        if (count($items)>=12) break;
    }
    cacheAudius($items);
    unset($cache[$key]);
    $cache[$key]=['time'=>time(),'items'=>$items];
    file_put_contents($path,j(array_slice($cache,-16,null,true)),LOCK_EX);
    return $items;
}

// Require both artist and title. A match of just the artist, a remix, or
// two different recordings with the same metadata must never start by accident.
function songKey(string $text): string {
    return str_replace('ё','е',mixText($text));
}
function sameRecording(array $target,string $artist,string $song,int $duration=0): bool {
    if (!songKey($target['artist']) || !songKey($target['song'])) return false;
    if ($duration && $target['duration'] && abs($duration-$target['duration'])>4) return false;
    $wanted=songKey($target['artist'].' '.$target['song']);
    if ((songKey($artist)===songKey($target['artist']) && songKey($song)===songKey($target['song'])) ||
        songKey($song)===$wanted) return true;
    // Spacing in an upload title may differ. Require both durations for this looser comparison.
    if (!$duration || !$target['duration']) return false;
    $compact=static fn($v)=>str_replace(' ','',songKey($v));
    return ($compact($song)===$compact($target['song']) && songKey($artist)===songKey($target['artist'])) ||
        (str_starts_with(songKey($song),songKey($target['artist']).' ') && $compact($song)===$compact($wanted));
}
function listeningRow(string $url,string $title,string $artist,string $art,string $detail,bool $native=true,int $seconds=0): string {
    $image='<img src="'.h($art).'" alt="" width="48" height="48" loading="lazy" referrerpolicy="no-referrer" data-image-fallback="/assets/music/record.svg">';
    $name='<div class="result-name"><b>'.h($title).'</b><span>'.h($artist).'</span><small>'.h($detail).'</small></div>';
    if ($native) {
        $play='<button class="button listen-now" type="submit" name="intent" value="now" aria-label="Слушать '.h($title).'">'.playerIcon('imgPause').'<span>Слушать</span></button>';
        $actions=actionForm('track-add',hidden('query',$url).$play.'<button class="button queue-add" type="submit" name="intent" value="queue" title="В очередь" aria-label="В очередь · '.h($title).'">+</button>','listen-actions');
    } else {
        $actions='<button class="button find-recording" type="button" data-edition="'.h($url).'" data-label="'.h($title).'" data-by="'.h($artist).'" data-seconds="'.$seconds.'" aria-label="Найти запись '.h($title).'">Найти</button>';
    }
    return '<article class="listen-row">'.$image.$name.$actions.'</article>';
}
function streamResults(array $ch,string $term,array $aliases): never {
    $html='';$count=0;$hint='';$exact=[];
    $target=recordingMeta(query('artist'),query('song')?:$term,min(86400,max(0,(int)query('duration')))*1000);
    try { $items=findStreams($term,$aliases); }
    catch (UserError $e) { $items=[]; $hint=$e->getMessage(); }
    // Some uploads are indexed only under the title. Restrict extra results
    // to the requested artist even if the provider ignored part of the query.
    if ($target['artist'] && !array_filter($items,fn($t)=>sameRecording($target,$t['artist'],$t['song'],$t['duration']))
        && mb_strlen($target['artist'])>=2 && mb_strlen($target['artist'])<=90 && $term!==$target['artist']) {
        try {
            $more=findStreams($target['artist'],artistNames($target['artist']));
            foreach ($more as $t) if (sameRecording($target,$t['artist'],$t['song'],$t['duration']) ||
                matchesMusic($t['artist'].' '.$t['song'],[$term])) $items[]=$t;
        } catch (UserError) {}
    }
    $seen=[];
    foreach ($items as $item) {
        $url='audius:'.$item['id'];
        if (isset($seen[$url])) continue;
        $seen[$url]=true;
        $length=intdiv($item['duration'],60).':'.sprintf('%02d',$item['duration']%60);
        if (sameRecording($target,$item['artist'],$item['song'],$item['duration'])) $exact[]=$url;
        $html.=listeningRow($url,$item['song'],$item['artist'],audiusImage($item['cover']),'Audius · '.$length);
        $count++;
    }
    if ($count) $hint='';
    jsonOut(compact('html','count','hint','exact'));
}
function recordingTools(array $ch): string {
    $bindings=array_map(fn($item)=>$item['url'],pref($ch,'song-editions'));
    return '<div class="recording-tools" data-bindings="'.h(j($bindings)).'" data-jam="'.(int)jamendoReady().'" data-sound="'.(int)soundReady().'">'.
        '<details class="source-settings"><summary>Источники и звук</summary><label>Искать сначала<select data-priority><option value="streams">Audius</option>'.
        (jamendoReady()?'<option value="jamendo">Jamendo</option>':'').(soundReady()?'<option value="soundcloud">SoundCloud</option>':'').'</select></label>'.
        '<small>Jamendo · '.(jamendoReady()?'ключ указан':'нужен client_id').' · SoundCloud · '.(soundReady()?'ключи указаны':'нужны ключи').'</small>'.
        '<label><input type="checkbox" data-leveling> Выравнивать громкость моих MP3 в браузере</label><small data-health>Статус каталогов появится после поиска.</small></details>'.
        '<div hidden>'.actionForm('track-add',hidden('intent','now').hidden('query',''),'edition-replay').'</div>'.
        '<div class="recording-context" hidden><div><small>Поиск по ссылке</small><b></b></div>'.
        '<button type="button" class="button" data-release-link>Сбросить</button></div></div>';
}
function saveEdition(array $ch,string $edition,string $url,string $title): void {
    // libraryOrder has already resolved this URL and checked its availability.
    if (!preg_match('/^(?:ya:[0-9]{1,20}|sp:[a-zA-Z0-9]{22}|am:[0-9]{1,20}|dz:[0-9]{1,18}|sc:[a-zA-Z0-9_-]{1,120}\/[a-zA-Z0-9_-]{1,180})$/D',$edition) ||
        !audioTrack(['url'=>$url])) throw new UserError('Выберите воспроизводимую запись для этой ссылки.');
    $list=pref($ch,'song-editions');
    unset($list[$edition]);
    $list[$edition]=compact('url','title');
    setPref($ch,'song-editions',array_slice($list,-100,null,true));
}
