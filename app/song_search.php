<?php
declare(strict_types=1);

require_once __DIR__.'/music_filter.php';

function songLookup(string $endpoint,array $params): array {
    try { return twitchHttp($endpoint.'?'.http_build_query($params),'GET'); }
    catch (UserError) { throw new UserError('Музыкальный сервис не ответил. Повторите заказ позже.'); }
}
// Resolve only public song links, then use the selected audio service for playback.
function externalSongTitle(string $link): string {
    $parts=parse_url($link);
    $host=strtolower($parts['host']??'');
    $path=$parts['path']??'';
    $yandex=in_array($host,['music.yandex.ru','music.yandex.com'],true) && preg_match('~^/(?:album/\d+/)?track/(\d+)/?$~D',$path,$match);
    $spotify=$host==='open.spotify.com' && preg_match('~^/(?:intl-[a-z]+/)?track/[a-zA-Z0-9]+/?$~D',$path);
    $apple=$host==='music.apple.com' && preg_match('~^/[a-z]{2}/(?:song|album)/~D',$path);
    if ((!$spotify && !$yandex && !$apple) || isset($parts['user']) || isset($parts['pass']) || isset($parts['port']))
        throw new UserError('Укажите название аудиозаписи или публичную ссылку на трек SoundCloud.');
    $url='https://'.$host.$path;
    if ($apple) {
        parse_str($parts['query']??'',$params);
        if (is_string($params['i']??null) && preg_match('/^\d+$/D',$params['i'])) $url.='?i='.$params['i'];
    }
    [$status,$meta]=songLookup('https://api.song.link/v1-alpha.1/links',['url'=>$url]);
    $entity=$meta['entitiesByUniqueId'][$meta['entityUniqueId']??'']??[];
    if ($status===200 && ($entity['type']??'')==='song' && !empty($entity['title']))
        return trim(($entity['artistName']??'').' '.$entity['title']);
    if ($yandex) {
        [$status,$meta]=songLookup('https://api.music.yandex.net/tracks/'.$match[1],[]);
        $track=$meta['result'][0]??[];
        if ($status===200 && !empty($track['title'])) return trim(implode(', ',array_column($track['artists']??[],'name')).' '.$track['title']);
    }
    if ($spotify) {
        [$status,$meta]=songLookup('https://open.spotify.com/oembed',['url'=>$url,'format'=>'json']);
        if ($status===200 && !empty($meta['title'])) return trim(($meta['author_name']??'').' '.$meta['title']);
    }
    throw new UserError('Не удалось определить название по ссылке. Введите исполнителя и название песни.');
}
