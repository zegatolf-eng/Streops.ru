<?php
declare(strict_types=1);

require_once __DIR__.'/music_filter.php';

function songLookup(string $endpoint,array $params): array {
    try { return twitchHttp($endpoint.'?'.http_build_query($params),'GET'); }
    catch (UserError) { throw new UserError('Музыкальный сервис не ответил. Повторите заказ позже.'); }
}
// Send only a validated recording ID to its catalog. Never forward pasted
// credentials, tracking parameters, playlists or arbitrary URLs.
function editionTitle(string $edition): string {
    if (preg_match('/^ya:([0-9]{1,20})$/D',$edition,$match)) {
        [$status,$meta]=songLookup('https://api.music.yandex.net/tracks/'.$match[1],[]);
        $track=$meta['result'][0]??[];
        if ($status===200 && !empty($track['title']) && (string)($track['id']??'')===$match[1]) {
            $artist=implode(', ',array_column($track['artists']??[],'name'));
            return trim($artist.' '.$track['title'].' '.($track['version']??''));
        }
    } elseif (preg_match('/^sp:([a-zA-Z0-9]{22})$/D',$edition,$match)) {
        [$status,$meta]=songLookup('https://open.spotify.com/oembed',['url'=>'https://open.spotify.com/track/'.$match[1],'format'=>'json']);
        if ($status===200 && !empty($meta['title'])) return trim(($meta['author_name']??'').' '.$meta['title']);
    } elseif (preg_match('/^am:([0-9]{1,20})$/D',$edition,$match)) {
        [$status,$meta]=songLookup('https://itunes.apple.com/lookup',['id'=>$match[1],'country'=>'ru']);
        foreach ($meta['results']??[] as $track) {
            if ($status===200 && ($track['kind']??'')==='song' && (string)($track['trackId']??'')===$match[1] && !empty($track['trackName']))
                return trim(($track['artistName']??'').' '.$track['trackName']);
        }
    }
    throw new UserError('Не удалось определить название. Введите исполнителя и песню.');
}
function resolveEdition(array $ch,string $edition): never {
    if (session_status()===PHP_SESSION_ACTIVE) session_write_close();
    try {
        limit('song-name:'.$ch['id'],18,60);
        jsonOut(['title'=>mb_substr(editionTitle($edition),0,90)]);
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
