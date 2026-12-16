<?php
declare(strict_types=1);

// A reverse link also carries evidence. A two-hop path contributes less
// than a direct link. Multiple seeds can independently support one artist.
function waveNeighbors(array $names,array $blocked=[]): array {
    static $graph,$labels;
    if (!isset($graph)) {
        $graph=$labels=[];
        foreach (artistDirectory() as $r) {
            $from=mixArtistKeys($r['name'])[0]??'';
            if ($from==='') continue;
            $labels[$from]=$r['name'];
            foreach ($r['related']??[] as $i=>$peer) {
                $to=mixArtistKeys($peer)[0]??'';
                if (!$to || $from===$to) continue;
                $labels[$to]??=$peer;
                $w=1/sqrt(1+$i);
                $graph[$from][$to]=max($graph[$from][$to]??0,$w);
                $graph[$to][$from]=max($graph[$to][$from]??0,.7*$w);
            }
        }
    }
    $seeds=waveKeys($names);
    $ban=array_fill_keys(waveKeys($blocked),true);
    $scores=[];
    foreach ($seeds as $key) {
        if (isset($ban[$key])) continue;
        foreach ($graph[$key]??[] as $peer=>$w) {
            if (isset($ban[$peer])) continue;
            $scores[$peer]=($scores[$peer]??0)+$w;
            foreach ($graph[$peer]??[] as $next=>$w2) {
                if (isset($ban[$next])) continue;
                $scores[$next]=($scores[$next]??0)+.22*$w*$w2;
            }
        }
    }
    arsort($scores);
    $out=[];
    foreach (array_diff_key($scores,array_flip($seeds)) as $id=>$weight) $out[]=$labels[$id];
    return array_slice($out,0,60);
}
function waveSeeds(array $profile,array $likes,array $events): array {
    $names=$profile['artists'];
    foreach (array_reverse($likes) as $t) $names[]=mixArtist($t['title']);
    $scores=[];
    foreach ($events as $e) {
        if ($e['failed']) continue;
        $name=mixArtist($e['title']);
        if (!$name) continue;
        $points=WAVE['actions'][$e['signal']]??0;
        $scores[$name]=($scores[$name]??0)+$points*waveDecay(time()-$e['at']);
    }
    arsort($scores);
    return array_values(array_unique(array_filter([...$names,...array_slice(array_keys(array_filter($scores,fn($n)=>$n>=2)),0,12)])));
}
// Search the least represented peers first. Repeated refreshes must not
// continually fetch the same first entry while untried peers remain.
function waveRotatePeers(array $peers,array $pool,array $resting): array {
    $counts=[];
    foreach ($pool['items']??[] as $track) foreach (mixCredits($track) as $id) $counts[$id]=($counts[$id]??0)+1;
    $list=mixAvailableTopics($peers,$resting);
    $priority=[];
    foreach ($list as $name) {
        $n=array_sum(array_intersect_key($counts,array_flip(mixArtistKeys($name))));
        $priority[$name]=[$n,$pool['times'][$name]??0];
    }
    usort($list,fn($a,$b)=>$priority[$a]<=>$priority[$b]);
    return $list;
}
function waveDiscoveryShare(array $settings,array $taste): float {
    $base=match($settings['mode']) {
        'favorites'=>0,'artist','taste'=>.15,'surprise'=>.9,'discover'=>.8,
        default=>$settings['discovery']/100
    };
    if ($base<=0 || $base>=1) return (float)$base;
    $bias=match($settings['focus']??'') {'artist'=>-.15,'similar'=>.15,default=>0};
    $bias+=max(-.1,min(.1,($taste['interest']['explore']??0)/100));
    return max(.05,min(.95,$base+$bias));
}

function waveGenre(string $label): string {
    $key=mixText($label);
    return match($key) {
        'поп','поп музыка','pop music'=>'pop',
        'рок','русский рок','alternative rock'=>'rock',
        'hip hop rap','хип хоп рэп','хип хоп','rap','рэп'=>'hip hop',
        'электроника','dance','танцевальная'=>'electronic',
        'инди','инди поп','indie pop'=>'indie',
        'метал'=>'metal','джаз'=>'jazz','классика'=>'classical',
        default=>$key
    };
}
function wavePreferredGenres(array $profile,array $likes,array $events,array $catalog): array {
    $points=[];
    foreach ($profile['genres'] as $genre) $points[$genre]=WAVE['actions']['artist'];
    foreach ($catalog as $row) {
        if ($row['checked']<time()-86400 || !in_array($row['artist'],$profile['artists'],true)) continue;
        $g=waveGenre($row['genre']);
        if ($g) $points[$g]=min(20,($points[$g]??0)+1);
    }
    foreach ($likes as $t) foreach ($t['genres']??[] as $g) $points[$g]=($points[$g]??0)+WAVE['actions']['favorite'];
    foreach ($events as $e) {
        if ($e['failed']) continue;
        foreach ($e['genres']??[] as $g) $points[$g]=($points[$g]??0)+waveDecay(time()-$e['at'])*(WAVE['actions'][$e['signal']]??0);
    }
    arsort($points);
    return array_slice(array_keys(array_filter($points,fn($v)=>$v>=3)),0,5);
}
