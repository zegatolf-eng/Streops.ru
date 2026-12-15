<?php
declare(strict_types=1);

require_once __DIR__.'/music_filter.php';

function songLookup(string $endpoint,array $params): array {
    try { return twitchHttp($endpoint.'?'.http_build_query($params),'GET'); }
    catch (UserError) { throw new UserError('Музыкальный сервис не ответил. Повторите заказ позже.'); }
}
// Send only a validated recording ID to its catalog. Never forward pasted
// credentials, tracking parameters, playlists or arbitrary URLs.
function recordingMeta(string $artist,string $song,int $milliseconds=0): array {
    $artist=trim($artist); $song=trim($song);
    if ($song==='') throw new UserError('Укажите название песни.');
    return ['artist'=>mb_substr($artist,0,100),'song'=>mb_substr($song,0,140),
        'duration'=>max(0,(int)round($milliseconds/1000)),'title'=>mb_substr(trim($artist.' '.$song),0,90)];
}
function editionMeta(string $edition,string $market='ru'): array {
    if (preg_match('/^ya:([0-9]{1,20})$/D',$edition,$match)) {
        [$status,$meta]=songLookup('https://api.music.yandex.net/tracks/'.$match[1],[]);
        $track=$meta['result'][0]??[];
        if ($status===200 && !empty($track['title']) && (string)($track['id']??'')===$match[1]) {
            $artist=implode(', ',array_column($track['artists']??[],'name'));
            return recordingMeta($artist,$track['title'].' '.($track['version']??''),(int)($track['durationMs']??0));
        }
    } elseif (preg_match('/^sp:([a-zA-Z0-9]{22})$/D',$edition,$match)) {
        [$status,$meta]=songLookup('https://open.spotify.com/oembed',['url'=>'https://open.spotify.com/track/'.$match[1],'format'=>'json']);
        if ($status===200 && !empty($meta['title'])) return recordingMeta($meta['author_name']??'',$meta['title']);
    } elseif (preg_match('/^am:([0-9]{1,20})$/D',$edition,$match)) {
        if (!preg_match('/^[a-z]{2}$/D',$market)) $market='ru';
        [$status,$meta]=songLookup('https://itunes.apple.com/lookup',['id'=>$match[1],'country'=>$market]);
        foreach ($meta['results']??[] as $track) {
            if ($status===200 && ($track['kind']??'')==='song' && (string)($track['trackId']??'')===$match[1] && !empty($track['trackName']))
                return recordingMeta($track['artistName']??'',$track['trackName'],(int)($track['trackTimeMillis']??0));
        }
    } elseif (str_starts_with($edition,'sc:')) {
        [$url,,$title]=soundOrder('https://soundcloud.com/'.substr($edition,3));
        [$song,$artist]=trackParts(compact('url','title'));
        return recordingMeta($artist,$song);
    }
    throw new UserError('Сервис не передал название. Введите исполнителя и песню в строке поиска.');
}
function editionTitle(string $edition): string {
    return editionMeta($edition)['title'];
}
function resolveEdition(array $ch,string $edition): never {
    if (session_status()===PHP_SESSION_ACTIVE) session_write_close();
    try {
        limit('song-name:'.$ch['id'],20,60);
        $meta=editionMeta($edition,query('market'));
        jsonOut($meta);
    } catch (UserError $e) {jsonOut(['error'=>$e->getMessage()]);}
}
function externalSongTitle(string $link): string {
    $parts=parse_url($link);
    $host=strtolower($parts['host']??'');
    $path=rtrim($parts['path']??'','/');
    if (!isset($parts['user']) && !isset($parts['pass']) && !isset($parts['port']) && in_array($parts['scheme']??'',['http','https'],true)) {
        if (in_array($host,['music.yandex.ru','music.yandex.com','music.yandex.kz','music.yandex.by'],true) &&
            preg_match('~^/(?:album/[0-9]{1,20}/)?track/([0-9]{1,20})$~D',$path,$m)) return editionTitle('ya:'.$m[1]);
        if ($host==='open.spotify.com' && preg_match('~^/(?:intl-[a-z]+/)?track/([a-zA-Z0-9]{22})$~D',$path,$m))
            return editionTitle('sp:'.$m[1]);
        if ($host==='music.apple.com' && preg_match('~^/[a-z]{2}/(song|album)/(?:[^/]+/)?([0-9]{1,20})$~D',$path,$m)) {
            parse_str($parts['query']??'',$params);
            $id=$m[1]==='song'?$m[2]:($params['i']??null);
            if (is_string($id)) return editionTitle('am:'.$id);
        }
    }
    throw new UserError('Нужна публичная ссылка на одну песню.');
}
