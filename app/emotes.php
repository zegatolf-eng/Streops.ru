<?php
declare(strict_types=1);

const SEVEN_GLOBAL_CACHE = ROOT.'/var/7tv-global.json';

function emoteCatalog(array $ch): array {
    $saved=pref($ch,'emotes');
    $global=is_file(SEVEN_GLOBAL_CACHE)?data((string)@file_get_contents(SEVEN_GLOBAL_CACHE)):[];
    $channel=$saved['items']??[];
    $common=$global['items']??data((string)file_get_contents(ROOT.'/public/assets/seven/global.json'));
    $file=ROOT.'/var/extra-emotes.json';
    $extra=is_file($file)?data((string)file_get_contents($file)):data((string)file_get_contents(ROOT.'/public/assets/extra-global.json'));
    $extra+=data((string)file_get_contents(ROOT.'/public/assets/extra-global.json'));
    $local=pref($ch,'extra-emotes');
    foreach (['bttv','ffz','twitch'] as $provider) {
        if (($local['channel']??'')===($ch['twitch_id']??null)) $channel+=$local[$provider]['items']??[];
        $common+=$extra[$provider]['items']??[];
    }
    return ['channel'=>$channel,'global'=>$common];
}
function emoteMap(array $ch): array {
    $catalog=emoteCatalog($ch);
    return $catalog['channel']+$catalog['global'];
}
function normalizeSevenSet(array $items): array {
    $emotes=[];
    foreach ($items as $item) {
        $id=$item['id']??'';
        $name=$item['name']??'';
        if (!is_string($id) || !preg_match('/^[a-zA-Z0-9]{20,35}$/D',$id) ||
            !is_string($name) || !preg_match('/^[^\s\p{C}]{1,64}$/Du',$name)) continue;
        $emotes[$name]=['id'=>$id,'overlay'=>((int)($item['flags']??0)&1)!==0];
    }
    return $emotes;
}
function refreshGlobalEmotes(): void {
    $saved=is_file(SEVEN_GLOBAL_CACHE)?data((string)@file_get_contents(SEVEN_GLOBAL_CACHE)):[];
    if (($saved['checked']??0)>time()-3600) return;
    [$status,$body]=twitchHttp('https://api.7tv.app/v3/emote-sets/global','GET');
    if ($status!==200 || !is_array($body['emotes']??null)) return;
    $temp=tempnam(ROOT.'/var','7tv-');
    if ($temp===false) throw new RuntimeException('7TV cache');
    try {
        if (!file_put_contents($temp,j(['checked'=>time(),'items'=>normalizeSevenSet($body['emotes'])])) ||
            !rename($temp,SEVEN_GLOBAL_CACHE)) throw new RuntimeException('7TV cache');
    } finally {
        if (is_file($temp)) unlink($temp);
    }
}
function refreshEmotes(array $ch): void {
    if (!preg_match('/^\d{1,30}$/D',$ch['twitch_id']??'')) return;
    $saved=pref($ch,'emotes');
    if (($saved['checked']??0)>time()-900) return;
    [$status,$body]=twitchHttp('https://api.7tv.app/v3/users/twitch/'.$ch['twitch_id'],'GET');
    if (!in_array($status,[200,404],true)) return;
    $set=$body['emote_set']??null;
    $items=is_array($set)?($set['emotes']??[]):[];
    $current=row('SELECT 1 FROM channels WHERE id=? AND twitch_id=?',[$ch['id'],$ch['twitch_id']]);
    if ($current) setPref($ch,'emotes',['checked'=>time(),'items'=>normalizeSevenSet($items),'found'=>$status===200 && is_array($set)]);
}
function sevenImage(array|string $emote,string $name): string {
    $id=is_array($emote)?$emote['id']:$emote;
    if (isset($emote['provider'])) {
        $src=match($emote['provider']) {
            'bttv'=>'https://cdn.betterttv.net/emote/'.$id.'/1x',
            'ffz'=>'https://cdn.frankerfacez.com/emote/'.$id.($emote['animated']?'/animated':'').'/1',
            'twitch'=>'https://static-cdn.jtvnw.net/emoticons/v2/'.$id.'/default/dark/1.0',
        };
        return '<img class="emote '.h($emote['provider']).'-emote" loading="lazy" src="'.h($src).'" alt="'.h($name).'" title="'.h($name).'">';
    }
    $local='/assets/seven/'.$id.'.webp';
    $src=preg_match('/^[a-zA-Z0-9]{20,35}$/D',$id) && is_file(ROOT.'/public'.$local)?$local:'https://cdn.7tv.app/emote/'.$id.'/1x.webp';
    return '<img class="emote seven-emote" loading="lazy" '.($src===$local?'':'data-image-fallback="'.h(imageFallback('seven',$id)).'" ').'src="'.h($src).'" alt="'.h($name).'" title="'.h($name).'">';
}
function renderPlainEmotes(string $text,array $emotes): string {
    if ($emotes===[]) return h($text);
    $html=''; $images=[]; $space='';
    $flush=static function() use(&$html,&$images,&$space): void {
        if ($images) $html.=count($images)===1?$images[0]:'<span class="seven-stack">'.implode('',$images).'</span>';
        $html.=h($space);
        $images=[]; $space='';
    };
    foreach (preg_split('/(\s+)/u',$text,-1,PREG_SPLIT_DELIM_CAPTURE|PREG_SPLIT_NO_EMPTY)?:[$text] as $part) {
        if (preg_match('/^\s+$/uD',$part)) { $space.=$part; continue; }
        $pre=''; $post='';
        $name=$part;
        if (!isset($emotes[$name]) && preg_match('/^(\p{P}*)(.*?)(\p{P}*)$/uD',$part,$match) && isset($emotes[$match[2]])) {
            [, $pre,$name,$post]=$match;
        }
        $emote=$emotes[$name]??null;
        if (!$emote) { $flush(); $html.=h($part); continue; }
        $image=sevenImage($emote,$name);
        if ($images && is_array($emote) && $emote['overlay'] && $pre==='' && $post==='') {
            $space=''; $images[]=$image; continue;
        }
        $flush();
        $html.=h($pre);
        $images[]=$image;
        if ($post!=='') { $flush(); $html.=h($post); }
    }
    $flush();
    return $html;
}
function emotePicker(array $catalog): string {
    $items=$catalog['channel']+$catalog['global'];
    $html='<details class="picker"><summary>Смайлики</summary>';
    if (!$items) return $html.'<p>Наборы появятся после первого запуска планировщика.</p></details>';
    ksort($items,SORT_NATURAL|SORT_FLAG_CASE);
    $html.='<label class="emote-search">Быстрый поиск<input id="emote-search" type="search" autocomplete="off"></label><div class="emote-tabs" role="group" aria-label="Набор смайликов"><button type="button" data-emote-set="all" aria-pressed="true">Все</button><button type="button" data-emote-set="channel" aria-pressed="false">Канал</button><button type="button" data-emote-set="global" aria-pressed="false">Общие</button>';
    foreach (['seven'=>'7TV','twitch'=>'Twitch','bttv'=>'BTTV','ffz'=>'FFZ','emoji'=>'Эмодзи'] as $source=>$label) {
        $html.='<button type="button" data-emote-set="'.$source.'" aria-pressed="false">'.$label.'</button>';
    }
    $html.='</div><div class="emote-grid">';
    $index=0;
    foreach ($items as $name=>$emote) {
        $set=isset($catalog['channel'][$name])?'channel':'global';
        $html.='<button type="button" data-emote="'.h($name).'" data-provider="'.h($emote['provider']??'seven').'" data-set="'.$set.'" title="'.h($name).'" aria-label="'.h($name).'"'.($index++>=32?' hidden':'').'>'.sevenImage($emote,(string)$name).'<span>'.h($name).'</span></button>';
    }
    return $html.'</div><p class="emote-empty" hidden>Эмоции не найдены.</p><button type="button" class="emote-more"'.(count($items)<=32?' hidden':'').'>Показать ещё</button></details>';
}

function imageFallback(string $provider,string $id): string {
    $path=$provider.'/'.$id;
    return '/emote-image/'.$path.'/'.substr(hash_hmac('sha256',$path,keyBytes()),0,24);
}
function serveEmoteImage(string $provider,string $id,string $signature): never {
    if (!hash_equals(imageFallback($provider,$id),'/emote-image/'.$provider.'/'.$id.'/'.$signature)) {
        http_response_code(404); exit;
    }
    limit('emote-image:'.($_SERVER['REMOTE_ADDR']??''),300,60);
    $url=$provider==='seven'?'https://cdn.7tv.app/emote/'.$id.'/1x.webp':'https://static-cdn.jtvnw.net/emoticons/v2/'.$id.'/default/dark/1.0';
    $bytes='';
    $req=curl_init($url);
    curl_setopt_array($req,[CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_CONNECTTIMEOUT=>3,CURLOPT_TIMEOUT=>6,
        CURLOPT_WRITEFUNCTION=>static function($req,$chunk) use(&$bytes) {
            if (strlen($bytes)+strlen($chunk)>2097152) return 0;
            $bytes.=$chunk;
            return strlen($chunk);
        }]);
    $ok=curl_exec($req);
    $type=curl_getinfo($req,CURLINFO_CONTENT_TYPE);
    if (!$ok || curl_getinfo($req,CURLINFO_RESPONSE_CODE)!==200 || !in_array($type,['image/webp','image/png','image/gif'],true)) {
        http_response_code(502); exit;
    }
    header('Content-Type: '.$type);
    header('Cache-Control: public, max-age=86400');
    echo $bytes; exit;
}

function providerSet(string $source,array $body): array {
    $items=[];
    if ($source==='ffz') {
        $sets=$body['default_sets']??[$body['room']['set']??0];
        foreach ($sets as $set) foreach ($body['sets'][$set]['emoticons']??[] as $e) $items[]=$e;
    } elseif ($source==='bttv') {
        $items=array_is_list($body)?$body:array_merge($body['channelEmotes']??[],$body['sharedEmotes']??[]);
    } else $items=$body['data']??[];
    $result=[];
    foreach ($items as $e) {
        $name=$e['code']??$e['name']??'';
        $id=(string)($e['id']??'');
        if (!preg_match('/^[a-zA-Z0-9_-]{1,100}$/D',$id) || !preg_match('/^[^\s\p{C}]{1,100}$/uD',$name)) continue;
        $result[$name]=['id'=>$id,'provider'=>$source,'overlay'=>false,'animated'=>!empty($e['animated'])];
    }
    return $result;
}
function refreshProviderSets(?array $ch,float $deadline): void {
    $id=$ch['twitch_id']??null;
    $file=ROOT.'/var/extra-emotes.json';
    $cache=$ch?pref($ch,'extra-emotes'):(is_file($file)?data((string)file_get_contents($file)):[]);
    foreach (['bttv','ffz','twitch'] as $source) {
        if (microtime(true)>$deadline-8) break;
        if (($cache[$source]['checked']??0)>time()-($ch?900:3600)) continue;
        try {
            if ($source==='twitch') {
                if (!twitchReady()) continue;
                [$status,$body]=helix($id?'chat/emotes':'chat/emotes/global',appToken(),'GET',$id?['broadcaster_id'=>$id]:[]);
            } else {
                $url=$source==='bttv'?'https://api.betterttv.net/3/cached/'.($id?'users/twitch/'.$id:'emotes/global'):
                    'https://api.frankerfacez.com/v1/'.($id?'room/id/'.$id:'set/global');
                [$status,$body]=twitchHttp($url,'GET');
            }
            if ($status!==200 && !($id && $status===404)) continue;
            $cache[$source]=['checked'=>time(),'items'=>$status===404?[]:providerSet($source,$body)];
            if ($ch) {
                if (!row('SELECT id FROM channels WHERE id=? AND twitch_id=?',[$ch['id'],$id])) return;
                $cache['channel']=$id;
                setPref($ch,'extra-emotes',$cache);
            } elseif (file_put_contents($file.'.tmp',j($cache),LOCK_EX)!==false) rename($file.'.tmp',$file);
        } catch (Throwable $error) { error_log('STREOPS: failed to refresh '.$source); }
    }
}

function badgeFile(string $owner): string {
    return ROOT.'/var/twitch-badges-'.hash('sha256',$owner).'.json';
}

function refreshBadgeCatalog(string $owner): void {
    $path=badgeFile($owner);
    if (is_file($path) && filemtime($path)>time()-3600) return;
    [$status,$response]=$owner===''?helix('chat/badges/global',appToken()):
        helix('chat/badges',appToken(),'GET',['broadcaster_id'=>$owner]);
    if ($status!==200 || !is_array($response["data"]??null)) throw new RuntimeException('Missing Twitch badge data');
    $items=[];
    foreach ($response['data'] as $set) {
        foreach ($set['versions'] as $version) {
            $url='';
            foreach(['image_url_2x','image_url_4x','image_url_1x'] as $field){
                if(preg_match('~^https://static-cdn\.jtvnw\.net/badges/v1/[a-zA-Z0-9_-]+/[124]$~D',$version[$field]??'')){$url=$version[$field];break;}
            }
            if (preg_match('~^https://static-cdn\.jtvnw\.net/badges/v1/[a-zA-Z0-9_-]+/[124]$~D',$url)) {
                $items[$set['set_id'].'/'.$version['id']]=[$url,$version['title']??$set['set_id']];
            }
        }
    }
    if (!$items && ($owner==='' || $response['data'])) throw new RuntimeException('Invalid Twitch badges');
    // Preserve recently retired seasonal art for messages still in the chat.
    if(is_file($path)){
        foreach(data(file_get_contents($path)) as $k=>$old){
            if(isset($items[$k]) || ($old[2]??time())<time()-86400*30)continue;
            $items[$k]=[$old[0],$old[1],$old[2]??time()];
        }
    }
    $tmp=tempnam(ROOT.'/var','badges-');
    try {
        if (!file_put_contents($tmp,j($items)) || !rename($tmp,$path)) throw new RuntimeException('Badge cache write failed');
    } finally {
        if (is_file($tmp)) unlink($tmp);
    }
}

function chatBadgeCatalog(int $channel): array {
    static $cache=[];
    if (isset($cache[$channel])) return $cache[$channel];
    $owner=$channel?(string)(row('SELECT twitch_id FROM channels WHERE id=?',[$channel])['twitch_id']??''):'';
    $items=[];
    foreach (array_unique([$owner,'']) as $key) {
        $file=badgeFile($key);
        if (is_file($file)) $items+=data((string)file_get_contents($file));
    }
    $base='https://static-cdn.jtvnw.net/badges/v1/';
    return $cache[$channel]=$items+[
        'broadcaster/1'=>[$base.'5527c58c-fb7d-422d-b71b-f309dcb85cc1/2','Владелец'],
        'moderator/1'=>[$base.'3267646d-33f0-4b17-b3df-f923a41db1d0/2','Модератор'],
        'vip/1'=>[$base.'b817aba4-fad8-49e2-b88a-7cc744dfa6ec/2','VIP'],
    ];
}

function renderChatBadges(array $badges,int $channel): string {
    if (!$badges) return '';
    $catalog=chatBadgeCatalog($channel);
    $labels=['broadcaster'=>'Владелец канала','moderator'=>'Модератор','vip'=>'VIP'];
    $html='';
    foreach ($badges as $badge) {
        $set=$badge['set_id']??'';
        $key=$set.'/'.($badge['id']??'1');
        if (!isset($catalog[$key])) {
            $html.='<span class="badge-missing22" title="'.h($set).'">'.h(mb_substr($set,0,20)).'</span>';
            continue;
        }
        [$src,$title]=$catalog[$key];
        $label=h($labels[$set]??$title);
        $html.='<img class="twitch-badge" width="18" height="18" src="'.h($src).'" alt="'.$label.'" title="'.$label.'">';
    }
    return $html===''?'':'<span class="twitch-badges">'.$html.'</span> ';
}
