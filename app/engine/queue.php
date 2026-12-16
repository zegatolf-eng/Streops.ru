<?php
declare(strict_types=1);
function waveHistoryRules(array $recent,array $likes,array $s,int $now): array {
    $ban=[];$window=[];
    foreach (array_reverse($recent) as $i=>$event) {
        $id=$event[1];
        $hours=isset($likes[$id])?$s['favoriteHours']:(!empty($event[6])?max(WAVE['new'],$s['hours']??24):max(WAVE['hours'],$s['hours']??24));
        if ($i<WAVE['recent'] || $event[2]>$now-3600*$hours) $ban[$id]=true;
        if ($i<19) $window[]=['credits'=>$event[3]??[],'album'=>$event[5]??''];
    }
    return [$ban,$window];
}
function waveDiverse(array $pool,array $window,array $s,array $taste,array $prior=[],int $limit=15): array {
    $result=[];$counts=[];
    $shares=WAVE['sources'];
    $d=waveDiscoveryShare($s,$taste);
    $previous=$taste['recentOpenings']??[];
    $openings=count(array_filter($previous));
    foreach (['similar','explore','like'] as $k) $shares[$k]*=.3+2*$d;
    foreach (['favorite','artist'] as $k) $shares[$k]*=1.5-$d;
    foreach (['chart','release','explore'] as $k) $shares[$k]*=max(.2,min(2,1+($taste['interest'][$k]??0)/20));
    if ($s['mode']==='surprise') $shares['explore']*=4;
    $sum=array_sum($shares);
    while ($pool && count($result)<$limit) {
        $best=-INF;$choice=null;$alternative=null;$bestPeer=-INF;
        $due=$openings<floor((count($previous)+count($result)+1)*$d+.5);
        $freq=[];$albums=[];$cool=[];
        foreach (array_slice($window,0,19) as $n=>$prev) {
            foreach ($prev['credits'] as $key) {
                if ($n<WAVE['gap']) $cool[$key]=true;
                $freq[$key]=($freq[$key]??0)+1;
            }
            if (!empty($prev['album'])) $albums[$prev['album']]=($albums[$prev['album']]??0)+1;
        }
        $retained=$prior[count($result)]??'';
        foreach ($pool as $id=>$t) {
            $artists=$t['credits'];
            $frequency=max([0,...array_values(array_intersect_key($freq,array_flip($artists)))]);
            $album=$albums[$t['album']??'']??0;
            if (array_intersect_key($cool,array_flip($artists)) || $frequency>=WAVE['artistCap'] || $album>=WAVE['albumCap']) continue;
            $src=$t['source'];
            $similarity=0;
            foreach (array_slice($result,-4) as $other) $similarity=max($similarity,waveSimilarity($t,$other));
            $score=(1-WAVE['diversity'])*$t['score']-100*WAVE['diversity']*$similarity-5*$frequency-3*$album;
            $score+=5*max(-2,min(2,($shares[$src]/$sum)*(1+count($result))-($counts[$src]??0)));
            if ($t['score']<WAVE['minimum']) $score-=8;
            if ($retained===$id) $score+=WAVE['retain'];
            $score-=WAVE['repeatArtist']*$frequency;
            if ($due && !empty($t['opening']) && !$frequency && $t['score']>=WAVE['peerFloor'] && $score>$bestPeer) {
                $alternative=$id;$bestPeer=$score;
            }
            if ($score>$best) {$best=$score;$choice=$id;}
        }
        if ($alternative!==null) $choice=$alternative;
        if ($choice===null) break;
        if (!empty($pool[$choice]['opening'])) $openings++;
        $t=$pool[$choice];unset($pool[$choice]);
        $counts[$t['source']]=($counts[$t['source']]??0)+1;
        $result[$choice]=$t;array_unshift($window,$t);
    }
    return $result;
}
function wavePool(array $ch,?array &$context=null): array {
    $p=mixProfile($ch);$s=($p['wave']??[])+WAVE_DEFAULT;
    $s['hours']=$p['hours'];
    $history=mixHistory($ch);$now=time();
    [$positive,$negative]=waveSignals($ch);
    $events=pref($ch,'wave-events');
    $catalog=pref($ch,'wave-releases')['songs']??[];
    $taste=waveTaste($p,$events,$positive,$negative,$now,waveContext($ch));
    foreach (wavePreferredGenres($p,$positive,$events,$catalog) as $g) $taste['genres'][$g]??=6;
    $past=array_slice(array_filter($events,fn($event)=>$event['auto'] && !$event['failed'] && isset($event['newArtist'])),-10);
    $taste['recentOpenings']=array_column($past,'newArtist');
    $likes=[];$negativeArtists=[];
    foreach ($positive as $t) $likes[waveCanonical($t['title'])]=true;
    $recent=pref($ch,'mix-recent');
    $seen=[];$old=[];
    $byUrl=array_column(array_reverse($history),'title','url');
    $recentUrls=array_fill_keys(array_column($recent,0),true);
    foreach ($recent as &$entry) if (isset($byUrl[$entry[0]])) $entry[1]=waveCanonical($byUrl[$entry[0]]);
    unset($entry);
    foreach ($history as $row) {
        if (($row['listened']??null)===-1) continue;
        $id=waveCanonical($row['title']);$seen[$id]=true;
        if (!isset($events['t'.$row['id']]) && !isset($recentUrls[$row['url']]))
            $old[]=[$row['url'],$id,strtotime($row['created']),mixCredits($row)];
    }
    [$ban,$window]=waveHistoryRules([...array_reverse($old),...$recent],$likes,$s,$now);
    $rules=pref($ch,'wave-feedback');
    $urls=array_fill_keys(pref($ch,'mix-hidden'),true);
    foreach ($urls as $url=>$_) if (isset($byUrl[$url])) $ban[waveCanonical($byUrl[$url])]=true;
    foreach (pref($ch,'wave-rejected') as $url=>$at) if ($at>$now-86400) $urls[$url]=true;
    foreach ($rules as $key=>$entry) {
        if ($entry['kind']==='wrong') $urls[$entry['url']]=true;
        if ($entry['kind']==='hide' || ($entry['kind']==='tired' && $entry['at']>$now-30*86400)) $ban[$key]=true;
        if ($entry['kind']==='less') $taste['tracks'][$key]=($taste['tracks'][$key]??0)-15;
    }
    foreach ($negative as $url=>$row) {
        $urls[$url]=true;$ban[waveCanonical($row['title'])]=true;
        array_push($negativeArtists,...mixCredits($row));
    }
    foreach (sql("SELECT url,title,status FROM tracks WHERE channel_id=? AND status IN ('playing','queued') ORDER BY position",[$ch['id']]) as $row) {
        $urls[$row['url']]=true;$ban[waveCanonical($row['title'])]=true;
        if ($row['status']==='playing') array_unshift($window,['credits'=>mixCredits($row)]);
    }
    $stars=waveKeys($p['artists']);
    $seeds=waveSeeds($p,$positive,$events);
    $familiar=waveKeys($seeds);
    foreach ($events as $event) if (!$event['failed']) array_push($familiar,...$event['artists']);
    $familiar=array_unique($familiar);
    $peers=waveKeys([...waveNeighbors($seeds,$s['blocked']),...similarArtists($ch,$p)]);
    $charts=waveCharts($now);$settings=$s;
    $cold=!$stars && !$likes && !$p['genres'] && !$events;
    $anchors=array_slice(array_values($positive),-30);
    $seed=mixArtist($s['seed'])?:$s['seed'];
    $radio=$seed?waveKeys([$seed,...waveNeighbors([$seed])]):[];
    if ($s['mode']==='track') $anchors=[['title'=>$s['seed']]];
    $saved=pref($ch,'mix-ai-picks');
    $ai=($saved['taste']??'')===artistTasteId($p) && ($saved['created']??0)>$now-86400 ? ($saved['rank']??[]) : [];
    $context=compact('taste','settings','now','likes','negativeArtists','seen','urls','ban','window','stars','peers','familiar','charts','anchors','radio','cold','ai');
    $pool=[];
    foreach (mixCandidates($ch,$history,array_keys($positive)) as $item) {
        $item+=waveStored(substr($item['url'],3));
        $candidate=waveRank(waveEnrich($item,$catalog),$context);
        if (!$candidate) continue;
        $id=$candidate['key'];
        if (!isset($pool[$id]) || ($pool[$id]['quality']??0)<($candidate['quality']??0)) $pool[$id]=$candidate;
    }
    return $pool;
}
// Cron only stages future picks. Never change the active song here.
function wavePrepare(array $ch): void {
    $q=pref($ch,'wave-queue');
    if (count($q['ids']??[])>=WAVE['refill']) return;
    $start=microtime(true);
    $pool=wavePool($ch,$ctx);
    $ids=array_keys(waveDiverse($pool,$ctx['window'],$ctx['settings'],$ctx['taste'],$q['ids']??[],WAVE['size']));
    setPref($ch,'wave-queue',['ids'=>$ids,'at'=>time(),'ms'=>round(1000*(microtime(true)-$start)),'pool'=>count($pool)]);
}
// Persist the future portion only. The caller holds the channel row lock.
function waveTake(array $ch): ?array {
    $start=microtime(true);
    $pool=wavePool($ch,$ctx);
    $q=pref($ch,'wave-queue');
    $prior=array_values(array_intersect($q['ids']??[],array_keys($pool)));
    if (count($prior)<WAVE['refill']) {
        $prior=array_keys(waveDiverse($pool,$ctx['window'],$ctx['settings'],$ctx['taste'],$prior,WAVE['size']));
    } else {
        // Keep the prepared order unless a new order or reaction disqualified the head.
        $head=$prior[0];
        if (!waveDiverse([$head=>$pool[$head]],$ctx['window'],$ctx['settings'],$ctx['taste'],[],1))
            $prior=array_keys(waveDiverse($pool,$ctx['window'],$ctx['settings'],$ctx['taste'],$prior,WAVE['size']));
    }
    $key=array_shift($prior);
    setPref($ch,'wave-queue',['ids'=>array_values($prior),'at'=>time(),'ms'=>round(1000*(microtime(true)-$start)),'pool'=>count($pool)]);
    return $pool[$key]??null;
}
