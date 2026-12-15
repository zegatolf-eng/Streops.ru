<?php
declare(strict_types=1);

// Discovery runs outside channel transactions. Never request provider data during a live poll.
function onlineSongs(string $topic,int $minutes): array {
    $query=gameRequest($topic)?songSearchText($topic):$topic;
    if ($query==='') {
        limit('audius:search',60,60);
        $rows=array_filter(array_map('audiusItem',audiusRequest('trending?limit=30')));
    } else {
        $rows=findStreams($query,artistNames($query));
    }
    $items=[];
    foreach ($rows as $item) {
        if ($minutes && $item['duration']>$minutes*60) continue;
        $url='audius:'.$item['id'];
        $items[$url]=['url'=>$url,'video_id'=>'au'.substr(hash('sha256',$url),0,10),
            'duration'=>$item['duration'],'title'=>$item['artist'].' — '.$item['song'],
            'artist'=>$item['artist'],'tags'=>$topic,'fetched'=>time()];
    }
    if ($query==='') cacheAudius($rows);
    return $items;
}
function mixOnline(string $mode): bool {
    return $mode==='audius';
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
            $found=onlineSongs($topic,songOptions($ch)['minutes']);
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
