<?php
declare(strict_types=1);

// Discovery runs outside channel transactions. Never request provider data during a live poll.
function mixYoutube(string $topic,array $limits): array {
    $key=cfg('YOUTUBE_API_KEY');
    $params=['part'=>'snippet,status,contentDetails,statistics','key'=>$key];
    if ($topic==='') {
        $params+=['chart'=>'mostPopular','videoCategoryId'=>10,'maxResults'=>40];
    } else {
        [$status,$search]=songLookup('https://www.googleapis.com/youtube/v3/search',[
            'part'=>'snippet','type'=>'video','videoEmbeddable'=>'true','videoSyndicated'=>'true',
            'q'=>songSearchText($topic),'maxResults'=>24,'safeSearch'=>'strict','key'=>$key,
        ]);
        if ($status!==200) throw new UserError('Поиск YouTube недоступен. Проверьте ключ и квоту.');
        $ids=array_column(array_column($search['items']??[],'id'),'videoId');
        if (!$ids) return [];
        $params['id']=implode(',',$ids);
    }
    [$status,$body]=songLookup('https://www.googleapis.com/youtube/v3/videos',$params);
    if ($status!==200) throw new UserError('YouTube не вернул список треков. Проверьте ключ и квоту.');
    $items=[];
    foreach ($body['items']??[] as $v) {
        $id=$v['id']??'';
        if (!preg_match('/^[a-zA-Z0-9_-]{11}$/D',$id) || !youtubeMusicEligible($v,$limits)) continue;
        $meta=$v['snippet']??[];
        if (musicScore($meta,$topic)<=0) continue;
        $artist=preg_replace('/ - Topic$/i','',$meta['channelTitle']??'');
        $title=mb_substr($meta['title'],0,160);
        if (!$title) continue;
        $url='https://www.youtube.com/watch?v='.$id;
        $items[$url]=['url'=>$url,'title'=>$title,'video_id'=>$id,'artist'=>mixArtist($title)?:$artist,
            'tags'=>mb_substr(implode(' ',array_slice($meta['tags']??[],0,8)),0,140).' '.$topic,
            'chart'=>$topic==='','fetched'=>time()];
    }
    return $items;
}
function mixSoundcloud(string $topic,array $limits): array {
    $params=['q'=>$topic===''?'popular music':(gameRequest($topic)?songSearchText($topic):$topic),
        'limit'=>32,'access'=>'playable','linked_partitioning'=>'true','duration[to]'=>$limits['minutes']*60000];
    try {
        for ($i=0;$i<2;$i++) {
            [$code,$data]=twitchHttp('https://api.soundcloud.com/tracks?'.http_build_query($params),'GET',[
                'Authorization: OAuth '.soundToken($i===1),'Accept: application/json']);
            if ($code!==401) break;
        }
    } catch (UserError) {throw new UserError('Не удалось подключиться к SoundCloud. Проверьте ключи.');}
    if ($code!==200) throw new UserError('SoundCloud не вернул список треков.');
    $items=[];
    foreach ($data['collection']??$data as $item) {
        if (($item['access']??'')!=='playable' || ($item['embeddable_by']??'all')!=='all' ||
            empty($item['duration']) || $item['duration']>$limits['minutes']*60000 || musicScore($item,$topic)<=0) continue;
        try { $url=soundUrl($item['permalink_url']??''); } catch (UserError) {continue;}
        $artist=$item['user']['username']??'';
        $items[$url]=['url'=>$url,'video_id'=>'sc'.substr(hash('sha256',$url),0,10),
            'title'=>mb_substr(trim($artist.' — '.$item['title']),0,160),'artist'=>mb_substr($artist,0,80),
            'tags'=>mb_substr($item['genre']??'',0,80).' '.$topic,'fetched'=>time()];
    }
    return $items;
}
function mixOnline(string $mode): bool {
    return match ($mode) {'youtube'=>cfg('YOUTUBE_API_KEY')!=='','soundcloud'=>soundReady(),default=>false};
}
function mixFingerprint(array $ch): string {
    $opts=songOptions($ch);
    $profile=mixProfile($ch);
    return hash('sha256',j([$profile['artists'],$profile['genres'],$opts['minutes'],$opts['views']]));
}
function mixCandidates(array $ch,array $history,array $favorites): array {
    $mode=sourceMode($ch);
    $items=[];
    if ($mode==='library') {
        foreach (pref($ch,'library') as $id=>$title) {
            if (!is_file(libraryPath($ch,$id))) continue;
            $url='library:'.$id;
            $items[$url]=['url'=>$url,'video_id'=>$id,'title'=>$title];
        }
        return $items;
    }
    $pool=pref($ch,'mix-'.$mode);
    if (($pool['key']??'')===mixFingerprint($ch)) {
        foreach ($pool['items']??[] as $item) {
            if ($item['fetched']>time()-86400) $items[$item['url']]=$item;
        }
    }
    // Only saved tracks, not arbitrary historical viewer requests, can bypass new discovery.
    foreach ($history as $row) {
        if (in_array($row['url'],$favorites,true) && mixSource($row['url'])===$mode) $items[$row['url']]??=$row;
    }
    $missing=array_values(array_filter($favorites,fn($url)=>mixSource($url)===$mode && !isset($items[$url])));
    if ($missing) {
        $marks=implode(',',array_fill(0,count($missing),'?'));
        foreach (sql("SELECT url,title,video_id FROM tracks WHERE channel_id=? AND url IN ($marks) AND video_id IS NOT NULL ORDER BY id DESC",[$ch['id'],...$missing]) as $row) {
            $items[$row['url']]??=$row;
        }
    }
    return $items;
}
function mixFetch(array $ch,bool $preferSimilar=false): void {
    $mode=sourceMode($ch);
    if (!mixOnline($mode)) return;
    // One request batch per channel at a time, independent of active browser tabs.
    $lock=fopen(ROOT.'/var/radio-'.(int)$ch['id'].'.lock','c');
    if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) return;
    try {
        $key=mixFingerprint($ch);
        $pool=pref($ch,'mix-'.$mode);
        if (($pool['key']??'')!==$key) $pool=['key'=>$key,'items'=>[],'cursor'=>0,'times'=>[]];
        if (($pool['attempt']??0)>time()-45) return;
        $profile=mixProfile($ch);
        $profile['similar']=similarArtists($ch,$profile);
        $topics=mixTopics($profile,mixAffinity(mixHistory($ch),pref($ch,'song-favorites')));
        if ($profile['style']!=='close' || !$topics) array_splice($topics,min(1,count($topics)),0,['']);
        if ($preferSimilar && $profile['similar']) {
            $pool['cursor']=array_search($profile['similar'][0],$topics,true)?:0;
        }
        $topic=null;
        for ($i=0;$i<count($topics);$i++) {
            $term=$topics[$pool['cursor']++%count($topics)];
            if (($pool['times'][$term]??0)<time()-($term===''?21600:10800)) { $topic=$term; break; }
        }
        if ($topic===null) return;
        $pool['attempt']=time();
        try {
            $found=$mode==='youtube'?mixYoutube($topic,songOptions($ch)):mixSoundcloud($topic,songOptions($ch));
            $pool['times'][$topic]=time();
            $pool['times']=array_filter($pool['times'],fn($time)=>$time>time()-21600);
            $pool['items']=array_slice($found+array_filter($pool['items'],fn($t)=>$t['fetched']>time()-86400),0,140,true);
            $pool['error']=$found?'':'Нет подходящих треков. Попробуйте другой жанр или исполнителя.';
        } catch(UserError $e) {
            $pool['error']=$e->getMessage();
            $pool['attempt']=time()+255;
        }
        setPref($ch,'mix-'.$mode,$pool);
    } finally { fclose($lock); }
}
