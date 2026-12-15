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
        CURLOPT_USERAGENT=>'STREOPS/1.9 (+https://streops.ru)',CURLOPT_HTTPHEADER=>['Accept: application/json']]);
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
    $rows=audiusRequest('search?'.http_build_query(['query'=>$term,'limit'=>30]));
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

// Native recordings can be started immediately or added without interrupting playback.
function listeningRow(string $url,string $title,string $artist,string $art,string $detail,bool $native=true): string {
    $image='<img src="'.h($art).'" alt="" width="48" height="48" loading="lazy" referrerpolicy="no-referrer" data-image-fallback="/assets/music/record.svg">';
    $name='<div class="result-name"><b>'.h($title).'</b><span>'.h($artist).'</span><small>'.h($detail).'</small></div>';
    $play='<button class="button listen-now" type="'.($native?'submit':'button').'" '.
        ($native?'name="intent" value="now"':'data-play-link="'.h($url).'" data-label="'.h($title).'" data-by="'.h($artist).'"').
        ' aria-label="Слушать '.h($title).'">'.playerIcon('imgPause').'<span>Слушать</span></button>';
    $actions=$native?actionForm('track-add',hidden('query',$url).$play.'<button class="button queue-add" type="submit" name="intent" value="queue" title="В очередь" aria-label="В очередь · '.h($title).'">+</button>','listen-actions'):$play;
    return '<article class="listen-row">'.$image.$name.$actions.'</article>';
}
function streamResults(array $ch,string $term,array $aliases): never {
    $html='';$count=0;$hint='';
    try {
        foreach (findStreams($term,$aliases) as $item) {
            $length=intdiv($item['duration'],60).':'.sprintf('%02d',$item['duration']%60);
            $html.=listeningRow('audius:'.$item['id'],$item['song'],$item['artist'],audiusImage($item['cover']),'Audius · '.$length);
            $count++;
        }
    } catch (UserError $e) {$hint=$e->getMessage();}
    if (soundReady()) {
        try {
            if ($count<12) {
                [$url,,$title]=soundOrder($term);
                if (matchesMusic($title,$aliases)) {
                    [$name,$artist]=trackParts(['url'=>$url,'title'=>$title]);
                    $html.=listeningRow($url,$name,$artist,coverSource($ch,['url'=>$url]),'SoundCloud');
                    $count++;
                }
            }
        } catch (UserError $e) { /* An unavailable optional search must not suppress other tracks. */ }
    }
    jsonOut(compact('html','count','hint'));
}

// The embedded recording lives in the panel, separate from the OBS output.
// Save a channel-specific association only after an explicit choice by the owner.
function browserEdition(array $ch): string {
    $library=pref($ch,'library');
    $bindings=array_map(fn($item)=>$item['url'],pref($ch,'song-editions'));
    $options='<option value="">Выберите эту песню из фонотеки</option>';
    foreach ($library as $key=>$title) $options.='<option value="library:'.h($key).'">'.h($title).'</option>';
    $binding=$library?'<details class="edition-pick"><summary>Использовать свой MP3 для этой песни</summary>'.
        actionForm('track-add',hidden('intent','now').hidden('edition','').
        '<select required name="query" aria-label="Запись из фонотеки">'.$options.'</select>'.btn('Запомнить и включить',true),'edition-form').'</details>':'';
    return '<section id="listen-here" class="box" aria-label="Прослушивание на сайте" data-bindings="'.h(j($bindings)).'" hidden>'.
        '<header><div><small>В браузере</small><h2></h2></div><button class="button" type="button" data-stop-inline>К очереди</button></header>'.
        '<div class="inline-audio"></div><p role="status"></p>'.
        '<div hidden>'.actionForm('track-add',hidden('intent','now').hidden('query',''),'edition-replay').'</div>'.
        '<button type="button" class="button" data-find-full hidden>Найти полную версию</button>'.$binding.'</section>';
}
function saveEdition(array $ch,string $edition,string $url,string $title): void {
    // libraryOrder has already resolved this URL and checked its availability.
    if (!preg_match('/^(?:ya:[0-9]{1,20}|sp:[a-zA-Z0-9]{22}|am:[0-9]{1,20})$/D',$edition) ||
        !audioTrack(['url'=>$url])) throw new UserError('Выберите воспроизводимую запись для этой ссылки.');
    $list=pref($ch,'song-editions');
    unset($list[$edition]);
    $list[$edition]=compact('url','title');
    setPref($ch,'song-editions',array_slice($list,-100,null,true));
}
