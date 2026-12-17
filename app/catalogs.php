<?php
declare(strict_types=1);

function jamendoReady(): bool {return cfg('JAMENDO_CLIENT_ID')!=='';}
function catalogFetch(string $provider,array $params): array {
    $jam=$provider==='jamendo';
    if ($jam && !jamendoReady()) throw new UserError('Jamendo не подключён.');
    $url=$jam?'https://api.jamendo.com/v3.0/tracks/':'https://api.deezer.com/search/track';
    if ($jam) $params+=['client_id'=>cfg('JAMENDO_CLIENT_ID'),'format'=>'json','audioformat'=>'mp32'];
    $req=curl_init($url.'?'.http_build_query($params));
    curl_setopt_array($req,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>2,CURLOPT_TIMEOUT=>5,
        CURLOPT_MAXFILESIZE=>2097152,CURLOPT_USERAGENT=>'STREOPS/1.11 (+https://streops.ru)']);
    $raw=curl_exec($req);
    $data=is_string($raw)?json_decode($raw,true):null;
    $rows=$data[$jam?'results':'data']??null;
    if (curl_getinfo($req,CURLINFO_RESPONSE_CODE)!==200 || !is_array($rows) || isset($data['error']) ||
        ($jam && ($data['headers']['status']??'')!=='success')) throw new UserError($jam?'Jamendo не ответил.':'Deezer не ответил.');
    return $rows;
}
function catalogItem(string $source,array $r): ?array {
    $jam=$source==='jamendo';
    $id=(string)($r['id']??'');
    $artist=trim($jam?($r['artist_name']??''):($r['artist']['name']??''));
    $song=trim($jam?($r['name']??''):($r['title']??''));
    $duration=(int)($r['duration']??0);
    if (!preg_match('/^[0-9]{1,18}$/D',$id) || !$artist || !$song || nonSong($song) || $duration<1) return null;
    $art=$jam?($r['image']??''):($r['album']['cover_medium']??'');
    if (!preg_match('~^https://(?:[a-z0-9-]+\.)+(?:jamendo\.com|dzcdn\.net|deezer\.com)/~i',$art)) $art='/assets/music/note-d99c28a867.webp';
    $audio=$jam?($r['audio']??''):'';
    if ($jam && (!preg_match('~^https://(?:[a-z0-9-]+\.)+jamendo\.com/[^\s]+$~iD',$audio) ||
        preg_match('~[?&]client_id=~i',$audio) || !empty($r['is_preview']))) return null;
    $artist=mb_substr($artist,0,64);$song=mb_substr($song,0,92);
    return compact('id','artist','song','duration','art','audio');
}
function jamendoIndex(string $id,?array $item=null): ?array {
    $file=ROOT.'/var/jamendo-'.substr(hash('sha256',$id),0,1).'.json';
    $f=@fopen($file,'c+');
    if (!$f) return null;
    try {
        if (!flock($f,$item?LOCK_EX:LOCK_SH)) return null;
        $index=data(stream_get_contents($f));
        if (!$item) return $index[$id]??null;
        unset($index[$id]);
        $index[$id]=$item+['at'=>time()];
        rewind($f);ftruncate($f,0);fwrite($f,j(array_slice($index,-200,null,true)));
        return $index[$id];
    } finally {fclose($f);}
}
function jamendoTrack(string $id): array {
    if (!preg_match('/^[0-9]{1,18}$/D',$id) || !jamendoReady()) throw new UserError('Проверьте подключение Jamendo.');
    $item=jamendoIndex($id);
    if (($item['at']??0)>time()-600) return $item;
    $item=catalogItem('jamendo',catalogFetch('jamendo',['id'=>$id])[0]??[]);
    if (!$item || $item['id']!==$id) throw new UserError('Запись Jamendo недоступна.');
    jamendoIndex($id,$item);
    return $item;
}
function jamendoStream(array $ch,string $client=''): never {
    if (session_status()===PHP_SESSION_ACTIVE) session_write_close();
    $id=query('jamendo');
    if ($client!=='') {
        $state=musicOutput($ch);
        if ($state['mode']!=='obs'||$state['client']!==$client) {http_response_code(403);exit;}
    }
    if (!row("SELECT id FROM tracks WHERE channel_id=? AND url=? AND status IN ('playing','queued')",[$ch['id'],'jamendo:'.$id])) {http_response_code(404);exit;}
    header('Cache-Control: private, no-store');
    try {header('Location: '.jamendoTrack($id)['audio'],true,302);}
    catch (UserError) {http_response_code(503);}
    exit;
}
function additionalResults(array $ch,string $source,string $term,array $aliases): never {
    $html='';$count=0;$exact=[];$hint='';
    $target=recordingMeta(query('artist'),query('song')?:$term,(int)min(86400,(int)query('duration'))*1000);
    $key=hash('sha256',$source.'|'.mb_strtolower($term));
    $file=ROOT.'/var/search-'.$source.'-'.substr($key,0,1).'.json';
    $cache=is_file($file)?data(file_get_contents($file)):[];
    try {
        if (($cache[$key]['time']??0)>time()-300) $items=$cache[$key]['items'];
        else {
            limit('provider:'.$source,35,60);
            $items=[];
            foreach (catalogFetch($source,[($source==='jamendo'?'search':'q')=>$term,'limit'=>12]) as $row) {
                $item=catalogItem($source,$row);
                if (!$item || !matchesMusic($item['artist'].' '.$item['song'],$aliases)) continue;
                if ($source==='jamendo') jamendoIndex($item['id'],$item);
                unset($item['audio']);
                $items[]=$item;
            }
            $cache[$key]=['items'=>$items,'time'=>time()];
            file_put_contents($file,j(array_slice($cache,-16,null,true)),LOCK_EX);
        }
        foreach ($items as $t) {
            $native=$source!=='deezer';
            $url=$t['url']??($native?'jamendo:':'dz:').$t['id'];
            if ($native && sameRecording($target,$t['artist'],$t['song'],$t['duration'])) $exact[]=$url;
            $label=['deezer'=>'Deezer · Поиск полной записи','jamendo'=>'Jamendo'][$source];
            $html.=listeningRow($url,$t['song'],$t['artist'],$t['art']??coverSource($ch,['url'=>$url]),$label,$native,$t['duration']);
            $count++;
        }
    } catch (UserError $e) {$hint=$e->getMessage();}
    jsonOut(compact('count','html','exact','hint'));
}

// MusicBrainz only identifies recordings. Playback still requires a separate source.
function brainzRows(array $records): array {
    $items=[];
    foreach ($records as $row) {
        $id=$row['id']??'';
        if (!preg_match('/^[a-f0-9-]{36}$/D',$id)) continue;
        $artist='';
        foreach ($row['artist-credit']??[] as $credit) $artist.=($credit['name']??'').($credit['joinphrase']??'');
        $song=trim($row['title']??'');
        $key=mixText($artist.' '.$song);
        if (!$artist || !$song || isset($items[$key])) continue;
        $items[$key]=['id'=>$id,'artist'=>mb_substr($artist,0,80),'song'=>mb_substr($song,0,100),
            'seconds'=>(int)round(($row['length']??0)/1000)];
    }
    return array_values($items);
}
function artistPages(string $term): never {
    $id=query('artist-id');
    $offset=max(0,min(100000,(int)query('offset')));
    if ($id!=='' && !preg_match('/^[a-f0-9-]{36}$/D',$id)) jsonOut(['error'=>'Неверный код исполнителя.']);
    $endpoint=$id?'recording':'artist';
    $params=$id?['artist'=>$id,'offset'=>$offset,'limit'=>50]:['query'=>'artist:"'.addcslashes(artistNames($term)[0],'"\\').'"','limit'=>16];
    $path=$endpoint.'/?'.http_build_query($params+['fmt'=>'json']);
    $key=hash('sha256',$path.'|'.$term);
    $file=ROOT.'/var/artists13-'.$key[0].'.json';
    $cache=is_file($file)?data(file_get_contents($file)):[];
    $entry=$cache[$key]??[];
    if (($entry['time']??0)<time()-86400) {
        $gate=fopen(ROOT.'/var/mb.lock','c+');
        if (!$gate || !flock($gate,LOCK_EX|LOCK_NB)) jsonOut(['error'=>'Повторите поиск через секунду.']);
        $wait=1.1+min(microtime(true),(float)stream_get_contents($gate))-microtime(true);
        if ($wait>0) usleep((int)($wait*1000000));
        rewind($gate);
        ftruncate($gate,0);
        fwrite($gate,(string)microtime(true));
        fclose($gate);
        try {
            [$status,$body]=twitchHttp('https://musicbrainz.org/ws/2/'.$path,'GET',['User-Agent: STREOPS/1.13 (https://streops.ru)']);
        } catch(UserError) { $status=0; }
        if ($status===200 && isset($body[$endpoint.'s'])) {
            $items=[];
            if ($id) {
                foreach ($body['recordings'] as $row) {
                    $row['artist-credit']??=[['name'=>$term]];
                    $items[]=$row;
                }
                $items=brainzRows($items);
            } else foreach ($body['artists'] as $a) {
                $items[]=['id'=>$a['id'],'name'=>$a['name'],'info'=>$a['disambiguation']??$a['country']??''];
            }
            $entry=$cache[$key]=['items'=>$items,'time'=>time(),'more'=>$id && $offset+50<($body['recording-count']??0)];
            file_put_contents($file,j(array_slice($cache,-24,null,true)),LOCK_EX);
        } elseif (!$entry) jsonOut(['error'=>'Каталог исполнителей временно недоступен. Повторите поиск.']);
    }
    $html='';
    foreach ($entry['items'] as $item) {
        if ($id) $html.=listeningRow('mb:'.$item['id'],$item['song'],$item['artist'],'/assets/music/note-d99c28a867.webp','YouTube',false,$item['seconds']);
        else $html.='<article class="found-artist"><button class="button" type="button" data-artist-id="'.h($item['id']).'" data-name="'.h($item['name']).'">'.h($item['name']).'</button><small>'.h($item['info']).'</small><button type="button" class="button" data-taste="'.h($item['name']).'">В мои вкусы</button></article>';
    }
    if ($entry['more']) $html.='<button type="button" class="button" data-artist-id="'.h($id).'" data-offset="'.($offset+50).'" data-name="'.h($term).'">Ещё треки</button>';
    jsonOut(['html'=>$html]);
}
function ytId(string $value): string {
    if (preg_match('/^yt:([\w-]{11})$/D',$value,$m)) return $m[1];
    if (!preg_match('~^(?:https?://)?(?:(?:www|music|m)\.)?(youtube\.com|youtu\.be)/([^#]+)~i',$value,$m)) return '';
    $path=explode('?',$m[2],2);
    parse_str($path[1]??'',$args);
    $id=strtolower($m[1])==='youtu.be'?$path[0]:($path[0]==='watch'?($args['v']??''):preg_replace('~^(?:embed|shorts|live)/~','',$path[0]));
    return is_string($id) && preg_match('/^[a-zA-Z0-9_-]{11}$/D',$id)?$id:'';
}
function ytApi(string $method,array $params): array {
    $token=trim(cfg('YOUTUBE_API_KEY')?:cfg('YOUTUBE_DATA_API_KEY'));
    if (!$token) throw new UserError('Для проверки треков нужен ключ YouTube Data API.');
    try {
        [$status,$body]=twitchHttp('https://www.googleapis.com/youtube/v3/'.$method.'?'.http_build_query($params),'GET',['X-Goog-Api-Key: '.$token]);
    } catch(UserError) {throw new UserError('YouTube временно недоступен.');}
    if ($status!==200) throw new UserError('Проверьте ключ и квоту YouTube Data API v3.');
    return $body['items']??[];
}
function ytRows(array $rows): array {
    $items=[];
    foreach ($rows as $row) {
        $id=$row['id']??'';
        $s=$row['snippet']??[];
        $title=$s['title']??'';
        if (!preg_match('/^[a-zA-Z0-9_-]{11}$/D',$id) || !$title || nonSong($title) ||
            ($s['categoryId']??'')!=='10' || empty($row['status']['embeddable']) ||
            ($row['status']['privacyStatus']??'')==='private' ||
            !preg_match('/^PT(?:(\d+)H)?(?:(\d+)M)?(?:(\d+)S)?$/D',$row['contentDetails']['duration']??'',$m)) continue;
        $seconds=3600*(int)($m[1]??0)+60*(int)($m[2]??0)+(int)($m[3]??0);
        if (!waveRegion($row) || !ytStudioRecording($row,$seconds)) continue;
        $channel=$s['channelTitle']??'';
        $meta=waveVideoMeta($row,$seconds);
        $remix=$meta['quality']>=85 && preg_match('~official remix|официальный ремикс~iu',$title);
        if (alternateRecording($remix?preg_replace('/remix|ремикс/iu','',$title):$title,$channel,$s['description']??'')) continue;
        $meta['remix']=(bool)$remix;
        $source=str_ends_with($channel,' - Topic')?3:(preg_match('/VEVO$/i',$channel)?2:(preg_match('/official (?:audio|video|music video)|официальный клип/iu',$title)?1:0));
        $artist=preg_replace('/ - Topic$/','',$s['channelTitle']??'');
        $url='yt:'.$id;
        $items[$url]=$meta+['url'=>$url,'video_id'=>$id,'duration'=>$seconds,'artist'=>$artist,
            'title'=>mb_substr(preg_match('/\s[—–-]\s/u',$title)||!$artist?$title:$artist.' — '.$title,0,160),
            'tags'=>'','originalScore'=>$source,'fetched'=>time()];
    }
    return $items;
}
function ytVideoParams(): array {
    return ['part'=>'snippet,contentDetails,status,player,liveStreamingDetails','maxWidth'=>640,'maxHeight'=>640];
}
// Keep short-lived verdicts separately from search rankings, including for
// tracks saved before the studio filter was introduced.
function waveStored(string $id): array {
    $out=[];
    if (defined('ROOT') && preg_match('/^[a-zA-Z0-9_-]{11}$/D',$id)) ytVerdict($id,null,[],$out);
    return $out;
}
function ytVerdict(string $id,?bool $save=null,array $metadata=[],?array &$out=null): ?bool {
    static $buckets=[];
    $key=substr(hash('sha256',$id),0,2);
    $id=strtoupper(cfg('MUSIC_REGION','RU')).':'.$id;
    $path=ROOT.'/var/studio28-'.$key.'.json';
    if (!isset($buckets[$key])) $buckets[$key]=is_file($path)?data(file_get_contents($path)):[];
    if ($save!==null) {
        $file=fopen($path,'c+');
        if (!$file || !flock($file,LOCK_EX)) throw new UserError('Не удалось сохранить результат проверки.');
        try {
            $rows=data(stream_get_contents($file));
            unset($rows[$id]);
            $rows[$id]=[$save,time(),$metadata];
            $buckets[$key]=array_slice($rows,-512,null,true);
            rewind($file);ftruncate($file,0);fwrite($file,j($buckets[$key]));
        } finally { fclose($file); }
    }
    $record=$buckets[$key][$id]??null;
    if (!$record || $record[1]<time()-604800) return null;
    $out=$record[2]??[];
    return $record[0];
}
function ytReviewSaved(array $ch): void {
    $pending=[];
    foreach (sql("SELECT DISTINCT video_id FROM tracks WHERE channel_id=? AND status='queued' AND video_id IS NOT NULL AND url LIKE 'yt:%' LIMIT 100",[$ch['id']]) as $row)
        $pending[]=$row['video_id'];
    foreach (pref($ch,'song-favorites') as $url) if (str_starts_with($url,'yt:')) $pending[]=substr($url,3);
    $missing=[];$blocked=[];
    foreach (array_unique($pending) as $id) {
        if (!preg_match('/^[a-zA-Z0-9_-]{11}$/D',$id)) continue;
        $ok=ytVerdict($id);
        if ($ok===null) $missing[]=$id;
        elseif (!$ok) $blocked[]=$id;
    }
    foreach (array_chunk($missing,50) as $ids) {
        try { $items=ytRows(ytApi('videos',ytVideoParams()+['id'=>implode(',',$ids)])); }
        catch (UserError) { break; }
        foreach ($ids as $id) if (!ytVerdict($id,isset($items['yt:'.$id]),$items['yt:'.$id]??[])) $blocked[]=$id;
    }
    if ($blocked) {
        $marks=implode(',',array_fill(0,count($blocked),'?'));
        sql("UPDATE tracks SET video_id=NULL WHERE channel_id=? AND status='queued' AND video_id IN ($marks)",[$ch['id'],...$blocked]);
    }
}
function ytSongs(string $term,int $minutes=0): array {
    if (preg_match('~^(?:https?://)?(?:[a-z]+\.)?youtube\.com/shorts/~i',trim($term)))
        throw new UserError('YouTube Shorts не принимаются. Выберите полную студийную запись.');
    $id=ytId($term);
    if (!$id && preg_match('~^(?:https?://|www\.)~i',$term)) $term=externalSongTitle($term);
    if (!$id && mb_strlen($term)>200) throw new UserError('Сократите запрос.');
    $key=hash('sha256',cfg('MUSIC_REGION','RU').'|'.($id?'id:'.$id:'q:'.mb_strtolower($term)));
    $file=ROOT.'/var/yt28-'.$key[0].'.json';
    $cache=is_file($file)?data(file_get_contents($file)):[];
    if (($cache[$key]['time']??0)<time()-86400) {
        $params=ytVideoParams();
        if ($id) $params['id']=$id;
        elseif ($term==='') $params+=['chart'=>'mostPopular','videoCategoryId'=>'10','maxResults'=>30];
        else {
            limit('yt-search',20,60);
            $found=ytApi('search',['part'=>'snippet','type'=>'video','q'=>gameRequest($term)?songSearchText($term):$term,
                'videoCategoryId'=>'10','videoEmbeddable'=>'true','videoSyndicated'=>'true','maxResults'=>15]);
            $params['id']=implode(',',array_column(array_column($found,'id'),'videoId'));
        }
        $items=($params['id']??null)===''?[]:ytRows(ytApi('videos',$params));
        foreach ($items as $track) ytVerdict($track['video_id'],true,$track);
        $cache[$key]=['time'=>time(),'items'=>$items];
        file_put_contents($file,j(array_slice($cache,-24,null,true)),LOCK_EX);
    }
    return array_filter($cache[$key]['items'],fn($row)=>
        (!$minutes || $row['duration']<=$minutes*60) && ytVerdict($row['video_id'])===true);
}
function ytOrder(string $term,int $minutes=0): array {
    $term=trim($term);
    if ($term==='') throw new UserError('Введите название трека.');
    $id=ytId($term);
    $items=ytSongs($term,$minutes);
    if (!$id && !preg_match('~://~',$term) && ($artist=mixArtist($term))) {
        $parts=preg_split('/\s+[—–-]\s+/u',$term,2);
        $items=waveResolve($items,$artist,$parts[1]);
    }
    if (!$items) throw new UserError('Не найдена подходящая студийная версия. Выберите полную песню без Shorts и концертных записей.');
    // Preserve search relevance. Prefer official uploads only among close matches.
    $item=reset($items);
    if (!$id) {
        $words=array_unique(array_filter(explode(' ',mixText($term))));
        $best=-INF;
        foreach (array_values($items) as $index=>$candidate) {
            $text=' '.mixText($candidate['artist'].' '.$candidate['title']).' ';
            $matched=count(array_filter($words,fn($word)=>str_contains($text,' '.$word.' ')));
            $score=5*$matched+(($candidate['quality']??30)/25)-0.7*$index;
            if ($score>$best) { $item=$candidate; $best=$score; }
        }
    }
    return [$item['url'],$item['video_id'],$item['title']];
}
