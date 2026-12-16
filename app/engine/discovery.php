<?php
declare(strict_types=1);
// A single bounded request per worker pass. Release dates come from the
// recording catalogue, never from the YouTube upload timestamp.
function waveRefreshReleases(float $deadline): void {
    if (microtime(true)>$deadline-8) return;
    $row=row("SELECT p.channel_id AS id,p.value FROM preferences p LEFT JOIN preferences r ON r.channel_id=p.channel_id AND r.name='wave-releases'
        WHERE p.name='song-taste' AND JSON_LENGTH(JSON_EXTRACT(p.value,'$.artists'))>0
        AND COALESCE(CAST(JSON_EXTRACT(r.value,'$.due') AS UNSIGNED),0)<=UNIX_TIMESTAMP()
        ORDER BY COALESCE(CAST(JSON_EXTRACT(r.value,'$.due') AS UNSIGNED),0),p.channel_id LIMIT 1");
    if (!$row) return;
    $artists=data($row['value'])['artists'];
    $cache=pref($row,'wave-releases');$index=($cache['cursor']??0)%count($artists);
    $artist=$artists[$index];$key=artistKey($artist);
    $cache['cursor']=$index+1;$cache['due']=time()+(int)(43200/count($artists));
    $cache['songs']=array_filter($cache['songs']??[],fn($t)=>$t['checked']>time()-86400 && in_array($t['artist'],$artists,true));
    try {
        limit('catalog:itunes',18,60);
        [$status,$body]=songLookup('https://itunes.apple.com/search',['term'=>$artist,'country'=>cfg('MUSIC_REGION','RU'),'entity'=>'song','limit'=>40]);
        if ($status!==200) throw new UserError('Каталог релизов недоступен.');
        foreach ($body['results']??[] as $t) {
            $name=$t['artistName']??'';$song=$t['trackName']??'';
            $date=strtotime($t['releaseDate']??'')?:0;
            if (!$song || !$date || $date>time() || !$name || !array_intersect(mixArtistKeys($artist),mixArtistKeys($name))) continue;
            if (preg_match('~remaster|reissue|deluxe|переиздание|greatest hits~iu',$song.' '.($t['collectionName']??''))) continue;
            $id=waveCanonical($name.' — '.$song);
            if (($cache['songs'][$id]['release']??PHP_INT_MAX)<$date) continue;
            $cache['songs'][$id]=['artist'=>$artist,'name'=>$name,'track'=>$song,'release'=>$date,'checked'=>time(),
                'genre'=>mb_strtolower($t['primaryGenreName']??''),'album'=>$t['collectionName']??'','explicit'=>($t['trackExplicitness']??'')==='explicit',
                'duration'=>(int)round(($t['trackTimeMillis']??0)/1000),'catalogId'=>$t['trackId']??null];
        }
    } catch (UserError) { $cache['due']=time()+1800; }
    uasort($cache['songs'],fn($a,$b)=>$b['release']<=>$a['release']);
    $cache['songs']=array_slice($cache['songs'],0,200,true);
    atomic(function() use($cache,$row){
        row('SELECT id FROM channels WHERE id=? FOR UPDATE',[$row['id']]);
        if (pref($row,'song-taste')===data($row['value'])) setPref($row,'wave-releases',$cache);
    });
}
function waveFind(string $name,string $song,int $minutes,array $catalog): array {
    if ($song==='') return onlineSongs($name,$minutes);
    $id=waveCanonical($name.' — '.$song);
    $seconds=$catalog[$id]['duration']??0;
    $query=$name.' - '.$song.' official audio';
    $found=waveResolve(onlineSongs($query,$minutes),$name,$song,$seconds);
    if (!$found) $found=waveResolve(onlineSongs($name.' - '.$song.' topic',$minutes),$name,$song,$seconds);
    return $found;
}
function waveEnrich(array $item,array $catalog): array {
    $id=waveCanonical($item['title']);
    $row=$catalog[$id]??null;
    if (!$row || $row['checked']<time()-86400) return $item;
    $item['album']=$row['album'];$item['explicit']=$row['explicit'];
    if (!preg_match('/remaster|reissue|переиздание/iu',$item['title'])) $item['release']=$row['release'];
    $item['catalogId']=$row['catalogId'];
    $genre=['поп'=>'pop','рок'=>'rock','hip-hop/rap'=>'hip hop','хип-хоп/рэп'=>'hip hop','электроника'=>'electronic'][$row['genre']]??$row['genre'];
    if ($genre!=='') $item['genres']=array_values(array_unique([...($item['genres']??[]),$genre]));
    return $item;
}
