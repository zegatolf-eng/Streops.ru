<?php
declare(strict_types=1);

// Discovery runs outside channel transactions. Never request provider data during a live poll.
function onlineSongs(string $topic,int $minutes): array {
    $items=ytSongs($topic,$minutes);
    foreach ($items as &$item) $item['tags']=$topic;
    return $items;
}
function mixOnline(string $mode): bool {
    return $mode==='youtube';
}
function mixFingerprint(array $ch): string {
    $opts=songOptions($ch);
    $profile=mixProfile($ch);
    return hash('sha256',j(['yt-studio-v24',artistTasteId($profile),$opts['minutes'],$opts['views']]));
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
    if ($mode==='youtube') $items=array_filter($items,fn($item)=>ytVerdict(substr($item['url'],3))===true);
    return $items;
}
function mixFetch(array $ch,bool $preferSimilar=false,bool $force=false): void {
    $mode=sourceMode($ch);
    if (!mixOnline($mode)) return;
    // One request batch per channel at a time, independent of active browser tabs.
    $lock=fopen(ROOT.'/var/radio-'.(int)$ch['id'].'.lock','c');
    if (!$lock || !flock($lock,($force || $preferSimilar)?LOCK_EX:(LOCK_EX|LOCK_NB))) return;
    try {
        $key=mixFingerprint($ch);
        $pool=pref($ch,'mix-'.$mode);
        if (($pool['key']??'')!==$key) $pool=['key'=>$key,'items'=>[],'cursor'=>0,'times'=>[]];
        if (!$force && !$preferSimilar && ($pool['attempt']??0)>time()-45) return;
        $profile=mixProfile($ch);
        $profile['similar']=similarArtists($ch,$profile);
        $topics=mixTopics($profile,mixAffinity(mixHistory($ch),pref($ch,'song-favorites')));
        $resting=mixResting(pref($ch,'mix-recent'),time());
        $playing=row("SELECT title FROM tracks WHERE channel_id=? AND status='playing'",[$ch['id']]);
        if ($playing) foreach (mixCredits($playing) as $artist) $resting[$artist]=true;
        $profile['similar']=mixAvailableTopics($profile['similar'],$resting);
        $profile['artists']=mixAvailableTopics($profile['artists'],$resting);
        $topics=mixAvailableTopics($topics,$resting);
        if ($profile['style']!=='close' || !$topics) $topics[]='';
        if (mixOptions($ch)['waiting']) {
            usort($topics,fn($a,$b)=>($pool['times'][$a]??0)<=>($pool['times'][$b]??0));
            $pool['cursor']=0;
        }
        if ($force && $profile['similar'] && !$pool['items'] && $profile['style']==='explore') $preferSimilar=true;
        if ($preferSimilar && $profile['similar']) {
            $pool['cursor']=array_search($profile['similar'][0],$topics,true)?:0;
        }
        $topic=null;
        for ($i=0;$i<count($topics);$i++) {
            $term=$topics[$pool['cursor']++%count($topics)];
            if ($force || $preferSimilar || ($pool['times'][$term]??0)<time()-($term===''?21600:10800)) { $topic=$term; break; }
        }
        if ($topic===null) return;
        $pool['attempt']=time();
        try {
            $minutes=songOptions($ch)['minutes'];
            $picks=pref($ch,'mix-ai-picks');
            $songs=($picks['taste']??'')===artistTasteId(mixProfile($ch))?($picks['songs']??[]):[];
            $query=isset($songs[$topic])?$topic.' '.$songs[$topic]:$topic;
            $found=onlineSongs($query,$minutes);
            $pool['times'][$topic]=time();
            // Rotate discovery across artists. Fetch at most one additional search per refresh.
            if ($preferSimilar || ($force && !$pool['items']) || mixOptions($ch)['waiting']) {
                $extraTopics=array_unique([...$profile['similar'],...$profile['artists'],...$topics]);
                if (!$preferSimilar && in_array($topic,$profile['similar'],true))
                    $extraTopics=array_unique([...$profile['artists'],...$extraTopics]);
                foreach ($extraTopics as $extra) {
                    if ($extra===$topic || array_intersect(mixArtistKeys($topic),mixArtistKeys($extra))) continue;
                    if (!$preferSimilar && $pool['items'] && isset($pool['times'][$extra])) continue;
                    try {
                        $chart=$picks['chart']??null;
                        $query=$chart && array_intersect(mixArtistKeys($chart['artist']),mixArtistKeys($extra))
                            ? $extra.' '.$chart['song'] : (isset($songs[$extra])?$extra.' '.$songs[$extra]:$extra);
                        $found+=onlineSongs($query,$minutes);
                        $pool['times'][$extra]=time();
                    } catch (UserError $e) {if (!$found) throw $e;}
                    break;
                }
            }
            $pool['times']=array_filter($pool['times'],fn($time)=>$time>time()-21600);
            $pool['items']=array_slice($found+array_filter($pool['items'],fn($t)=>$t['fetched']>time()-86400),0,140,true);
            $pool['error']=$found?'':'Нет подходящих треков. Попробуйте другой жанр или исполнителя.';
        } catch(UserError $e) {
            $pool['error']=$e->getMessage();
            $pool['attempt']=time()+255;
        }
        if ($key===mixFingerprint($ch)) setPref($ch,'mix-'.$mode,$pool);
    } finally { fclose($lock); }
}
