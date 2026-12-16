<?php
declare(strict_types=1);

// All state belongs to the selected channel, including the choice made in OBS.
const MIX_GENRES=[
    'pop'=>'Поп','rock'=>'Рок','hip hop'=>'Хип-хоп','electronic'=>'Электроника',
    'indie'=>'Инди','phonk'=>'Фонк','lofi'=>'Lo-Fi','soundtrack'=>'Игры и OST',
    'metal'=>'Метал','jazz'=>'Джаз','ambient'=>'Эмбиент','classical'=>'Классика',
];
const MIX_ARTISTS=['Кино','Моя Мишель','Баста','Земфира','The Weeknd','Daft Punk','Linkin Park','Billie Eilish','Imagine Dragons','Kendrick Lamar','Hans Zimmer','C418'];
const MIX_STYLES=['close'=>'Ближе к любимому','balanced'=>'Баланс','explore'=>'Больше открытий'];
const MIX_HOURS=[6,12,24,72];

function mixProfile(array $ch): array {
    $profile=pref($ch,'song-taste')+['artists'=>[],'genres'=>[],'style'=>'balanced','hours'=>24,'onboarded'=>false];
    $profile['artists']=canonicalArtists($profile['artists']);
    $profile['wave']=($profile['wave']??[])+WAVE_DEFAULT;
    $profile['version']??=1;
    $profile['hours']=max(WAVE['hours'],$profile['hours']);
    return $profile;
}
function mixInput(array $input): array {
    $selected=$input['artists']??[];
    $genres=$input['genres']??[];
    if (!is_array($selected) || !is_array($genres) || !is_string($input['extra']??'')) throw new UserError('Проверьте выбор музыки.');
    $artists=[];
    foreach (array_merge($selected,preg_split('/[,;\r\n]+/u',$input['extra']??'')) as $name) {
        if (!is_string($name)) throw new UserError('Проверьте имя исполнителя.');
        $name=trim($name);
        if ($name==='') continue;
        if (mb_strlen($name)>64 || preg_match('~://|[\x00-\x1f]~',$name)) throw new UserError('Укажите имена исполнителей до 64 символов, без ссылок.');
        $artists[mb_strtolower($name)]??=$name;
    }
    $artists=canonicalArtists(array_values($artists));
    if (count($artists)>20) throw new UserError('Выберите до 20 исполнителей.');
    $tags=[];
    foreach ($genres as $genre) if (is_string($genre) && isset(MIX_GENRES[$genre])) $tags[$genre]=true;
    $hours=(int)($input['hours']??24);
    $style=$input['style']??'balanced';
    if (!is_string($style) || !isset(MIX_STYLES[$style]) || !in_array($hours,MIX_HOURS,true)) throw new UserError('Проверьте параметры подбора.');
    return ['artists'=>array_values($artists),'genres'=>array_keys($tags),'style'=>$style,'hours'=>$hours,'onboarded'=>true];
}
function mixText(string $s): string {
    return trim(preg_replace('/[^\pL\pN]+/u',' ',mb_strtolower($s)));
}
function mixIdentity(string $title): string {
    return mixText(preg_replace('~[\[(](?:official |music |official music )?(?:audio|video|lyrics?|visualizer|клип|remaster(?:ed)?)[^\])]*[\])]~iu','',$title));
}
function mixArtist(string $title): string {
    $bits=preg_split('/\s+[—–-]\s+/u',$title,2);
    return count($bits)===2 && mb_strlen($bits[0])<=64?trim($bits[0]):'';
}
// Normalize aliases before comparing credits, including collaborations and channel suffixes.
function mixArtistKeys(string $credit): array {
    static $aliases;
    if (!isset($aliases)) {
        $aliases=[];
        foreach (artistDirectory() as $artist) {
            $canonical=str_replace(' ','',mixText(artistKey($artist['name'])));
            foreach ([$artist['name'],...($artist['aliases']??[])] as $alias)
                $aliases[str_replace(' ','',mixText(artistKey($alias)))]=$canonical;
        }
    }
    $credit=preg_replace('~(?:\s*[-–—]?\s*(?:VEVO|\bTopic|\bOfficial(?: Music)?(?: Channel)?))$~iu','',trim($credit));
    $key=str_replace(' ','',mixText(artistKey($credit)));
    if ($key==='') return [];
    if (isset($aliases[$key])) return [$aliases[$key]];
    $out=[];
    foreach (preg_split('~\s*(?:,|&|\+|;|\bfeat(?:uring)?\.?|\bft\.?|\s[xх×]\s)\s*~iu',$credit) as $part) {
        $key=str_replace(' ','',mixText(artistKey($part)));
        if ($key!=='') $out[]=$aliases[$key]??$key;
    }
    return array_unique($out);
}
function mixCredits(array $item): array {
    $credit=mixArtist($item['title']??'');
    $keys=mixArtistKeys($credit);
    if (preg_match('~\b(?:feat(?:uring)?|ft)\.?\s+([^()\[\]]+)~iu',$item['title']??'',$guest))
        $keys=array_merge($keys,mixArtistKeys($guest[1]));
    if (!$keys || ($item['originalScore']??0)===3) $keys=array_merge($keys,mixArtistKeys($item['artist']??''));
    if (preg_match('/\b(?:feat(?:uring)?|ft)\.?\s+([^\])]+)/iu',$item['title']??'',$m))
        $keys=array_merge($keys,mixArtistKeys($m[1]));
    return array_values(array_unique($keys));
}
function mixResting(array $recent,int $now): array {
    $blocked=[];
    foreach (array_reverse(array_slice($recent,-5)) as $i=>$entry) {
        if ($entry[2]<=$now-3600 || ($i>=3 && empty($entry[4]))) continue;
        foreach ($entry[3]??[] as $key) $blocked[$key]=true;
    }
    return $blocked;
}
function mixAvailableTopics(array $topics,array $blocked): array {
    return array_values(array_filter($topics,fn($name)=>!array_intersect_key(array_flip(mixArtistKeys($name)),$blocked)));
}
function mixSource(string $url): string {
    if (str_starts_with($url,'yt:')) return 'youtube';
    if (str_starts_with($url,'jamendo:')) return 'jamendo';
    if (str_starts_with($url,'audius:')) return 'audius';
    if (str_starts_with($url,'library:')) return 'library';
    return 'legacy';
}
// Explicit choices dominate. A viewer request alone does not teach the channel a preference.
function mixAffinity(array $history,array $favorites): array {
    $scores=[];
    foreach ($history as $i=>$row) {
        $name=artistNames(mixArtist($row['title']))[0];
        if ($name==='') continue;
        $favorite=in_array($row['url'],$favorites,true);
        if (!$favorite && !empty($row['requester_id'])) continue;
        $seconds=$row['listened']??null;
        $weight=$favorite?5:1;
        if (!$favorite && $row['status']==='skipped') {
            if ($seconds===-1 || $seconds===0) continue; // Failed media or playback never started.
            $weight=$seconds===null?-3:($seconds<15?-4:($seconds<60?-2:-0.5));
        }
        $scores[$name]=max(-6,min(9,($scores[$name]??0)+$weight/(1+$i/30)));
    }
    arsort($scores);
    return array_slice($scores,0,40,true);
}
function mixTopics(array $profile,array $affinity): array {
    $learned=array_keys(array_filter($affinity,fn($score)=>$score>0));
    $topics=[];
    for ($i=0;$i<20;$i++) {
        foreach ([$profile['artists'][$i]??'', $profile['genres'][$i]??'', $learned[$i]??'', $profile['similar'][$i]??''] as $term) {
            if ($term!=='') $topics[]=(string)$term;
        }
    }
    return array_values(array_unique($topics));
}
function mixHistory(array $ch): array {
    $items=sql("SELECT id,url,title,video_id,status,requester_id,created FROM tracks WHERE channel_id=? AND status IN ('played','skipped') AND video_id IS NOT NULL ORDER BY id DESC LIMIT 200",[$ch['id']])->fetchAll();
    $skips=pref($ch,'mix-skips');
    foreach ($items as $i=>$item) {
        $items[$i]['listened']=$skips['t'.$item['id']]??null;
    }
    return $items;
}
function mixRecordSkip(array $ch,int $id,bool $failed): void {
    $value=post('listened');
    if (!$failed && $value==='') {
        $widget=pref($ch,'music-widget-seen');
        if ((int)($widget['song']??0)===$id && musicOutput($ch)['mode']==='obs') $value=(string)($widget['listened']??'');
    }
    if (!$failed && !preg_match('/^[0-9]{1,5}$/D',$value)) return;
    $skips=pref($ch,'mix-skips');
    $skips['t'.$id]=$failed?-1:min((int)$value,86400);
    setPref($ch,'mix-skips',array_slice($skips,-200,null,true));
}
function mixRemember(array $ch,array $track,bool $skipped=false): void {
    if (empty($track['url'])) return;
    $recent=pref($ch,'mix-recent');
    $metadata=waveMeta($ch,$track);
    $discovery=pref($ch,'wave-events')['t'.($track['id']??0)]['discovery']??false;
    $recent[]=[$track['url'],waveCanonical($metadata['title']),time(),mixCredits($metadata),$skipped,$metadata['album']??'',$discovery];
    setPref($ch,'mix-recent',array_slice($recent,-500));
}
function mixWeights(array $items,array $profile,array $history,array $recent,array $favorites,array $hidden,int $now): array {
    $until=$now-$profile['hours']*3600;
    $blocked=array_fill_keys($hidden,true); $titles=[]; $heard=[];
    $affinity=mixAffinity($history,$favorites);
    $resting=mixResting($recent,$now);
    if (isset($profile['playing'])) foreach (mixCredits($profile['playing']) as $key) $resting[$key]=true;
    foreach ($history as $h) {
        $heard[$h['url']]=true;
        if (strtotime($h['created'])>$until) $recent[]=[$h['url'],mixIdentity($h['title']),strtotime($h['created'])];
    }
    foreach ($recent as [$url,$title,$time]) {
        if ($time<=$until) continue;
        $blocked[$url]=true;
        if ($title!=='') $titles[$title]=true;
    }
    $style=$profile['style'];
    $favoritesByName=[];
    foreach ($profile['artists'] as $name) {
        foreach (artistNames($name) as $alias) {
            $key=mixText($alias);
            if ($key!=='') $favoritesByName[' '.$key.' ']=$name;
        }
    }
    $avoid=[];
    foreach ($profile['dislikes']??[] as $badUrl=>$badTitle) {
        $blocked[$badUrl]=true;
        $key=mixIdentity($badTitle);
        if ($key!=='') $titles[$key]=true;
        foreach (mixCredits(['title'=>$badTitle]) as $credit)
            $avoid[$credit]=($avoid[$credit]??0)+1;
    }
    $neighbors=[];
    if ($avoid) {
        foreach (artistDirectory() as $artist) {
            if (!array_intersect_key($avoid,array_flip(mixArtistKeys($artist['name'])))) continue;
            foreach ($artist['related']??[] as $related)
                foreach (mixArtistKeys($related) as $credit) $neighbors[$credit]=true;
        }
    }
    $out=[]; $versions=[];
    foreach ($items as $item) {
        $url=$item['url'];
        if (alternateRecording($item['title'],$item['artist']??'')) continue;
        if (isset($blocked[$url]) || isset($titles[mixIdentity($item['title'])])) continue;
        $artist=mixText($item['artist']??mixArtist($item['title']));
        $haystack=' '.mixText($artist.' '.$item['title']).' ';
        $genreText=$haystack.mixText($item['tags']??'').' ';
        $favorite=in_array($url,$favorites,true);
        $weight=1.0;
        $item['heard']=isset($heard[$url]) || $favorite;
        $item['match']=$favorite?2:0;
        $why='Новое для вас';
        if (isset($heard[$url])) { $weight*=0.65; $why='Из истории канала'; }
        foreach ($profile['genres'] as $g) {
            if (str_contains($genreText,' '.mixText($g).' ') || str_contains($genreText,' '.mixText(MIX_GENRES[$g]).' ') ||
                ($g==='soundtrack' && preg_match('/\b(?:ost|bgm|саундтрек)\b/iu',$haystack))) {
                $item['match']=max(1,$item['match']);
                $weight+=5; $why='Жанр · '.MIX_GENRES[$g]; break;
            }
        }
        foreach ($affinity as $name=>$score) {
            if (str_contains($haystack,' '.mixText((string)$name).' ')) {
                $weight=max(.15,$weight+$score);
                if ($score>0) $why='Вы слушали · '.$name;
                break;
            }
        }
        foreach ($profile['similar']??[] as $name) {
            if (str_contains($haystack,' '.mixText($name).' ')) {
                $item['match']=max(1,$item['match']);
                $weight+=4; $why='Похожий исполнитель · '.$name;
                break;
            }
        }
        foreach ($favoritesByName as $term=>$name) {
            if (str_contains($haystack,$term)) {
                $item['match']=3;
                $weight+=12; $why='Любимый исполнитель · '.$name; break;
            }
        }
        if ($favorite) { $weight+=9; $why='Из избранного'; }
        $known=$weight>=4 || $favorite;
        if ($style==='close') $weight*=$known?2.0:.35;
        if ($style==='explore' && !$known && !isset($heard[$url])) $weight*=4;
        if (!empty($item['chart'])) {
            $weight+=($style==='explore'?3:1);
            if (!$known) $why='Популярная музыка';
        }
        if (array_intersect_key(array_flip(mixCredits($item)),$resting)) continue;
        $weight*=1+0.25*($item['originalScore']??0);
        if (!empty($item['originalScore']) && $item['originalScore']===3) $why.=' · Topic';
        $credits=array_flip(mixCredits($item));
        $negative=array_intersect_key($avoid,$credits);
        if (!$favorite && !$negative && array_intersect_key($neighbors,$credits)) $weight*=0.45;
        if ($negative && !$favorite) {
            if (max($negative)>=2) continue;
            $weight*=0.12;
            $item['match']=0;
            $item['deprioritized']=true;
        }
        $item['why']=$why; $item['weight']=$weight;
        $identity=mixIdentity($item['title']);
        if ($identity!=='' && isset($versions[$identity])) {
            $other=$versions[$identity];
            if ($out[$other]['weight']>=$weight) continue;
            unset($out[$other]);
        }
        $versions[$identity]=$url;
        $out[$url]=$item;
    }
    // Normalise artist exposure when a search returns many versions by one artist.
    $counts=[];
    foreach ($out as $item) {
        $key=mixText($item['artist']??mixArtist($item['title']));
        if ($key!=='') $counts[$key]=($counts[$key]??0)+1;
    }
    foreach ($out as $url=>$item) {
        $key=mixText($item['artist']??mixArtist($item['title']));
        $out[$url]['weight']/=sqrt($counts[$key]??1);
    }
    return $out;
}
function mixDiscoveries(array $items,array $profile,array $suggested): array {
    if (!$suggested) return [];
    $known=$new=[];
    foreach ($profile['artists'] as $name) $known=array_merge($known,mixArtistKeys($name));
    foreach ($suggested as $name) $new=array_merge($new,mixArtistKeys($name));
    $pool=array_filter($items,static function($item) use($known,$new) {
        $keys=mixCredits($item);
        return empty($item['deprioritized']) && !array_intersect($keys,$known) && array_intersect($keys,$new);
    });
    return array_filter($pool,fn($item)=>empty($item['heard']))?:$pool;
}
function mixDraw(array $weighted,bool $first=false): ?array {
    if (!$weighted) return null;
    if ($first) {
        $best=max(array_column($weighted,'match'));
        $weighted=array_filter($weighted,fn($item)=>$item['match']===$best);
    }
    $pick=random_int(0,999999)/1000000*array_sum(array_column($weighted,'weight'));
    foreach ($weighted as $item) {
        $pick-=$item['weight'];
        if ($pick<=0) return $item;
    }
    return $item;
}

function mixOptions(array $ch): array {
    return pref($ch,'song-auto')+['enabled'=>false,'song'=>0,'why'=>'','waiting'=>false,'message'=>'','due'=>0,'activeUntil'=>0];
}
function mixWeighted(array $ch): array {
    $pool=wavePool($ch,$ctx);
    return waveDiverse($pool,$ctx['window'],$ctx['settings'],$ctx['taste'],[],WAVE['size']);
}
function mixEmpty(array $ch): string {
    $mode=sourceMode($ch);
    if ($mode==='library' && !pref($ch,'library')) return 'В фонотеке нет MP3. Загрузите песни или смените источник.';
    if ($mode!=='library' && !mixOnline($mode)) return 'Нет доступных песен из избранного. Подключите поиск выбранного сервиса или выберите «Мои MP3».';
    $error=$mode==='library'?'':(pref($ch,'mix-'.$mode)['error']??'');
    return $error?:'Нет доступных треков с учётом языка, режима, блокировок и пауз между повторами. Добавьте артистов или измените настройки волны.';
}
// Caller holds the channel lock. Never put generated tracks in front of real requests.
function playNextSong(array $ch): void {
    $cid=$ch['id'];
    reviewVideoOrders($ch);
    if (row("SELECT id FROM tracks WHERE channel_id=? AND status='playing'",[$cid])) return;
    $next=row("SELECT id FROM tracks WHERE channel_id=? AND status='queued' AND video_id IS NOT NULL ORDER BY position,id LIMIT 1",[$cid]);
    $state=mixOptions($ch);
    $wasWaiting=$state['waiting'];
    $state['waiting']=false;
    if (($state['failures']??0)<3) $state['message']='';
    $state['song']=0;
    $state['why']='';
    if ($state['enabled']) {
        if (!$wasWaiting) $state['activeUntil']=time()+3600;
        if (!$state['due']) $state['due']=time();
    }
    if ($next) {
        sql("UPDATE tracks SET status='playing' WHERE id=?",[$next['id']]);
    } elseif ($state['enabled']) {
        $pick=waveTake($ch);
        if ($pick) {
            $pos=(int)row('SELECT COALESCE(MAX(position),0)+1 AS pos FROM tracks WHERE channel_id=?',[$cid])['pos'];
            sql("INSERT INTO tracks(channel_id,title,url,video_id,position,status) VALUES (?,?,?,?,?,'playing')",
                [$cid,$pick['title'],$pick['url'],$pick['video_id'],$pos]);
            $state['activeUntil']=time()+3600;

            $state['first']=false;
            $state['song']=(int)db()->lastInsertId();
            $state['why']=$pick['why'];
            $state['newArtist']=$pick['opening']??false;
            if (count(pref($ch,'wave-queue')['ids']??[])<WAVE['refill']) $state['due']=time();
        } else {
            $state['waiting']=mixOnline(sourceMode($ch));
            $state['message']=mixEmpty($ch);
            $state['due']=time();
        }
    }
    setPref($ch,'song-auto',$state);
}
function advanceMusic(array $ch,array $track,bool $skip=false,bool $failed=false): void {
    $state=mixOptions($ch);
    if (!row("SELECT id FROM tracks WHERE id=? AND channel_id=? AND status='playing' FOR UPDATE",[$track['id'],$ch['id']])) return;
    if ($failed && waveReplace($ch,$track)) return;
    waveRecord($ch,$track,$skip,$failed);
    $state['failures']=$failed?($state['failures']??0)+1:0;
    if ($state['failures']>=3) {
        $state['enabled']=false;
        $state['message']='Три трека подряд недоступны. Автоподбор выключен. Проверьте источник.';
    }
    setPref($ch,'song-auto',$state);
    $skip=$skip || $failed;
    if ($skip) mixRecordSkip($ch,(int)$track['id'],$failed);
    if (!$failed) {
        $event=['track'=>$track['title'],'result'=>$skip?'skipped':'completed'];
        if ($skip) $event['seconds']=pref($ch,'mix-skips')['t'.$track['id']]??null;
        mixQueueFeedback($ch,$event);
    }
    sql("UPDATE tracks SET status=? WHERE id=? AND channel_id=? AND status='playing'",[$skip?'skipped':'played',$track['id'],$ch['id']]);
    if (!$failed) mixRemember($ch,$track,$skip);
    playNextSong($ch);
}
// Start only on an explicit request, or when a previously requested refill was pending.
function mixRefill(array $ch,bool $explicit=false,bool $force=false): void {
    mixFetch($ch,false,$force || ($explicit && mixOptions($ch)['waiting']));
    atomic(function() use($ch,$explicit) {
        $cid=$ch['id'];
        row('SELECT id FROM channels WHERE id=? FOR UPDATE',[$cid]);
        $state=mixOptions($ch);
        if (!$state['enabled'] || (!$explicit && !$state['activeUntil'])) return;
        if (($explicit || $state['waiting']) && !row("SELECT id FROM tracks WHERE channel_id=? AND status='playing'",[$cid])) {
            playNextSong($ch);
            $state=mixOptions($ch);
        }
        if ($explicit) $state['activeUntil']=time()+3600;
        if (!$state['waiting']) wavePrepare($ch);
        $state['due']=time()+($state['waiting']?180:($explicit?60:300));
        setPref($ch,'song-auto',$state);
    });
}
function mixWorker(float $deadline): void {
    if (microtime(true)>$deadline-16) return;
    $ch=row("SELECT c.id,u.timezone FROM preferences p JOIN channels c ON c.id=p.channel_id JOIN users u ON u.id=c.owner_id
        WHERE p.name='song-auto' AND JSON_EXTRACT(p.value,'$.enabled')=true
        AND JSON_EXTRACT(p.value,'$.activeUntil')>UNIX_TIMESTAMP()
        AND JSON_EXTRACT(p.value,'$.due')<=UNIX_TIMESTAMP()
        ORDER BY CAST(JSON_EXTRACT(p.value,'$.due') AS UNSIGNED) LIMIT 1");
    if (!$ch) return;
    try { mixRefill($ch); }
    catch (Throwable $e) { error_log('STREOPS: recommendation refresh failed'); }
}
function mixAction(array $ch,string $action): never {
    $cid=$ch['id'];
    $refresh=false; $autoTaste=null; $changed=false;
    atomic(function() use($ch,$cid,$action,&$refresh,&$autoTaste,&$changed) {
        row('SELECT id FROM channels WHERE id=? FOR UPDATE',[$cid]);
        $state=mixOptions($ch);
        if ($action==='mix-profile') {
            $previous=mixProfile($ch);
            $profile=mixInput($_POST);
            $profile['wave']=waveSettings($_POST['wave']??[]);
            $profile['version']=($previous['version']??0)+1;
            setPref($ch,'wave-queue',[]);
            $profile['ai_auto']=octavEnabled($ch) && (post('ai_auto')==='1' || post('ai_feedback')==='1');
            $profile['ai_feedback']=octavEnabled($ch) && post('ai_feedback')==='1';
            $changed=artistTasteId($previous)!==artistTasteId($profile);
            if ($profile['ai_auto'] && ($profile['artists'] || $profile['genres']) &&
                ($changed || (empty($previous['ai_auto']) && !similarArtists($ch,$profile)))) {
                requirePermission($ch,'owner');
                $autoTaste=artistTasteId($profile);
                setPref($ch,'mix-ai-error',[]);
            }
            setPref($ch,'song-taste',$profile);
            if ($profile['ai_feedback']) {
                requirePermission($ch,'owner');
                if ($changed || empty($previous['ai_feedback']) || $autoTaste!==null) mixQueueFeedback($ch);
                $autoTaste=null;
            } elseif (!empty($previous['ai_feedback'])) setPref($ch,'mix-feedback',[]);
            if (post('restore')==='1') {
                setPref($ch,'mix-hidden',[]);
                setPref($ch,'wave-feedback',array_filter(pref($ch,'wave-feedback'),fn($rule)=>$rule['kind']!=='hide'));
            }
            $refresh=true;
        }
        if ($action==='mix-later') {
            $profile=mixProfile($ch); $profile['onboarded']=true;
            setPref($ch,'song-taste',$profile);
            return;
        }
        if ($action==='mix-next' || $action==='mix-hide') {
            $track=row("SELECT * FROM tracks WHERE id=? AND channel_id=? AND status='playing'",[(int)post('id'),$cid]);
            if (!$track) return;
            if ($action==='mix-hide') {
                waveReact($ch,$track,'hide');
                $refresh=mixOptions($ch)['waiting'];
                return;
            }
            advanceMusic($ch,$track,true);
            $refresh=mixOptions($ch)['waiting'];
            return;
        }
        if ($action==='mix-refresh' || $action==='mix-preview') {
            $refresh=true;
            return;
        }
        $state['failures']=0;
        $state['enabled']=post('enabled')==='1';
        $state['first']=$state['enabled'];
        $state['waiting']=false; $state['message']='';
        $state['due']=$state['enabled']?time()+60:0;
        $state['activeUntil']=$state['enabled']?time()+3600:0;
        setPref($ch,'song-auto',$state);
        $refresh=$refresh || $state['enabled'];
        if ($action!=='mix-profile' && $state['enabled'] && !row("SELECT id FROM tracks WHERE channel_id=? AND status='playing'",[$cid])) {
            playNextSong($ch);
            $refresh=mixOptions($ch)['waiting'];
        }
    });
    if ($refresh) {
        if (session_status()===PHP_SESSION_ACTIVE) session_write_close();
        if ($autoTaste!==null && mixAiSecure()) {
            try {mixAiRequest($ch,$autoTaste);}
            catch (UserError $e) {
                setPref($ch,'mix-ai-error',['taste'=>$autoTaste,'message'=>$e->getMessage()]);
            }
        }
        if ($action==='mix-preview') mixFetch($ch,false,true);
        elseif ($action!=='mix-profile' || $changed || $autoTaste || mixOptions($ch)['enabled'] || !mixWeighted($ch)) {
            mixRefill($ch,true,in_array($action,['mix-refresh','mix-next','mix-hide'],true) || $changed || $autoTaste!==null);
        }
    }
    go('/panel/music');
}
