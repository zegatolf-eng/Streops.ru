<?php
declare(strict_types=1);

require_once __DIR__.'/music_filter.php';

function songLookup(string $endpoint,array $params): array {
    try { return twitchHttp($endpoint.'?'.http_build_query($params),'GET'); }
    catch (UserError) { throw new UserError('Музыкальный сервис не ответил. Повторите заказ позже.'); }
}
function resolveSongOrder(string $input,string $hint='',?array $limits=null): array {
    $input=trim($input);
    if ($input==='' || mb_strlen($input)>700) throw new UserError('Введите название или ссылку длиной до 700 символов.');
    if (preg_match('~^(?:www\.|[a-z0-9.-]+\.[a-z]{2,}/)~i',$input)) $input='https://'.$input;
    $query=$input;
    if (preg_match('~^[a-z][a-z0-9+.-]*:/{1,2}~i',$input)) {
        $parts=parse_url($input);
        if (!is_array($parts) || !in_array(strtolower($parts['scheme']??''),['http','https'],true) || empty($parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) throw new UserError('Введите публичную ссылку на трек.');
        $host=strtolower($parts['host']);
        $path=$parts['path']??'';
        if (in_array($host,['youtube.com','www.youtube.com','m.youtube.com','music.youtube.com','youtu.be'],true)) {
            parse_str($parts['query']??'',$params);
            $id=$host==='youtu.be'?trim($path,'/'):($path==='/watch'?($params['v']??''):'');
            if (preg_match('~^/(?:shorts|embed|live)/([\w-]{11})/?$~D',$path,$match)) $id=$match[1];
            if (!is_string($id) || !preg_match('/^[a-zA-Z0-9_-]{11}$/D',$id)) throw new UserError('Укажите ссылку на конкретный трек или видео YouTube.');
            $url='https://www.youtube.com/watch?v='.$id;
            if ($limits) {
                if (!$limits['autocheck'] || !cfg('YOUTUBE_API_KEY')) return [$url,null,'YouTube · '.$id];
                return checkedYoutubeTrack($url,$id,$limits);
            }
            return [$url,$id,$hint?:'YouTube · '.$id];
        }
        $query=$hint;
        if ($query==='') {
            [$status,$meta]=songLookup('https://api.song.link/v1-alpha.1/links',['url'=>$input]);
            $entity=$meta['entitiesByUniqueId'][$meta['entityUniqueId']??'']??[];
            if ($status===200 && ($entity['type']??'')==='song' && !empty($entity['title'])) $query=trim(($entity['artistName']??'').' '.$entity['title']);
            if ($query==='' && in_array($host,['music.yandex.ru','music.yandex.com'],true) && preg_match('~/(?:track)/(\d+)/?$~D',$path,$match)) {
                [$status,$meta]=songLookup('https://api.music.yandex.net/tracks/'.$match[1],[]);
                $track=$meta['result'][0]??[];
                if ($status===200 && !empty($track['title'])) $query=trim(implode(', ',array_column($track['artists']??[],'name')).' '.$track['title']);
            }
            if ($query==='' && in_array($host,['open.spotify.com','soundcloud.com','www.soundcloud.com'],true)) {
                $endpoint=$host==='open.spotify.com'?'https://open.spotify.com/oembed':'https://soundcloud.com/oembed';
                [$status,$meta]=songLookup($endpoint,['url'=>$input,'format'=>'json']);
                if ($status===200) $query=trim(($meta['author_name']??'').' '.($meta['title']??''));
            }
            if ($query==='') throw new UserError('Название по этой ссылке определить не удалось. Добавьте заказ по исполнителю и названию песни.');
        }
    }
    $key=cfg('YOUTUBE_API_KEY');
    if ($key==='') throw new UserError('Для поиска добавьте YOUTUBE_API_KEY в .env. Прямые ссылки YouTube уже работают.');
    if (nonSong($query)) throw new UserError('Закажите музыкальный трек или укажите название игры без слов «геймплей» и «прохождение».');
    $search=songSearchText($query);
    [$status,$response]=songLookup('https://www.googleapis.com/youtube/v3/search',[
        'part'=>'snippet','type'=>'video','videoEmbeddable'=>'true','videoSyndicated'=>'true',
        'maxResults'=>12,'safeSearch'=>'strict','q'=>$search,'key'=>$key,
    ]);
    if ($status!==200) throw new UserError('Поиск YouTube недоступен. Проверьте ключ и квоту YouTube Data API v3.');
    $ids=[];
    foreach ($response['items']??[] as $item) {
        $id=$item['id']['videoId']??'';
        if (preg_match('/^[a-zA-Z0-9_-]{11}$/D',$id)) $ids[]=$id;
    }
    $track=$ids?youtubeCandidates($ids,$key,$query,$limits):null;
    if (!$track) throw new UserError('Не найден подходящий музыкальный трек. Укажите исполнителя, название песни или игры и OST.');
    if ($limits && !$limits['autocheck']) $track[1]=null;
    return $track;
}
