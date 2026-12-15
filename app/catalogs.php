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
    if (!preg_match('~^https://(?:[a-z0-9-]+\.)+(?:jamendo\.com|dzcdn\.net|deezer\.com)/~i',$art)) $art='/assets/music/record.svg';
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
            if ($source==='soundcloud') {
                if (!soundReady()) throw new UserError('SoundCloud не подключён.');
                foreach (mixSoundcloud($term,['minutes'=>60]) as $track) {
                    [$song,$artist]=trackParts($track);
                    if (!matchesMusic($track['title'],$aliases)) continue;
                    $items[]=['artist'=>$artist,'song'=>$song,'url'=>$track['url'],'duration'=>$track['duration']??0];
                    if (count($items)>=6) break;
                }
            } else {
                foreach (catalogFetch($source,[($source==='jamendo'?'search':'q')=>$term,'limit'=>12]) as $row) {
                    $item=catalogItem($source,$row);
                    if (!$item || !matchesMusic($item['artist'].' '.$item['song'],$aliases)) continue;
                    if ($source==='jamendo') jamendoIndex($item['id'],$item);
                    unset($item['audio']);
                    $items[]=$item;
                }
            }
            $cache[$key]=['items'=>$items,'time'=>time()];
            file_put_contents($file,j(array_slice($cache,-16,null,true)),LOCK_EX);
        }
        foreach ($items as $t) {
            $native=$source!=='deezer';
            $url=$t['url']??($native?'jamendo:':'dz:').$t['id'];
            if ($native && sameRecording($target,$t['artist'],$t['song'],$t['duration'])) $exact[]=$url;
            $label=['deezer'=>'Deezer · Поиск полной записи','jamendo'=>'Jamendo','soundcloud'=>'SoundCloud'][$source];
            $html.=listeningRow($url,$t['song'],$t['artist'],$t['art']??coverSource($ch,['url'=>$url]),$label,$native,$t['duration']);
            $count++;
        }
    } catch (UserError $e) {$hint=$e->getMessage();}
    jsonOut(compact('count','html','exact','hint'));
}
