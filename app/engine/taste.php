<?php
declare(strict_types=1);
function waveContext(array $ch): string {
    $zone=$ch['timezone']??'UTC';
    try { $hour=(int)(new DateTimeImmutable('now',new DateTimeZone($zone)))->format('G'); }
    catch (Throwable) { $hour=(int)gmdate('G'); }
    return match(true){$hour<6=>'night',$hour<12=>'morning',$hour<18=>'day',default=>'evening'};
}
function waveSignal(int $seconds,int $duration,bool $skip,bool $failure=false): string {
    if ($failure || $seconds<=0) return 'none';
    $ratio=$duration?$seconds/$duration:0;
    if ($skip) return match(true){$ratio>=.5=>'late',$seconds<10=>'early',$seconds<=30=>'skip',default=>'late'};
    return match(true){$ratio>.9=>'complete',$ratio>.75=>'most',$ratio>.5=>'half',default=>'none'};
}
function waveKeys(array $names): array {
    $result=[];
    foreach ($names as $name) foreach (mixArtistKeys((string)$name) as $id) $result[$id]=true;
    return array_keys($result);
}
function waveMeta(array $ch,array $track): array {
    $item=pref($ch,'mix-youtube')['items'][$track['url']]??[];
    if (!$item && str_starts_with($track['url'],'yt:')) $item=waveStored(substr($track['url'],3));
    $item=waveEnrich($item+$track,pref($ch,'wave-releases')['songs']??[]);
    $item['chart']=isset(waveCharts(time())[waveCanonical($item['title'])]);
    return $item;
}
// Called under the same channel row lock as the transition out of playing.
function waveRecord(array $ch,array $track,bool $skip,bool $failed): void {
    $events=pref($ch,'wave-events');
    $key='t'.$track['id'];
    if (isset($events[$key])) return;
    $item=waveMeta($ch,$track);
    $widget=pref($ch,'music-widget-seen');
    $obs=(int)($widget['song']??0)===(int)$track['id'] && musicOutput($ch)['mode']==='obs';
    $duration=(int)($item['duration']??($obs?$widget['duration']??0:post('duration')));
    $seconds=max(0,min($duration?:86400,(int)($obs?$widget['listened']??0:post('listened'))));
    $signal=waveSignal($seconds,$duration,$skip,$failed);
    $auto=(int)mixOptions($ch)['song']===(int)$track['id'];
    $discovery=$auto && !in_array(waveCanonical($item['title']),array_column($events,'key'),true);
    $entry=['discovery'=>$discovery,'at'=>time(),'context'=>waveContext($ch),'key'=>waveCanonical($item['title']),'artists'=>mixCredits($item),
        'signal'=>$signal,'seconds'=>$seconds,'duration'=>$duration,'auto'=>$auto,'failed'=>$failed,'skip'=>$skip,
        'manual'=>!$auto && empty($track['requester_id']),'url'=>$track['url'],'title'=>$item['title']];
    if ($auto) $entry['newArtist']=!empty(mixOptions($ch)['newArtist']);
    foreach (['language','genres','mood','album','release','chart','energy','tempo'] as $field)
        if (isset($item[$field])) $entry[$field]=$item[$field];
    $events[$key]=$entry;
    setPref($ch,'wave-events',array_slice($events,-WAVE['events'],null,true));
}
function waveDecay(int $age): float {
    $value=0;
    foreach (WAVE['halfLives'] as $i=>$days) $value+=WAVE['blend'][$i]*pow(.5,max(0,$age)/86400/$days);
    return $value;
}
function waveTaste(array $p,array $events,array $likes,array $negative,int $now,string $context): array {
    $w=WAVE['actions'];$v=[];$played=[];$sum=0;$total=0;$skips=[];$dur=0;
    $add=static function(string $field,string $id,float $value) use (&$v) {
        if ($id!=='' && $id!=='unknown') $v[$field][$id]=($v[$field][$id]??0)+$value;
    };
    foreach ($p['artists'] as $artist) foreach(mixArtistKeys($artist) as $id) $add('artists',$id,$w['artist']);
    foreach ($p['genres'] as $genre) $add('genres',$genre,$w['artist']);
    foreach ($events as $e) {
        if ($e['failed']) continue;
        $id=$e['key']; $signal=$e['signal'];
        if (in_array($signal,['early','skip'])) {
            $skips[$id]=($skips[$id]??0)+1;
            if ($skips[$id]>1) $signal='again';
        }
        $value=$w[$signal]??0;
        if ($e['manual'] && !$e['skip'] && $e['seconds']>0) $value+=isset($played[$id])?$w['repeat']:$w['play'];
        $played[$id]=true;
        if (!$value) continue;
        $value*=waveDecay($now-$e['at']);$total++;
        if ($value>0 && $e['duration']) {$sum+=$e['duration']*$value;$dur+=$value;}
        $add('tracks',$id,$value);
        foreach ($e['artists'] as $artist) {
            $add('artists',$artist,$value*.5);
            if ($e['context']===$context) $add('context',$artist,$value);
        }
        foreach ($e['genres']??[] as $g) $add('genres',$g,$value*.3);
        foreach (['language','mood','energy','tempo'] as $k) $add($k,(string)($e[$k]??''),$value*.4);
        if (!empty($e['release'])) $add('era',substr(gmdate('Y',$e['release']),0,3).'0',$value*.3);
        foreach (['chart'=>!empty($e['chart']),'release'=>!empty($e['release']) && abs($e['at']-$e['release'])<7776000,'explore'=>$e['discovery']??$e['auto']] as $k=>$yes)
            if ($yes) $add('interest',$k,$value*.25);
    }
    foreach ([$likes,$negative] as $i=>$rows) foreach ($rows as $row) {
        $weight=$i?$w['dislike']:$w['favorite'];
        $add('tracks',waveCanonical($row['title']),$weight);
        foreach (mixCredits($row) as $artist) $add('artists',$artist,$weight*.15);
        foreach ($row['genres']??[] as $g) $add('genres',$g,$weight*.12);
        foreach (['language','mood'] as $k) $add($k,$row[$k]??'',$weight*.15);
    }
    foreach ($v as &$series) arsort($series);
    unset($series);
    return $v+['duration'=>$dur?round($sum/$dur):210,'confidence'=>min(1,($total+count($likes)+count($negative))/20),'skips'=>$skips];
}
function waveSignals(array $ch): array {
    $likes=$negative=[];
    $urls=pref($ch,'song-favorites');
    if ($urls) {
        $marks=implode(',',array_fill(0,count($urls),'?'));
        foreach(sql("SELECT url,title FROM tracks WHERE channel_id=? AND url IN ($marks) ORDER BY id DESC",[$ch['id'],...$urls]) as $row)
            $likes[$row['url']]??=waveStored(substr($row['url'],3))+$row;
    }
    foreach (pref($ch,'song-dislikes') as $url=>$title) $negative[$url]=waveStored(substr($url,3))+compact('title','url');
    foreach (pref($ch,'wave-liked') as $url=>$title) if (in_array($url,$urls,true))
        $likes[$url]??=waveStored(substr($url,3))+compact('title','url');
    return [$likes,$negative];
}
