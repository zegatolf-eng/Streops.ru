<?php
declare(strict_types=1);
const WAVE_RESPONSES=['hide'=>'Не рекомендовать песню','block'=>'Не рекомендовать исполнителя','less'=>'Меньше такой музыки','tired'=>'Уже надоела · пауза 30 дней','dislike'=>'Не подходит моему вкусу','wrong'=>'Не та версия песни'];
function waveReplace(array $ch,array $track): bool {
    $rejected=pref($ch,'wave-rejected');
    $rejected[$track['url']]=time();
    setPref($ch,'wave-rejected',array_slice($rejected,-200,null,true));
    $item=waveMeta($ch,$track);
    $id=waveCanonical($item['title']);
    $pool=pref($ch,'mix-youtube')['items']??[];
    $settings=mixProfile($ch)['wave'];
    $rules=pref($ch,'wave-feedback');
    uasort($pool,fn($a,$b)=>($b['quality']??30)<=>($a['quality']??30));
    foreach ($pool as $url=>$alt) {
        if (($rejected[$url]??0)>time()-86400 || isset($rules[$url]) || waveCanonical($alt['title'])!==$id || ytVerdict($alt['video_id'])!==true) continue;
        if (!waveAllows($alt+['credits'=>mixCredits($alt)],$settings)) continue;
        if (!empty($item['duration']) && abs($item['duration']-$alt['duration'])>max(15,.08*$item['duration'])) continue;
        sql("UPDATE tracks SET url=?,video_id=?,title=? WHERE channel_id=? AND id=? AND status='playing'",[$url,$alt['video_id'],$alt['title'],$ch['id'],$track['id']]);
        return true;
    }
    return false;
}
function waveReact(array $ch,array $track,string $kind): void {
    $item=waveMeta($ch,$track);
    $key=waveCanonical($item['title']);
    if ($kind==='hide') setPref($ch,'mix-hidden',array_values(array_diff(pref($ch,'mix-hidden'),[$track['url']])));
    $profile=mixProfile($ch);
    if ($kind==='block') {
        $artist=mixArtist($item['title'])?:($item['artist']??'');
        if (!$artist) throw new UserError('Исполнитель неизвестен.');
        $profile['wave']['blocked']=array_unique([...$profile['wave']['blocked'],$artist]);
        setPref($ch,'song-taste',$profile);
    } else {
        $rules=pref($ch,'wave-feedback');
        $rules[$kind==='wrong'?$track['url']:$key]=['kind'=>$kind,'at'=>time(),'url'=>$track['url'],'title'=>$track['title']];
        setPref($ch,'wave-feedback',$rules);
    }
    if ($kind==='wrong') {
        if (!waveReplace($ch,$track)) {
            sql("UPDATE tracks SET status='skipped' WHERE channel_id=? AND id=?",[$ch['id'],$track['id']]);
            playNextSong($ch);
        }
    } else {
        advanceMusic($ch,$track,true);
        mixQueueFeedback($ch);
    }
}
function waveClear(array $ch,bool $reset): void {
    $names=['wave-events','wave-releases','wave-queue','wave-shown','mix-skips','mix-recent','mix-ai-picks','mix-feedback','mix-ai-error','mix-youtube','wave-rejected','wave-stats'];
    if (!$reset) {
        [$likes]=waveSignals($ch);
        setPref($ch,'wave-liked',array_column($likes,'title','url'));
    }
    if ($reset) $names=[...$names,'wave-liked','song-taste','song-favorites','song-dislikes','mix-hidden','wave-feedback','song-auto'];
    sql("DELETE FROM preferences WHERE channel_id=? AND name IN (".implode(',',array_fill(0,count($names),'?')).')',[$ch['id'],...$names]);
    sql("DELETE FROM tracks WHERE channel_id=? AND status IN ('played','skipped')",[$ch['id']]);
    // Invalidate a pending model response without resetting the usage counter.
    $usage=pref($ch,'mix-ai-usage');
    if ($usage) { $usage['id']=token(); setPref($ch,'mix-ai-usage',$usage); }
    $file=ROOT.'/var/artist-luna-'.(int)$ch['id'].'.json';
    if (is_file($file)) unlink($file);
}
function waveMetrics(array $ch): array {
    $events=pref($ch,'wave-events');
    $likes=pref($ch,'song-favorites');$negative=pref($ch,'song-dislikes');
    $artists=$tracks=[];$like=$dislike=$early=$complete=$failed=$discovery=$success=0;
    foreach ($events as $e) {
        if ($e['failed']) {$failed++;continue;}
        $like+=(int)in_array($e['url'],$likes,true);
        $dislike+=(int)isset($negative[$e['url']]);
        $early+=(int)($e['signal']==='early');$complete+=(int)($e['signal']==='complete');
        if ($e['auto'] && !isset($tracks[$e['key']])) {
            $discovery++;
            $success+=(int)($e['signal']==='complete' || in_array($e['url'],$likes,true));
        }
        $tracks[$e['key']]=true;
        foreach ($e['artists'] as $artist) $artists[$artist]=true;
    }
    $n=max(1,count($events)-$failed);
    return ['sample'=>count($events),'likeRate'=>$like/$n,'favoriteRate'=>$like/$n,'dislikeRate'=>$dislike/$n,'earlySkipRate'=>$early/$n,
        'completionRate'=>$complete/$n,'discoveryRate'=>$discovery/$n,'discoverySuccessRate'=>$success/max(1,$discovery),
        'artists'=>count($artists),'tracks'=>count($tracks),'repeatRate'=>($n-count($tracks))/$n*(int)(bool)$tracks,
        'invalidRate'=>$failed/max(1,count($events)),'generationMs'=>pref($ch,'wave-queue')['ms']??null];
}
function waveRead(array $ch,string $kind): never {
    requirePermission($ch,'owner');
    $profile=mixProfile($ch);
    $items=match($kind) {
        'metrics'=>waveMetrics($ch),'history'=>array_values(pref($ch,'wave-events')),'charts'=>array_values(waveCharts(time())),
        'preferences'=>$profile,'queue'=>pref($ch,'wave-queue'),'shown'=>pref($ch,'wave-shown'),
        'personal'=>array_values(mixWeighted($ch)),
        'profile'=>(function() use($ch,$profile){
            [$likes,$dislikes]=waveSignals($ch);
            return waveTaste($profile,pref($ch,'wave-events'),$likes,$dislikes,time(),waveContext($ch));
        })(),
        default=>throw new UserError('Неизвестный раздел музыки.')
    };
    jsonOut(['version'=>WAVE['version'],'items'=>$items]);
}
