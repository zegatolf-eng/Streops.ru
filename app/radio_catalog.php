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
    return hash('sha256',j(['yt-wave-v28',artistTasteId($profile),$opts['minutes'],$opts['views']]));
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
    if ($mode==='youtube') foreach (pref($ch,'wave-liked') as $url=>$title)
        if (in_array($url,$missing,true) && str_starts_with($url,'yt:')) $items[$url]??=compact('title','url')+['video_id'=>substr($url,3)];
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
        if (($pool['failures']??0)>=3 && ($pool['attempt']??0)>time()) return;
        if (!$force && !$preferSimilar && ($pool['attempt']??0)>time()-45) return;
        $profile=mixProfile($ch);
        $wave=$profile['wave'];
        $catalog=pref($ch,'wave-releases')['songs']??[];
        $seed=$wave['seed']?(mixArtist($wave['seed'])?:$wave['seed']):'';
        [$liked]=waveSignals($ch);
        $events=pref($ch,'wave-events');
        $base=waveSeeds($profile,$liked,$events);
        $genres=wavePreferredGenres($profile,$liked,$events,$catalog);
        if ($seed) array_unshift($base,$seed);
        $profile['similar']=array_values(array_unique([...similarArtists($ch,$profile),...waveNeighbors($base,$wave['blocked'])]));
        $topics=mixTopics($profile,mixAffinity(mixHistory($ch),pref($ch,'song-favorites')));
        foreach ($genres as $g) if (isset(MIX_GENRES[$g]) && !in_array($g,$topics,true)) $topics[]=$g;
        if (!$topics) $topics=array_values(MIX_GENRES);
        if ($seed) array_unshift($topics,$seed);
        $hints=[];
        foreach ($catalog as $t) if ($t['release']>=time()-7776000 && $t['checked']>time()-86400) {
            $hints[$t['name'].' — '.$t['track']]=$t;
            if (count($hints)>=12) break;
        }
        if ($wave['mode']==='release' || $wave['fresh']>0) $topics=[...array_keys($hints),...$topics];
        else array_push($topics,...array_keys($hints));
        $relevant=[];
        $relatedKeys=waveKeys([...$base,...$profile['similar']]);
        foreach (waveCharts(time()) as $hit) {
            if (($base || $genres) && !in_array($hit['genre'],$genres,true) &&
                !array_intersect(mixArtistKeys($hit['name']),$relatedKeys)) continue;
            $relevant[$hit['name'].' — '.$hit['track']]=$hit;
            if (count($relevant)>=8) break;
        }
        $hints+=$relevant;
        if ($wave['mode']==='chart' || ($pool['round']??0)%5===4 && $wave['popular']>=0 && $wave['mode']==='personal') $topics=[...array_keys($relevant),...$topics];
        else array_push($topics,...array_keys($relevant));
        $resting=mixResting(pref($ch,'mix-recent'),time());
        foreach (waveKeys($wave['blocked']) as $key) $resting[$key]=true;
        $playing=row("SELECT title FROM tracks WHERE channel_id=? AND status='playing'",[$ch['id']]);
        if ($playing) foreach (mixCredits($playing) as $artist) $resting[$artist]=true;
        foreach (array_slice(pref($ch,'mix-recent'),-WAVE['gap']) as $recent)
            foreach ($recent[3]??[] as $artist) $resting[$artist]=true;
        $profile['similar']=waveRotatePeers($profile['similar'],$pool,$resting);
        $profile['artists']=mixAvailableTopics($profile['artists'],$resting);
        $topics=mixAvailableTopics($topics,$resting);
        if ($profile['style']!=='close' || !$topics) $topics[]='';
        if (mixOptions($ch)['waiting']) {
            usort($topics,fn($a,$b)=>($pool['times'][$a]??0)<=>($pool['times'][$b]??0));
            $pool['cursor']=0;
        }
        $variety=!in_array($wave['mode'],['favorites','release','chart'],true);
        if ($variety && $profile['similar'] && ($wave['mode']==='discover' || $wave['mode']==='surprise' ||
            ($force && $pool['items'] && $wave['discovery']>0) || $profile['style']==='explore' ||
            (($pool['round']??0)%2===1 && $wave['discovery']>=30))) {
            $topics=array_values(array_unique([...$profile['similar'],...$topics]));
            $peerFirst=true;
        }
        if ($preferSimilar && $profile['similar']) {
            $pool['cursor']=array_search($profile['similar'][0],$topics,true)?:0;
        }
        $topic=null;
        $offset=isset($peerFirst)?0:$pool['cursor'];
        for ($i=0;$i<count($topics);$i++) {
            $term=$topics[$offset++%count($topics)];
            if ($force || $preferSimilar || ($pool['times'][$term]??0)<time()-($term===''?21600:10800)) { $topic=$term; break; }
        }
        $pool['round']=($pool['round']??0)+1;
        if (!isset($peerFirst)) $pool['cursor']=$offset;
        if ($topic===null) return;
        $pool['attempt']=time();
        try {
            $minutes=songOptions($ch)['minutes'];
            $picks=pref($ch,'mix-ai-picks');
            $songs=($picks['taste']??'')===artistTasteId(mixProfile($ch))?($picks['songs']??[]):[];
            $hint=$hints[$topic]??null;
            $found=waveFind($hint['name']??$topic,$hint['track']??$songs[$topic]??'',$minutes,$catalog);
            $pool['times'][$topic]=time();
            // Rotate across at most two topics per refresh, each with one fallback for exact titles.
            if ($preferSimilar || ($force && !$pool['items']) || mixOptions($ch)['waiting'] ||
                ($variety && count(pref($ch,'wave-queue')['ids']??[])<WAVE['refill'])) {
                $extraTopics=array_unique([...$profile['similar'],...$profile['artists'],...$topics]);
                if (!$preferSimilar && !$pool['items'] && in_array($topic,$profile['similar'],true))
                    $extraTopics=array_unique([...$profile['artists'],...$extraTopics]);
                foreach ($extraTopics as $extra) {
                    if ($extra===$topic || array_intersect(mixArtistKeys($topic),mixArtistKeys($extra))) continue;
                    if (!$preferSimilar && $pool['items'] && isset($pool['times'][$extra])) continue;
                    try {
                        $chart=$picks['chart']??null;
                        $hint=$hints[$extra]??null;
                        $song=$chart && array_intersect(mixArtistKeys($chart['artist']),mixArtistKeys($extra))
                            ? $chart['song'] : ($hint['track']??$songs[$extra]??'');
                        $found+=waveFind($hint['name']??$extra,$song,$minutes,$catalog);
                        $pool['times'][$extra]=time();
                    } catch (UserError $e) {if (!$found) throw $e;}
                    break;
                }
            }
            $pool['times']=array_filter($pool['times'],fn($time)=>$time>time()-21600);
            $pool['items']=array_slice($found+array_filter($pool['items'],fn($t)=>$t['fetched']>time()-86400),0,WAVE['pool'],true);
            $pool['failures']=0;
            $pool['error']=$found?'':'Нет подходящих треков. Попробуйте другой жанр или исполнителя.';
        } catch(UserError $e) {
            $pool['error']=$e->getMessage();
            $pool['failures']=min(6,($pool['failures']??0)+1);
            $pool['attempt']=time()+min(3600,45*2**$pool['failures']);
        }
        if ($key===mixFingerprint($ch)) setPref($ch,'mix-'.$mode,$pool);
    } finally { fclose($lock); }
}
