<?php
declare(strict_types=1);

const SEVEN_GLOBAL_CACHE = ROOT.'/var/7tv-global.json';

function emoteCatalog(array $ch): array {
    $saved=pref($ch,'emotes');
    $global=is_file(SEVEN_GLOBAL_CACHE)?data((string)@file_get_contents(SEVEN_GLOBAL_CACHE)):[];
    return ['channel'=>$saved['items']??[],'global'=>$global['items']??data((string)file_get_contents(ROOT.'/public/assets/seven/global.json'))];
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
    $html='<details class="picker" open><summary>Эмоции 7TV</summary>';
    if (!$items) return $html.'<p>Наборы появятся после первого запуска планировщика.</p></details>';
    ksort($items,SORT_NATURAL|SORT_FLAG_CASE);
    $html.='<label class="emote-search">Быстрый поиск<input id="emote-search" type="search" autocomplete="off"></label><div class="emote-tabs" role="group" aria-label="Набор 7TV"><button type="button" data-emote-set="all" aria-pressed="true">Все</button><button type="button" data-emote-set="channel" aria-pressed="false">Канал</button><button type="button" data-emote-set="global" aria-pressed="false">Общие</button></div><div class="emote-grid">';
    $index=0;
    foreach ($items as $name=>$emote) {
        $set=isset($catalog['channel'][$name])?'channel':'global';
        $html.='<button type="button" data-emote="'.h($name).'" data-set="'.$set.'" title="'.h($name).'" aria-label="'.h($name).'"'.($index++>=32?' hidden':'').'>'.sevenImage($emote,(string)$name).'<span>'.h($name).'</span></button>';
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
