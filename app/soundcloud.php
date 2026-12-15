<?php
declare(strict_types=1);

function sourceMode(array $ch): string {
    $mode=pref($ch,'library-mode');
    if (!empty($mode['enabled']) || ($mode['source']??'')==='library') return 'library';
    if (($mode['source']??'')==='soundcloud') return 'soundcloud';
    return !soundReady() && pref($ch,'library')?'library':'soundcloud';
}
function soundReady(): bool {
    return cfg('SOUNDCLOUD_CLIENT_ID')!=='' && cfg('SOUNDCLOUD_CLIENT_SECRET')!=='';
}
function soundToken(bool $renew=false): string {
    if (!soundReady()) throw new UserError('Для поиска SoundCloud настройте ключи или вставьте ссылку на трек.');
    $file=ROOT.'/var/sc-'.hash('sha256',cfg('SOUNDCLOUD_CLIENT_ID')).'.json';
    $fp=fopen($file,'c+');
    if (!$fp || !flock($fp,LOCK_EX)) throw new UserError('Ошибка кэша SoundCloud.');
    try {
        chmod($file,0600);
        $cached=data(stream_get_contents($fp));
        if (!$renew && ($cached['until']??0)>time()+90) return $cached['token'];
        [$s,$body]=twitchHttp('https://secure.soundcloud.com/oauth/token','POST',[
            'Authorization: Basic '.base64_encode(cfg('SOUNDCLOUD_CLIENT_ID').':'.cfg('SOUNDCLOUD_CLIENT_SECRET')),
            'Content-Type: application/x-www-form-urlencoded','Accept: application/json'
        ],'grant_type=client_credentials');
        if ($s!==200 || empty($body['access_token'])) throw new UserError('SoundCloud отклонил ключи приложения или исчерпана квота.');
        rewind($fp); ftruncate($fp,0);
        fwrite($fp,j(['token'=>$body['access_token'],'until'=>time()+(int)($body['expires_in']??3600)]));
        return $body['access_token'];
    } finally { fclose($fp); }
}
function soundUrl(string $input): string {
    if (!preg_match('~^(?:https?://)?(?:(?:www|m)\.)?soundcloud\.com/([a-z0-9_-]+)/([a-z0-9_-]+)/?(?:[?#].*)?$~iD',trim($input),$m) ||
        in_array(strtolower($m[1]),['discover','search','you','charts','stations','sets'],true) ||
        in_array(strtolower($m[2]),['sets','likes','tracks','albums','reposts','followers','following','popular-tracks'],true))
        throw new UserError('Вставьте публичную ссылку SoundCloud на одну песню, например soundcloud.com/artist/track.');
    return 'https://soundcloud.com/'.$m[1].'/'.$m[2];
}
function soundOrder(string $input,int $maxMinutes=0,?array $limits=null): array {
    $input=trim($input);
    if ($input==='' || mb_strlen($input)>700) throw new UserError('Укажите название или ссылку SoundCloud.');
    if (preg_match('~^(?:https?://|(?:www\.|m\.)?soundcloud\.com/)~i',$input)) {
        $url=soundUrl($input);
        [$s,$meta]=songLookup('https://soundcloud.com/oembed',['format'=>'json','url'=>$url]);
        if ($s!==200 || empty($meta['title']) || !preg_match('~(?:%2F|/)tracks(?:%2F|/)[0-9]+~i',$meta['html']??'')) throw new UserError('SoundCloud не подтвердил доступность трека для встраивания.');
        cacheSoundCover($url,$meta['thumbnail_url']??'');
        $name=$meta['title'];
        if ($limits) {
            if (nonSong($name)) throw new UserError('В названии SoundCloud обнаружен немузыкальный материал.');
            // oEmbed cannot confirm duration or genre. Keep viewer links out of autoplay.
            return [$url,null,mb_substr($name,0,160)];
        }
    } else {
        if (nonSong($input)) throw new UserError('Укажите название музыки или игры.');
        $params=['q'=>gameRequest($input)?songSearchText($input):$input,'access'=>'playable','limit'=>8,'linked_partitioning'=>'true'];
        if ($maxMinutes) $params['duration[to]']=$maxMinutes*60000;
        for ($i=0;$i<2;$i++) {
            $token=soundToken($i===1);
            try { [$s,$body]=twitchHttp('https://api.soundcloud.com/tracks?'.http_build_query($params),'GET',['Authorization: OAuth '.$token,'Accept: application/json']); }
            catch(UserError) {throw new UserError('Поиск SoundCloud временно недоступен.');}
            if ($s!==401) break;
        }
        if ($s!==200) throw new UserError('Ошибка поиска SoundCloud (HTTP '.$s.'). Проверьте ключи и квоту.');
        $best=0;
        foreach ($body['collection']??$body as $item) {
            if (empty($item['permalink_url']) || empty($item['title']) || ($item['embeddable_by']??'all')!=='all' || ($item['access']??'playable')!=='playable') continue;
            if ($maxMinutes && ($item['duration']??PHP_INT_MAX)>$maxMinutes*60000) continue;
            $score=musicScore($item,$input);
            if ($score<=$best) continue;
            $best=$score;
            $url=soundUrl($item['permalink_url']);
            $artwork=$item['artwork_url']??'';
            $name=trim(($item['user']['username']??'').' — '.$item['title']);
        }
        if (isset($url)) cacheSoundCover($url,$artwork);
        if (!isset($url)) throw new UserError('Подходящий трек SoundCloud не найден. Уточните название.');
    }
    return [$url,($limits && !$limits['autocheck'])?null:'sc'.substr(hash('sha256',$url),0,10),mb_substr($name,0,160)];
}
function songLabel(array $track): string {
    if (str_starts_with($track['url'],'audius:')) return 'Audius';
    if (str_starts_with($track['url'],'library:')) return 'MP3';
    return str_starts_with($track['url'],'https://soundcloud.com/')?'SoundCloud':'Нужна аудиоверсия';
}
