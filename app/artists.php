<?php
declare(strict_types=1);

const ARTIST_FEEDS=[
    'ru'=>['Россия','iTunes Store','https://itunes.apple.com/ru/rss/topsongs/limit=100/json'],
    'us'=>['США','Apple Music','https://rss.marketingtools.apple.com/api/v2/us/music/most-played/50/songs.json'],
];

function artistCover(mixed $url): string {
    if (!is_string($url) || strlen($url)>600 ||
        !preg_match('~^https://is[0-9]+-ssl\.mzstatic\.com/image/thumb/[a-zA-Z0-9%._/+-]+/\d+x\d+bb\.(?:png|jpg)$~D',$url)) return '';
    return preg_replace('~/\d+x\d+bb\.(?:png|jpg)$~D','/300x300bb.jpg',$url);
}

// Keep the original song rank. Multiple songs by the same credited artist yield one card.
function parseArtists(string $region,array $body): array {
    $feed=$body['feed']??[];
    $itunes=$region==='ru';
    $when=$itunes?($feed['updated']['label']??null):($feed['updated']??null);
    $rows=$feed[$itunes?'entry':'results']??null;
    $updated=is_string($when)?strtotime($when):false;
    if (!$updated || $updated>time()+3600 || !is_array($rows) || !array_is_list($rows)) return [];
    $items=[];
    foreach (array_slice($rows,0,100) as $index=>$row) {
        if ($itunes) {
            $name=$row['im:artist']['label']??'';
            $song=$row['im:name']['label']??'';
            $pictures=$row['im:image']??[];
            $url=is_array($pictures)?(end($pictures)['label']??''):'';
        } else {
            $name=$row['artistName']??'';
            $song=$row['name']??'';
            $url=$row['artworkUrl100']??'';
        }
        if (!is_string($name) || !is_string($song)) continue;
        $name=trim($name);
        if ($name==='' || mb_strlen($name)>64 || preg_match('~://|[\x00-\x1f]~',$name) || trim($song)==='') continue;
        $genre=$itunes?($row['category']['attributes']['term']??''):($row['genres'][0]['name']??'');
        $items[mb_strtolower($name)]??=['genre'=>is_string($genre)?mb_substr($genre,0,64):'']+['name'=>$name,'track'=>mb_substr(trim($song),0,100),
            'cover'=>artistCover($url),'rank'=>$index+1];
        if (count($items)>=36) break;
    }
    return $items?['updated'=>$updated,'items'=>array_values($items)]:[];
}
function artistCharts(): array {
    $charts=data(file_get_contents(__DIR__.'/artist_seed.json'));
    foreach (ARTIST_FEEDS as $region=>$_) {
        $path=ROOT.'/var/artists-'.$region.'.json';
        if (!is_file($path)) continue;
        $cache=data(@file_get_contents($path)?:'');
        if (!empty($cache['items']) && ($cache['updated']??0)>=$charts[$region]['updated']) $charts[$region]=$cache;
    }
    return $charts;
}
function refreshArtistCharts(float $deadline): void {
    // At most one network request per worker run. Never block the panel or a playback poll.
    if (microtime(true)>$deadline-8) return;
    foreach (ARTIST_FEEDS as $region=>[,,$url]) {
        $path=ROOT.'/var/artists-'.$region.'.json';
        if (is_file($path) && filemtime($path)>time()-43200) continue;
        if (is_file($path.'.attempt') && filemtime($path.'.attempt')>time()-1800) continue;
        touch($path.'.attempt');
        [$status,$payload]=twitchHttp($url,'GET',['Accept: application/json']);
        $next=$status===200?parseArtists($region,$payload):[];
        if (count($next['items']??[])<5 || $next['updated']<artistCharts()[$region]['updated']) return;
        $json=j(waveChartHistory($next,artistCharts()[$region]));
        if (file_put_contents($path.'.tmp',$json,LOCK_EX)===strlen($json)) rename($path.'.tmp',$path);
        return;
    }
}

function artistDirectory(): array {
    static $directory;
    if (!isset($directory)) {
        $path=__DIR__.'/../public/assets/music/russian.v1.json';
        $directory=is_file($path)?(json_decode(file_get_contents($path),true)?:[]):[];
    }
    return $directory;
}
function artistKey(string $name): string {
    return str_replace('ё','е',mb_strtolower(trim($name)));
}
function artistWordKey(string $name): string {
    $words=array_diff(preg_split('/[^\pL\pN]+/u',artistKey($name),-1,PREG_SPLIT_NO_EMPTY),['и','and','i']);
    sort($words,SORT_STRING);
    return count($words)>1?implode(' ',$words):'';
}
function artistNames(string $name): array {
    static $index,$unordered=[];
    if (!isset($index)) {
        $index=[];
        foreach (artistDirectory() as $artist) {
            $names=[$artist['name'],...($artist['aliases']??[])];
            foreach ($names as $alias) {
                $index[artistKey($alias)]=$names;
                $key=artistWordKey($alias);
                if ($key==='') continue;
                if (isset($unordered[$key]) && $unordered[$key]!==$names) $unordered[$key]=[];
                else $unordered[$key]=$names;
            }
        }
    }
    return $index[artistKey($name)]??(($unordered[artistWordKey($name)]??[])?:[$name]);
}
function canonicalArtists(array $names): array {
    $out=[];
    foreach ($names as $name) {
        $canonical=artistNames($name)[0];
        $out[artistKey($canonical)]??=$canonical;
    }
    return array_values($out);
}
